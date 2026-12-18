<?php

namespace App\Enums;

/**
 * How urgent an issue is, stored as Linear's numbers (None 0, then Urgent 1 to Low 4), so they copy straight across.
 */
enum IssuePriority: int
{
    case None = 0;
    case Urgent = 1;
    case High = 2;
    case Medium = 3;
    case Low = 4;

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::None => 'No priority',
            self::Urgent => 'Urgent',
            self::High => 'High',
            self::Medium => 'Medium',
            self::Low => 'Low',
        };
    }
}
