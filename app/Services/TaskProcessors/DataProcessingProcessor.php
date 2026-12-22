<?php

namespace App\Services\TaskProcessors;

use App\Enums\TaskType;
use App\Models\Task;
use Illuminate\Support\Facades\Log;

/**
 * Simulates crunching a large dataset in chunks, reporting progress as it
 * goes - representative of e.g. importing/normalizing uploaded rows.
 */
class DataProcessingProcessor extends AbstractTaskProcessor
{
    private const CHUNK_SIZE = 1000;

    public static function type(): TaskType
    {
        return TaskType::DataProcessing;
    }

    public static function payloadRules(): array
    {
        return [
            'payload.records' => ['required', 'integer', 'min:1', 'max:1000000'],
            'payload.simulate_failures' => ['nullable', 'integer', 'min:0', 'max:5'],
        ];
    }

    public function handle(Task $task, TaskProcessingContext $context): void
    {
        $this->maybeSimulateFailure($task);

        $records = (int) ($task->payload['records'] ?? 0);
        $chunks = max(1, (int) ceil($records / self::CHUNK_SIZE));

        Log::channel('tasks')->info('Data processing started', [
            'task_id' => $task->id,
            'records' => $records,
            'chunks' => $chunks,
        ]);

        for ($chunk = 1; $chunk <= $chunks; $chunk++) {
            if ($context->cancelRequested()) {
                throw new TaskCancelledException("Task {$task->id} was cancelled during processing.");
            }

            // Simulate the cost of processing one chunk of records.
            usleep(200_000);

            $context->reportProgress((int) round(($chunk / $chunks) * 100));
        }
    }
}
