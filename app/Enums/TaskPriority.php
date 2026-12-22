<?php

namespace App\Enums;

enum TaskPriority: string
{
    case Low = 'low';
    case Normal = 'normal';
    case High = 'high';
    case Critical = 'critical';

    /**
     * Maps priority to the queue name it is dispatched onto. Workers are
     * started listening to queues in this exact order (see config/queue.php
     * `priority_queues` and the README worker command) so that a queue is
     * drained completely before the next, lower-priority, one is touched.
     */
    public function queue(): string
    {
        return $this->value;
    }

    /**
     * Numeric weight, higher = more urgent. Useful for sorting/reporting.
     */
    public function weight(): int
    {
        return match ($this) {
            self::Critical => 4,
            self::High => 3,
            self::Normal => 2,
            self::Low => 1,
        };
    }
}
