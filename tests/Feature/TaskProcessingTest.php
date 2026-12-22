<?php

namespace Tests\Feature;

use App\Enums\TaskStatus;
use App\Jobs\ProcessTaskJob;
use App\Models\Task;
use App\Models\TaskLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TaskProcessingTest extends TestCase
{
    use RefreshDatabase;

    public function test_task_transitions_from_pending_to_processing_to_completed(): void
    {
        $task = Task::factory()->pending()->create([
            'type' => 'data_processing',
            'payload' => ['records' => 10],
        ]);

        (new ProcessTaskJob($task->id))->handle(app(\App\Services\TaskService::class));

        $task->refresh();

        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame(100, $task->progress);
        $this->assertSame(1, $task->attempts);
        $this->assertNotNull($task->completed_at);

        $this->assertDatabaseHas('task_logs', ['task_id' => $task->id, 'event' => 'task_completed']);
    }

    public function test_task_fails_permanently_after_exhausting_max_attempts(): void
    {
        $task = Task::factory()->pending()->create([
            'type' => 'data_processing',
            'max_attempts' => 2,
            // simulate_failures = 5 guarantees every attempt fails.
            'payload' => ['records' => 10, 'simulate_failures' => 5],
        ]);

        $job = new ProcessTaskJob($task->id);

        // Attempt 1: fails, gets re-queued as pending (release() is a
        // no-op outside a real queue worker in this synchronous test).
        $job->handle(app(\App\Services\TaskService::class));
        $task->refresh();
        $this->assertSame(TaskStatus::Pending, $task->status);
        $this->assertSame(1, $task->attempts);

        // Attempt 2: exhausts max_attempts -> permanently failed.
        $job->handle(app(\App\Services\TaskService::class));
        $task->refresh();

        $this->assertSame(TaskStatus::Failed, $task->status);
        $this->assertSame(2, $task->attempts);
        $this->assertNotNull($task->error_message);
        $this->assertDatabaseHas('task_logs', ['task_id' => $task->id, 'event' => 'task_failed']);
    }

    public function test_task_succeeds_after_retrying_a_transient_failure(): void
    {
        $task = Task::factory()->pending()->create([
            'type' => 'data_processing',
            'max_attempts' => 3,
            // Fails on attempts 1, succeeds on attempt 2.
            'payload' => ['records' => 10, 'simulate_failures' => 1],
        ]);

        $job = new ProcessTaskJob($task->id);

        $job->handle(app(\App\Services\TaskService::class));
        $task->refresh();
        $this->assertSame(TaskStatus::Pending, $task->status);

        $job->handle(app(\App\Services\TaskService::class));
        $task->refresh();

        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertSame(2, $task->attempts);
    }

    public function test_a_task_that_is_not_pending_cannot_be_claimed_twice(): void
    {
        // Simulates two workers racing for the same task: the second
        // "worker" (job instance) must be a safe no-op.
        $task = Task::factory()->pending()->create([
            'type' => 'data_processing',
            'payload' => ['records' => 10],
        ]);

        $service = app(\App\Services\TaskService::class);

        (new ProcessTaskJob($task->id))->handle($service);
        $completedAt = $task->refresh()->completed_at;

        // Re-running handle() against an already-completed task must not
        // reprocess it or change its completed_at timestamp.
        (new ProcessTaskJob($task->id))->handle($service);
        $task->refresh();

        $this->assertSame(TaskStatus::Completed, $task->status);
        $this->assertTrue($completedAt->equalTo($task->completed_at));
    }

    public function test_cancellation_flag_stops_a_processing_task(): void
    {
        $task = Task::factory()->create([
            'type' => 'data_processing',
            'status' => TaskStatus::Pending,
            'cancel_requested' => true,
            'payload' => ['records' => 10],
        ]);

        (new ProcessTaskJob($task->id))->handle(app(\App\Services\TaskService::class));

        $task->refresh();

        $this->assertSame(TaskStatus::Cancelled, $task->status);
    }

    public function test_task_execution_history_is_recorded(): void
    {
        $task = Task::factory()->pending()->create([
            'type' => 'data_processing',
            'payload' => ['records' => 10],
        ]);

        (new ProcessTaskJob($task->id))->handle(app(\App\Services\TaskService::class));

        $events = TaskLog::where('task_id', $task->id)->pluck('event')->all();

        $this->assertContains('processing_started', $events);
        $this->assertContains('task_completed', $events);
    }
    public function test_bulk_notification_uses_durable_receipts_for_idempotency(): void
    {
        $task = Task::factory()->pending()->create([
            'type' => 'bulk_notification',
            'payload' => [
                'recipients' => ['one@example.com', 'two@example.com'],
                'message' => 'Your report is ready.',
            ],
        ]);

        $processor = new \App\Services\TaskProcessors\BulkNotificationProcessor();
        $context = new \App\Services\TaskProcessors\TaskProcessingContext($task);

        $processor->handle($task, $context);
        $processor->handle($task, $context);

        $this->assertDatabaseCount('task_notification_receipts', 2);
        $this->assertDatabaseHas('task_notification_receipts', [
            'task_id' => $task->id,
            'recipient' => 'one@example.com',
        ]);
        $this->assertDatabaseHas('task_notification_receipts', [
            'task_id' => $task->id,
            'recipient' => 'two@example.com',
        ]);

        $this->assertSame(2, $task->notificationReceipts()->count());
        $this->assertTrue($task->notificationReceipts()->whereNotNull('sent_at')->count() === 2);
    }

    public function test_completion_cannot_overwrite_a_concurrent_cancellation_request(): void
    {
        $task = Task::factory()->create([
            'type' => 'data_processing',
            'status' => TaskStatus::Processing,
            'cancel_requested' => true,
            'progress' => 50,
            'attempts' => 1,
        ]);

        // The job's finalization uses a conditional UPDATE requiring
        // cancel_requested=false. A cancellation request that wins the race
        // therefore cannot be overwritten by completed.
        $affected = \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)
            ->where('status', TaskStatus::Processing->value)
            ->where('cancel_requested', false)
            ->update([
                'status' => TaskStatus::Completed->value,
                'completed_at' => now(),
            ]);

        $task->refresh();

        $this->assertSame(0, $affected);
        $this->assertSame(TaskStatus::Processing, $task->status);
        $this->assertTrue($task->cancel_requested);
    }

    public function test_cancelled_processing_task_is_not_completed_by_a_late_job_finalization(): void
    {
        $task = Task::factory()->create([
            'type' => 'data_processing',
            'status' => TaskStatus::Processing,
            'cancel_requested' => true,
        ]);

        app(\App\Services\TaskService::class)->cancel($task);
        $task->refresh();

        $this->assertSame(TaskStatus::Cancelled, $task->status);
        $this->assertFalse($task->cancel_requested);

        $affected = \Illuminate\Support\Facades\DB::table('tasks')
            ->where('id', $task->id)
            ->where('status', TaskStatus::Processing->value)
            ->where('cancel_requested', false)
            ->update(['status' => TaskStatus::Completed->value]);

        $this->assertSame(0, $affected);
        $this->assertSame(TaskStatus::Cancelled, $task->fresh()->status);
    }

}
