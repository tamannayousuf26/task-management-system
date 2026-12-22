<?php

namespace App\Services\TaskProcessors;

use App\Enums\TaskType;
use App\Models\Task;
use App\Models\TaskNotificationReceipt;
use Illuminate\Support\Facades\Log;

/**
 * Simulates sending a notification to a list of recipients.
 *
 * Idempotency is backed by a durable database receipt, not a cache. A unique
 * (task_id, recipient) constraint is the deduplication boundary, so Redis
 * eviction/restarts cannot cause a retry to send the same recipient twice.
 * The receipt is claimed before the simulated side effect, giving this
 * example an at-most-once guarantee. For a real external provider, the same
 * durable idempotency key should also be supplied to the provider so the
 * external operation is idempotent across worker crashes.
 */
class BulkNotificationProcessor extends AbstractTaskProcessor
{
    public static function type(): TaskType
    {
        return TaskType::BulkNotification;
    }

    public static function payloadRules(): array
    {
        return [
            'payload.recipients' => ['required', 'array', 'min:1', 'max:5000'],
            'payload.recipients.*' => ['email'],
            'payload.message' => ['required', 'string', 'max:2000'],
            'payload.simulate_failures' => ['nullable', 'integer', 'min:0', 'max:5'],
        ];
    }

    public function handle(Task $task, TaskProcessingContext $context): void
    {
        $this->maybeSimulateFailure($task);

        $recipients = $task->payload['recipients'] ?? [];
        $message = $task->payload['message'] ?? '';
        $total = count($recipients);

        foreach ($recipients as $index => $recipient) {
            if ($context->cancelRequested()) {
                throw new TaskCancelledException("Task {$task->id} was cancelled during processing.");
            }

            // The database unique constraint makes this atomic across all
            // workers/processes. If the row already exists, this recipient
            // has already been claimed for this task and must be skipped.
            $idempotencyKey = "{$task->idempotency_key}:notification:".hash('sha256', $recipient);

            $inserted = TaskNotificationReceipt::query()->insertOrIgnore([
                'task_id' => $task->id,
                'recipient' => $recipient,
                'idempotency_key' => $idempotencyKey,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $receipt = TaskNotificationReceipt::query()
                ->where('task_id', $task->id)
                ->where('recipient', $recipient)
                ->firstOrFail();

            if ($inserted === 1) {
                // Simulated send - swap for an external provider call in
                // production and pass $receipt->idempotency_key to it.
                Log::channel('tasks')->info('Notification sent', [
                    'task_id' => $task->id,
                    'recipient' => $recipient,
                    'message' => $message,
                    'idempotency_key' => $receipt->idempotency_key,
                ]);

                usleep(150_000);

                $receipt->forceFill(['sent_at' => now()])->save();
            } else {
                Log::channel('tasks')->info('Notification skipped as already claimed', [
                    'task_id' => $task->id,
                    'recipient' => $recipient,
                    'idempotency_key' => $receipt->idempotency_key,
                ]);
            }

            $context->reportProgress((int) round((($index + 1) / max($total, 1)) * 100));
        }
    }
}
