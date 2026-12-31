<?php

namespace App\Enums;

/**
 * The ways ApplyDescriptionEdit changes a description, an issue's or an initiative's. Programs give these names.
 */
enum DescriptionEdit: string
{
    case Append = 'append';
    case InsertBefore = 'insert_before';
    case InsertAfter = 'insert_after';
    case ReplaceText = 'replace_text';
    case ReplaceAll = 'replace_all';

    /**
     * Whether it needs a piece of the description to go by.
     */
    public function takesAnchor(): bool
    {
        return match ($this) {
            self::InsertBefore, self::InsertAfter, self::ReplaceText => true,
            self::Append, self::ReplaceAll => false,
        };
    }

    /**
     * Whether it puts something in place of text that's there, so giving nothing deletes it.
     */
    public function replaces(): bool
    {
        return match ($this) {
            self::ReplaceText, self::ReplaceAll => true,
            self::Append, self::InsertBefore, self::InsertAfter => false,
        };
    }
}
