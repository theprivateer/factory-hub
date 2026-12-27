<?php

namespace App\Enums;

/**
 * How a group of labels is applied: an issue gets at most one label from a pick-one group, and any number from a
 * pick-any group.
 */
enum LabelGroupType: string
{
    case PickOne = 'pick_one';
    case PickAny = 'pick_any';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::PickOne => 'Pick one',
            self::PickAny => 'Pick any',
        };
    }
}
