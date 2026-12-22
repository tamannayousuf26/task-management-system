<?php

namespace App\Services;

use App\Enums\TaskStatus;
use App\Jobs\ProcessTaskJob;
use App\Models\Task;
use App\Models\TaskLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class TaskService
{
    /**
     * Create a task record and dispatch it for background processing.
     * The HTTP request only ever does this cheap DB write + dispatch - the
     * expensive work happens entirely inside the worker (requirement 3/16).
     */
    public function create(User $user, array $attributes): Task
    {
        return DB::transaction(function () use ($user, $attributes) {
            $task = Task::create([
                'user_id' => $user->id,
                'type' => $attributes['type'],
                'title' => $attributes['title'],
                'payload' => $attributes['payload'] ?? [],
                'priority' => $attributes['priority'] ?? 'normal',
                'status' => TaskStatus::Pending,
                'max_attempts' => $attributes['max_attempts'] ?? 3,
                // Deterministic per-task key. Because it is derived only
                // from the task's own primary key it is guaranteed unique
                // and stable across retries, so processors can use it to
                // de-duplicate external side effects (see BulkNotificationProcessor).
            ]);

            $task->forceFill(['idempotency_key' => $this->idempotencyKeyFor($task)])->save();

            $this->log($task, 'task_created', "Task created with priority [{$task->priority->value}].");

            $this->dispatch($task);

            return $task;
        });
    }

    /**
     * Dispatch (or re-dispatch) the processing job for a task onto the
     * queue matching its priority. Queue name IS the priority, so a
     * worker started with `--queue=critical,high,normal,low` always
     * drains higher priority work first (requirement 9).
     */
    public function dispatch(Task $task): void
    {
        // Never let a worker observe a task before the surrounding DB
        // transaction commits. This is especially important when create()
        // dispatches from inside its transaction: the queue job must not race
        // the INSERT/updates becoming durable.
        ProcessTaskJob::dispatch($task->id)
            ->afterCommit()
            ->onQueue($task->priority->queue());

        $this->log($task, 'job_dispatched', "Job dispatched to queue [{$task->priority->queue()}].");
    }

    /**
     * Cancel a task. Pending tasks are cancelled immediately in the
     * database. A task already "processing" cannot be killed mid-flight
     * (the worker owns the OS process), so we cooperatively ask it to
     * stop via cancel_requested - the processor checks this flag between
     * units of work and the job treats that as a clean cancellation
     * rather than a failure (requirement 10).
     */
    public function cancel(Task $task): Task
    {
        return DB::transaction(function () use ($task) {
            /** @var Task $locked */
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isCancellable()) {
                throw new RuntimeException("Task cannot be cancelled from status [{$locked->status->value}].");
            }

            if ($locked->status === TaskStatus::Pending) {
                $locked->update(['status' => TaskStatus::Cancelled]);
                $this->log($locked, 'task_cancelled', 'Task cancelled while still pending.');
            } else {
                // status === Processing.
                //
                // If cancellation has already been requested, the worker has
                // not necessarily had a chance to observe it yet. Because we
                // hold the row lock here, it is safe to finalize the
                // cancellation now. This also prevents a late job
                // finalization from ever seeing the task as cancellable.
                if ($locked->cancel_requested) {
                    $locked->update([
                        'status' => TaskStatus::Cancelled,
                        'cancel_requested' => false,
                    ]);

                    $this->log($locked, 'task_cancelled', 'Task cancelled after a pending cancellation request.');
                } else {
                    // First cancellation request while processing: set the
                    // cooperative flag. The worker will atomically transition
                    // processing -> cancelled when it observes the flag.
                    $locked->update(['cancel_requested' => true]);
                    $this->log($locked, 'task_cancel_requested', 'Cancellation requested while task is processing.');
                }
            }

            return $locked->fresh();
        });
    }

    /**
     * Re-queue a failed task. Resets attempts so the task gets a fresh
     * full set of retry attempts, and clears failure metadata.
     */
    public function retry(Task $task): Task
    {
        return DB::transaction(function () use ($task) {
            /** @var Task $locked */
            $locked = Task::query()->whereKey($task->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isRetryable()) {
                throw new RuntimeException("Task cannot be retried from status [{$locked->status->value}].");
            }

            $locked->update([
                'status' => TaskStatus::Pending,
                'attempts' => 0,
                'cancel_requested' => false,
                'error_message' => null,
                'failed_at' => null,
                'progress' => 0,
            ]);

            $this->log($locked, 'task_manually_retried', 'Task manually re-queued by user.');

            $this->dispatch($locked);

            return $locked->fresh();
        });
    }

    public function log(Task $task, string $event, ?string $message = null, array $metadata = []): TaskLog
    {
        return TaskLog::create([
            'task_id' => $task->id,
            'event' => $event,
            'message' => $message,
            'metadata' => $metadata,
        ]);
    }

    protected function idempotencyKeyFor(Task $task): string
    {
        return 'tsk_'.Str::lower($task->id);
    }
}
