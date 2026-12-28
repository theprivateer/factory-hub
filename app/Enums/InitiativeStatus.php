<?php

namespace App\Enums;

/**
 * Where an initiative is, in the order they're shown.
 */
enum InitiativeStatus: string
{
    case Backlog = 'backlog';
    case Planned = 'planned';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Canceled = 'canceled';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Backlog => 'Backlog',
            self::Planned => 'Planned',
            self::InProgress => 'In Progress',
            self::Completed => 'Completed',
            self::Canceled => 'Canceled',
        };
    }

    /**
     * Whether work on the initiative is over, so the list leaves it out unless it's asked for.
     */
    public function isClosed(): bool
    {
        return match ($this) {
            self::Completed, self::Canceled => true,
            self::Backlog, self::Planned, self::InProgress => false,
        };
    }
}
