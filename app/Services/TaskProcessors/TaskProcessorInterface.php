<?php

namespace App\Services\TaskProcessors;

use App\Enums\TaskType;
use App\Models\Task;

/**
 * Contract every task-type handler implements. New task types are added by
 * writing a new class implementing this interface and registering it in
 * TaskProcessorFactory - nothing in the job, controller, or database layer
 * needs to change (Open/Closed principle, per requirement 5).
 */
interface TaskProcessorInterface
{
    /**
     * Perform the actual work for the task. Must throw on failure so the
     * caller (ProcessTaskJob) can catch it, log it, and let Laravel's
     * retry/backoff mechanics take over.
     */
    public function handle(Task $task, TaskProcessingContext $context): void;

    /**
     * The TaskType this processor is responsible for.
     */
    public static function type(): TaskType;

    /**
     * Validation rules applied to `payload` for this task type, keyed the
     * same way Laravel validator rules are (see StoreTaskRequest).
     */
    public static function payloadRules(): array;
}
