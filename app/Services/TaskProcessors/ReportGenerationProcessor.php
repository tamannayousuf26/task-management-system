<?php

namespace App\Services\TaskProcessors;

use App\Enums\TaskType;
use App\Models\Task;
use Illuminate\Support\Facades\Log;

/**
 * Simulates generating a (potentially large) report. Real implementation
 * would query/aggregate data and write a file (CSV/PDF/XLSX) to storage,
 * e.g. via the `xlsx`/`pdf` skills, and store the resulting path/URL on
 * the task once complete.
 */
class ReportGenerationProcessor extends AbstractTaskProcessor
{
    public static function type(): TaskType
    {
        return TaskType::ReportGeneration;
    }

    public static function payloadRules(): array
    {
        return [
            'payload.month' => ['nullable', 'date_format:Y-m'],
            'payload.simulate_failures' => ['nullable', 'integer', 'min:0', 'max:5'],
        ];
    }

    public function handle(Task $task, TaskProcessingContext $context): void
    {
        $this->maybeSimulateFailure($task);

        Log::channel('tasks')->info('Generating report', [
            'task_id' => $task->id,
            'month' => $task->payload['month'] ?? null,
        ]);

        // Simulated multi-stage report build: gather data -> aggregate -> render.
        $this->simulateWork($task, $context, steps: 5, secondsPerStep: 0.6);

        $reportPath = "reports/{$task->id}.txt";

        // Idempotent write: keyed by the task's own (unique) id, so if this
        // handler runs twice for the same task it just overwrites the same
        // file rather than producing a duplicate report.
        \Illuminate\Support\Facades\Storage::disk('local')->put(
            $reportPath,
            "Report for task {$task->id}\nMonth: ".($task->payload['month'] ?? 'n/a')."\nGenerated at: ".now()
        );
    }
}
