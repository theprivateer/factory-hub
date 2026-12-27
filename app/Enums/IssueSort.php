<?php

namespace App\Enums;

/**
 * The orders a project's issues can be listed in, in the order they're offered.
 */
enum IssueSort: string
{
    case Priority = 'priority';
    case Newest = 'newest';
    case Updated = 'updated';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Priority => 'Priority',
            self::Newest => 'Newest',
            self::Updated => 'Recently updated',
        };
    }
}
