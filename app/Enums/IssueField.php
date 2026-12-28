<?php

namespace App\Enums;

/**
 * The parts of an issue whose changes are kept as IssueChange rows. Its status and description have histories of their
 * own (IssueStatusChange and DescriptionVersion). A link is kept on both issues, a parent on the sub-issue only.
 */
enum IssueField: string
{
    case Title = 'title';
    case Priority = 'priority';
    case Reporter = 'reporter';
    case Initiative = 'initiative';
    case Label = 'label';
    case Link = 'link';
    case Parent = 'parent';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Title => 'Title',
            self::Priority => 'Priority',
            self::Reporter => 'Reporter',
            self::Initiative => 'Initiative',
            self::Label => 'Label',
            self::Link => 'Link',
            self::Parent => 'Parent',
        };
    }
}
