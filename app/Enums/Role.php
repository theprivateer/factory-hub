<?php

namespace App\Enums;

/**
 * What a person is in Hub. The `admin` gate (AppServiceProvider) is true only for an admin, and it opens the Admin page;
 * everything else is the same for both.
 */
enum Role: string
{
    case Admin = 'admin';
    case Member = 'member';

    public function label(): string
    {
        return match ($this) {
            self::Admin => 'Admin',
            self::Member => 'Member',
        };
    }
}
