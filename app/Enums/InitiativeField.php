<?php

namespace App\Enums;

/**
 * The parts of an initiative whose changes are kept as InitiativeChange rows. Its description has a history of its own
 * (DescriptionVersion).
 */
enum InitiativeField: string
{
    case Name = 'name';
    case Summary = 'summary';
    case Status = 'status';

    /**
     * The name people see.
     */
    public function label(): string
    {
        return match ($this) {
            self::Name => 'Name',
            self::Summary => 'Summary',
            self::Status => 'Status',
        };
    }
}
