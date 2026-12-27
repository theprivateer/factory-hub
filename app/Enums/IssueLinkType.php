<?php

namespace App\Enums;

/**
 * The ways one issue links to another, named from the first issue's end, in the order they're shown: `A blocks B` is
 * `B blocked by A`. Only Related, Blocks and DuplicateOf are stored; `asStored()` turns the other two round.
 */
enum IssueLinkType: string
{
    case Related = 'related';
    case Blocks = 'blocks';
    case BlockedBy = 'blocked_by';
    case DuplicateOf = 'duplicate_of';
    case DuplicatedBy = 'duplicated_by';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Related => 'Related',
            self::Blocks => 'Blocks',
            self::BlockedBy => 'Blocked by',
            self::DuplicateOf => 'Duplicate of',
            self::DuplicatedBy => 'Duplicated by',
        };
    }

    /**
     * The same link named from the other issue's end. Related has no direction, so it's its own inverse.
     */
    public function inverse(): self
    {
        return match ($this) {
            self::Related => self::Related,
            self::Blocks => self::BlockedBy,
            self::BlockedBy => self::Blocks,
            self::DuplicateOf => self::DuplicatedBy,
            self::DuplicatedBy => self::DuplicateOf,
        };
    }

    /**
     * Whether rows are kept under this type.
     */
    public function isStored(): bool
    {
        return match ($this) {
            self::Related, self::Blocks, self::DuplicateOf => true,
            self::BlockedBy, self::DuplicatedBy => false,
        };
    }

    /**
     * How a link of this type between two issues is kept: its ends and type, turned round when the type isn't stored.
     * A related link goes from the lower issue id.
     *
     * @return array{int, int, self}
     */
    public function asStored(int $fromId, int $toId): array
    {
        if (! $this->isStored() || ($this === self::Related && $fromId > $toId)) {
            return [$toId, $fromId, $this->inverse()];
        }

        return [$fromId, $toId, $this];
    }
}
