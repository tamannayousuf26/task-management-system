<?php

namespace App\Services\TaskProcessors;

use App\Models\Task;

/**
 * Thin handle given to every processor so it can report progress and
 * cooperatively notice cancellation without needing to know anything
 * about Eloquent, the queue, or logging.
 */
class TaskProcessingContext
{
    public function __construct(private readonly Task $task) {}

    /**
     * Update the task's progress percentage (0-100). Cheap, single-column
     * update so it is safe to call frequently from inside a processor's
     * work loop (bonus requirement 5 - real-time progress via polling).
     */
    public function reportProgress(int $percent): void
    {
        $percent = max(0, min(100, $percent));

        $this->task->newQuery()
            ->whereKey($this->task->getKey())
            ->update(['progress' => $percent]);

        $this->task->progress = $percent;
    }

    /**
     * Re-reads only the cancel_requested flag so a long-running processor
     * can stop between units of work shortly after a user cancels it,
     * without holding a lock on the whole row for the task's duration.
     */
    public function cancelRequested(): bool
    {
        return (bool) $this->task->newQuery()
            ->whereKey($this->task->getKey())
            ->value('cancel_requested');
    }

    public function task(): Task
    {
        return $this->task;
    }
}
