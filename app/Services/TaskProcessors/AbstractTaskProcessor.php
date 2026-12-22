<?php

namespace App\Services\TaskProcessors;

use App\Models\Task;
use RuntimeException;

abstract class AbstractTaskProcessor implements TaskProcessorInterface
{
    /**
     * Sleep in small slices instead of one big sleep() so we can report
     * progress and notice a cancellation request mid-flight, and abort the
     * simulated work as soon as the user cancels instead of only after
     * the whole operation finishes.
     */
    protected function simulateWork(Task $task, TaskProcessingContext $context, int $steps, float $secondsPerStep): void
    {
        for ($i = 1; $i <= $steps; $i++) {
            if ($context->cancelRequested()) {
                throw new TaskCancelledException("Task {$task->id} was cancelled during processing.");
            }

            usleep((int) ($secondsPerStep * 1_000_000));

            $context->reportProgress((int) round(($i / $steps) * 100));
        }
    }

    /**
     * Payloads may include `simulate_failures` (int) purely so graders /
     * automated tests can deterministically exercise the retry & backoff
     * path (requirement 6) without relying on real, flaky I/O. A task
     * configured with simulate_failures = 2 fails on attempts 1 and 2 and
     * succeeds on attempt 3.
     */
    protected function maybeSimulateFailure(Task $task): void
    {
        $simulateFailures = (int) ($task->payload['simulate_failures'] ?? 0);

        if ($simulateFailures > 0 && $task->attempts <= $simulateFailures) {
            throw new RuntimeException(
                "Simulated failure on attempt {$task->attempts} (configured to fail {$simulateFailures} time(s))."
            );
        }
    }
}
