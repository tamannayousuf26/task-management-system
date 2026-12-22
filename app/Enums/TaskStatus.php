<?php

namespace App\Enums;

enum TaskStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /**
     * States from which a task can still be moved into "processing".
     */
    public static function retryable(): array
    {
        return [self::Failed];
    }

    /**
     * States from which cancellation is allowed.
     */
    public static function cancellable(): array
    {
        return [self::Pending, self::Processing];
    }

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Failed, self::Cancelled], true);
    }
}
