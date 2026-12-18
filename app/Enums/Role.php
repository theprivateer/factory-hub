<?php

namespace App\Enums;

/**
 * What a person is in Hub. Roles are names only for now: they gate nothing.
 */
enum Role: string
{
    case Admin = 'admin';
    case Member = 'member';
}
