<?php

namespace App\Actions\Connections;

use Carbon\CarbonImmutable;

/**
 * What one person has connected through one OAuth client, such as Claude, however many tokens it's had.
 */
final readonly class Connection
{
    public function __construct(
        public int $personId,
        public string $personName,
        public string $clientId,
        public string $clientName,
        public CarbonImmutable $connectedAt,
        public ?CarbonImmutable $lastUsedAt,
    ) {}
}
