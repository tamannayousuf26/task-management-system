<?php

namespace App\Services\TaskProcessors;

use App\Enums\TaskType;
use InvalidArgumentException;

/**
 * Central registry mapping a TaskType to the processor class that handles
 * it. Adding a new task type is a two-step, additive change:
 *
 *   1. Add a case to App\Enums\TaskType.
 *   2. Add a class implementing TaskProcessorInterface here.
 *
 * Nothing else in the system (job, controller, migrations) needs to
 * change, satisfying the "no big if/elseif" requirement.
 */
class TaskProcessorFactory
{
    /** @var array<string, class-string<TaskProcessorInterface>> */
    private static array $map = [
        // 'report_generation' => ReportGenerationProcessor::class, etc.
    ];

    public static function make(TaskType $type): TaskProcessorInterface
    {
        $class = static::registry()[$type->value] ?? null;

        if (! $class) {
            throw new InvalidArgumentException("No processor registered for task type [{$type->value}].");
        }

        return app($class);
    }

    /**
     * @return array<string, class-string<TaskProcessorInterface>>
     */
    public static function registry(): array
    {
        return [
            TaskType::ReportGeneration->value => ReportGenerationProcessor::class,
            TaskType::BulkNotification->value => BulkNotificationProcessor::class,
            TaskType::DataProcessing->value => DataProcessingProcessor::class,
        ];
    }

    public static function rulesFor(TaskType $type): array
    {
        return static::make($type)::payloadRules();
    }
}
