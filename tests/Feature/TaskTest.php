<?php

namespace Tests\Feature;

use App\Enums\TaskPriority;
use App\Enums\TaskStatus;
use App\Jobs\ProcessTaskJob;
use App\Models\Task;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class TaskTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_a_task_and_a_job_is_dispatched(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/tasks', [
            'type' => 'report_generation',
            'title' => 'Monthly Sales Report',
            'priority' => 'high',
            'payload' => ['month' => '2026-08'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('priority', 'high');

        $this->assertDatabaseHas('tasks', [
            'user_id' => $user->id,
            'title' => 'Monthly Sales Report',
            'status' => 'pending',
        ]);

        Queue::assertPushed(ProcessTaskJob::class, function (ProcessTaskJob $job) {
            return $job->taskId === Task::first()->id;
        });
    }

    public function test_task_creation_validates_type_specific_payload(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')->postJson('/api/tasks', [
            'type' => 'bulk_notification',
            'title' => 'Notify users',
            'payload' => ['recipients' => ['not-an-email'], 'message' => 'hi'],
        ]);

        $response->assertStatus(422)->assertJsonValidationErrors(['payload.recipients.0']);
    }

    public function test_user_can_list_only_their_own_tasks(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();

        Task::factory()->count(3)->create(['user_id' => $user->id]);
        Task::factory()->count(2)->create(['user_id' => $otherUser->id]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/tasks');

        $response->assertOk();
        $this->assertCount(3, $response->json('data'));
    }

    public function test_task_listing_supports_filtering_by_status(): void
    {
        $user = User::factory()->create();
        Task::factory()->count(2)->failed()->create(['user_id' => $user->id]);
        Task::factory()->count(4)->completed()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/tasks?status=failed');

        $response->assertOk();
        $this->assertCount(2, $response->json('data'));
    }

    public function test_user_cannot_access_another_users_task(): void
    {
        $user = User::factory()->create();
        $otherUser = User::factory()->create();
        $task = Task::factory()->create(['user_id' => $otherUser->id]);

        $this->actingAs($user, 'sanctum')->getJson("/api/tasks/{$task->id}")->assertStatus(404);
        $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/cancel")->assertStatus(404);
    }

    public function test_user_can_cancel_a_pending_task(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $task = Task::factory()->pending()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/cancel");

        $response->assertOk()->assertJsonPath('status', 'cancelled');
        $this->assertDatabaseHas('tasks', ['id' => $task->id, 'status' => 'cancelled']);
    }

    public function test_cancelling_a_processing_task_sets_cancel_requested_flag(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->processing()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/cancel");

        $response->assertOk();
        $this->assertDatabaseHas('tasks', [
            'id' => $task->id,
            'status' => TaskStatus::Processing->value,
            'cancel_requested' => true,
        ]);
    }

    public function test_completed_task_cannot_be_cancelled(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->completed()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/cancel")->assertStatus(422);
    }

    public function test_user_can_retry_a_failed_task(): void
    {
        Queue::fake();

        $user = User::factory()->create();
        $task = Task::factory()->failed()->create(['user_id' => $user->id]);

        $response = $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/retry");

        $response->assertOk()->assertJsonPath('status', 'pending')->assertJsonPath('attempts', 0);
        Queue::assertPushed(ProcessTaskJob::class);
    }

    public function test_pending_task_cannot_be_retried(): void
    {
        $user = User::factory()->create();
        $task = Task::factory()->pending()->create(['user_id' => $user->id]);

        $this->actingAs($user, 'sanctum')->postJson("/api/tasks/{$task->id}/retry")->assertStatus(422);
    }

    public function test_higher_priority_tasks_are_dispatched_to_their_own_queue(): void
    {
        Queue::fake();

        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')->postJson('/api/tasks', [
            'type' => 'data_processing',
            'title' => 'Urgent import',
            'priority' => 'critical',
            'payload' => ['records' => 500],
        ])->assertCreated();

        Queue::assertPushedOn(TaskPriority::Critical->value, ProcessTaskJob::class);
    }
}
