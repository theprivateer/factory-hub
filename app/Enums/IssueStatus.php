<?php

namespace App\Enums;

/**
 * The statuses every project uses, in the order they're shown. They're fixed in code, not set per project.
 */
enum IssueStatus: string
{
    case Triage = 'triage';
    case Backlog = 'backlog';
    case Todo = 'todo';
    case InProgress = 'in_progress';
    case InReview = 'in_review';
    case Done = 'done';
    case Canceled = 'canceled';
    case Duplicate = 'duplicate';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Triage => 'Triage',
            self::Backlog => 'Backlog',
            self::Todo => 'Todo',
            self::InProgress => 'In Progress',
            self::InReview => 'In Review',
            self::Done => 'Done',
            self::Canceled => 'Canceled',
            self::Duplicate => 'Duplicate',
        };
    }

    /**
     * Whether work on the issue is over, so lists leave it out unless it's asked for.
     */
    public function isClosed(): bool
    {
        return match ($this) {
            self::Done, self::Canceled, self::Duplicate => true,
            self::Triage, self::Backlog, self::Todo, self::InProgress, self::InReview => false,
        };
    }

    /**
     * The type programs rely on.
     */
    public function type(): StatusType
    {
        return match ($this) {
            self::Triage => StatusType::Triage,
            self::Backlog => StatusType::Backlog,
            self::Todo => StatusType::Unstarted,
            self::InProgress, self::InReview => StatusType::Started,
            self::Done => StatusType::Completed,
            self::Canceled => StatusType::Canceled,
            self::Duplicate => StatusType::Duplicate,
        };
    }
}
