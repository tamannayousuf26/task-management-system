<?php

namespace App\Enums;

enum TaskType: string
{
    case ReportGeneration = 'report_generation';
    case BulkNotification = 'bulk_notification';
    case DataProcessing = 'data_processing';

    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }
}
