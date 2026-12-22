<?php

namespace App\Console\Commands;

use App\Enums\TaskStatus;
use App\Models\Task;
use App\Services\TaskService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Safety net (Bonus 2) for the scenario the job's own try/catch cannot
 * cover: a worker process that is killed (OOM, `kill -9`, host crash,
 * deploy) mid-task never reaches ProcessTaskJob::handle()'s catch block
 * or failed(), so the task would otherwise sit in "processing" forever.
 *
 * Run on a schedule (see bootstrap/app.php withSchedule) this finds tasks
 * that have been "processing" for longer than a sane ceiling and either
 * re-queues them (if attempts remain) or marks them permanently failed -
 * the exact same transition ProcessTaskJob uses on a normal failure, just
 * triggered by a timeout instead of a caught exception.
 */
class CleanupStaleTasks extends Command
{
    protected $signature = 'tasks:cleanup-stale {--minutes=30 : How long a task may sit in "processing" before it is considered stuck}';

    protected $description = 'Reclaim tasks stuck in "processing" (e.g. due to a crashed worker) by retrying or failing them.';

    public function handle(TaskService $taskService): int
    {
        $threshold = now()->subMinutes((int) $this->option('minutes'));

        $staleTasks = Task::query()
            ->where('status', TaskStatus::Processing)
            ->where('started_at', '<', $threshold)
            ->lockForUpdate()
            ->get();

        if ($staleTasks->isEmpty()) {
            $this->info('No stale tasks found.');

            return self::SUCCESS;
        }

        foreach ($staleTasks as $task) {
            DB::transaction(function () use ($task, $taskService) {
                // Re-check inside the transaction/lock in case a worker
                // completed it in the split second between the query above
                // and now.
                $fresh = Task::query()->whereKey($task->id)->lockForUpdate()->first();

                if (! $fresh || $fresh->status !== TaskStatus::Processing) {
                    return;
                }

                $taskService->log($fresh, 'stale_task_detected', 'Task exceeded the maximum allowed processing time.');

                // If the user already requested cancellation, a crashed worker
                // must not turn that request into an automatic retry.
                if ($fresh->cancel_requested) {
                    $fresh->update([
                        'status' => TaskStatus::Cancelled,
                        'cancel_requested' => false,
                    ]);
                    $taskService->log($fresh, 'task_cancelled', 'Stale task was cancelled after the worker stopped.');
                    return;
                }

                if ($fresh->attempts < $fresh->max_attempts) {
                    $fresh->update(['status' => TaskStatus::Pending, 'cancel_requested' => false]);
                    $taskService->dispatch($fresh);
                    $taskService->log($fresh, 'retry_scheduled', 'Stale task re-queued for another attempt.');
                } else {
                    $fresh->update([
                        'status' => TaskStatus::Failed,
                        'failed_at' => now(),
                        'error_message' => 'Task exceeded maximum processing time and was abandoned by its worker.',
                    ]);
                    $taskService->log($fresh, 'task_failed', 'Stale task marked as permanently failed.');
                }
            });
        }

        $this->info("Reclaimed {$staleTasks->count()} stale task(s).");

        return self::SUCCESS;
    }
}
