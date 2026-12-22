<?php

namespace App\Jobs;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Services\TaskProcessors\TaskCancelledException;
use App\Services\TaskProcessors\TaskProcessingContext;
use App\Services\TaskProcessors\TaskProcessorFactory;
use App\Services\TaskService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The single job class every task type flows through. It does NOT know
 * how to actually perform report generation / notifications / data
 * processing - it only knows how to safely claim a task, hand it to the
 * right TaskProcessorInterface implementation (see TaskProcessorFactory),
 * and translate the outcome into task status + logs + retry/backoff.
 */
class ProcessTaskJob implements ShouldQueue, ShouldBeUniqueUntilProcessing
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * Ceiling on Laravel's own job attempts. We manage the *meaningful*
     * retry count ourselves via Task::attempts / Task::max_attempts and
     * self-release with backoff, so this is just a generous safety net
     * against an infinite loop if something is misconfigured.
     */
    public int $tries = 25;

    /**
     * Hard wall-clock ceiling for a single execution, independent of the
     * simulated per-task work above.
     */
    public int $timeout = 600;

    public function __construct(public readonly string $taskId) {}

    /**
     * Ensures only one queued instance of "process this task" exists at a
     * time - belt-and-braces on top of the atomic DB claim below, in case
     * dispatch() is ever accidentally called twice for the same task.
     */
    public function uniqueId(): string
    {
        return $this->taskId;
    }

    public int $uniqueFor = 3600;

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->taskId))->expireAfter(650)];
    }

    public function handle(TaskService $taskService): void
    {
        $task = Task::find($this->taskId);

        if (! $task) {
            Log::channel('tasks')->warning('ProcessTaskJob: task no longer exists', ['task_id' => $this->taskId]);

            return;
        }

        if (! $this->claim($task)) {
            // Another worker already claimed this task, or it is no
            // longer pending (e.g. it was cancelled before we got to it).
            // This is the primary defence against two workers processing
            // the same task concurrently (requirement 8).
            Log::channel('tasks')->info('ProcessTaskJob: task already claimed or not pending, skipping', [
                'task_id' => $task->id,
            ]);

            return;
        }

        $task->refresh();
        $task->increment('attempts');
        $taskService->log($task, 'processing_started', "Attempt #{$task->attempts} started.");

        if ($task->cancel_requested) {
            $this->markCancelled($task, $taskService);

            return;
        }

        try {
            $processor = TaskProcessorFactory::make($task->type);
            $processor->handle($task, new TaskProcessingContext($task));

            $task->refresh();

            if ($task->cancel_requested) {
                $this->markCancelled($task, $taskService);

                return;
            }

            // Finalize atomically with the cancellation flag. A request can
            // set cancel_requested=true immediately after the refresh above;
            // the conditional UPDATE makes completion lose that race instead
            // of overwriting a cancellation request.
            $completedAt = now();
            $affected = DB::table('tasks')
                ->where('id', $task->id)
                ->where('status', TaskStatus::Processing->value)
                ->where('cancel_requested', false)
                ->update([
                    'status' => TaskStatus::Completed->value,
                    'completed_at' => $completedAt,
                    'progress' => 100,
                    'error_message' => null,
                    'updated_at' => $completedAt,
                ]);

            if ($affected !== 1) {
                $task->refresh();

                if ($task->cancel_requested && $task->status === TaskStatus::Processing) {
                    $this->markCancelled($task, $taskService);
                } else {
                    Log::channel('tasks')->warning('Task completion lost state transition race', [
                        'task_id' => $task->id,
                        'status' => $task->status->value,
                        'cancel_requested' => $task->cancel_requested,
                    ]);
                }

                return;
            }

            $task->refresh();
            $taskService->log($task, 'task_completed', "Task completed successfully on attempt #{$task->attempts}.");
        } catch (TaskCancelledException $e) {
            $this->markCancelled($task, $taskService, $e->getMessage());
        } catch (Throwable $e) {
            $this->handleFailure($task, $taskService, $e);
        }
    }

    /**
     * Atomically transition pending -> processing using a conditional
     * UPDATE rather than a read-then-write, so two workers racing to pick
     * up the same task can never both succeed: the database itself
     * guarantees only one UPDATE affects a row.
     */
    protected function claim(Task $task): bool
    {
        $affected = DB::table('tasks')
            ->where('id', $task->id)
            ->where('status', TaskStatus::Pending->value)
            ->update([
                'status' => TaskStatus::Processing->value,
                'started_at' => now(),
                'updated_at' => now(),
            ]);

        return $affected === 1;
    }

    protected function markCancelled(Task $task, TaskService $taskService, ?string $reason = null): void
    {
        $affected = DB::table('tasks')
            ->where('id', $task->id)
            ->where('status', TaskStatus::Processing->value)
            ->where('cancel_requested', true)
            ->update([
                'status' => TaskStatus::Cancelled->value,
                'cancel_requested' => false,
                'updated_at' => now(),
            ]);

        $task->refresh();

        if ($affected === 1 || $task->status === TaskStatus::Cancelled) {
            $taskService->log($task, 'task_cancelled', $reason ?? 'Task cancelled during processing.');
        }
    }

    protected function handleFailure(Task $task, TaskService $taskService, Throwable $e): void
    {
        $task->refresh();

        Log::channel('tasks')->error('Task processing failed', [
            'task_id' => $task->id,
            'attempt' => $task->attempts,
            'error' => $e->getMessage(),
        ]);

        $taskService->log($task, 'processing_failed', $e->getMessage(), [
            'attempt' => $task->attempts,
            'exception' => get_class($e),
        ]);

        if ($task->attempts < $task->max_attempts) {
            // Reset to pending (not stuck "processing") and put the job
            // back on the queue after an exponential backoff. This is how
            // we guarantee a failed task never remains permanently stuck
            // "in processing": every failure path either re-queues it as
            // pending or terminally marks it failed below.
            $task->update(['status' => TaskStatus::Pending]);

            $taskService->log($task, 'retry_scheduled', "Retry #{$task->attempts} scheduled.");

            $delay = $this->backoffSeconds($task->attempts);
            $this->release($delay);

            return;
        }

        $task->update([
            'status' => TaskStatus::Failed,
            'failed_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        $taskService->log($task, 'task_failed', "Task permanently failed after {$task->attempts} attempt(s): {$e->getMessage()}");
    }

    /**
     * Exponential backoff with a cap, e.g. 10s, 20s, 40s, 80s... up to 5m.
     */
    protected function backoffSeconds(int $attempt): int
    {
        return min(300, 5 * (2 ** $attempt));
    }

    /**
     * Fallback safety net: if the job fails through Laravel's own
     * exception-based retry mechanism (e.g. a fatal error inside our own
     * handle() before we reach the try/catch, or the job exceeds $tries),
     * make sure the task is not left stuck in "processing" or "pending"
     * forever.
     */
    public function failed(Throwable $e): void
    {
        $task = Task::find($this->taskId);

        if (! $task || $task->status === TaskStatus::Completed) {
            return;
        }

        $task->update([
            'status' => TaskStatus::Failed,
            'failed_at' => now(),
            'error_message' => $e->getMessage(),
        ]);

        app(TaskService::class)->log($task, 'task_failed', "Job failed permanently: {$e->getMessage()}");
    }
}
