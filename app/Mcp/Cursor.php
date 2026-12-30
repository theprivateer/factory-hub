<?php

namespace App\Mcp;

use Illuminate\Validation\ValidationException;

/**
 * Where a tool's next page starts: the tool's name and a number, which is a page or a record's id. Clients are told only
 * to pass it back, so a tool can change what it keeps here.
 */
class Cursor
{
    public static function write(string $tool, int $number): string
    {
        return rtrim(strtr(base64_encode("{$tool}:{$number}"), '+/', '-_'), '=');
    }

    /**
     * The number in a tool's own cursor, or null when none was given.
     *
     * @throws ValidationException with `cursor`
     */
    public static function read(string $tool, mixed $cursor): ?int
    {
        if ($cursor === null) {
            return null;
        }

        $text = is_string($cursor) ? base64_decode(strtr($cursor, '-_', '+/'), true) : false;

        // Twelve digits at most, so that a page's offset is still a whole number.
        if ($text === false || preg_match('/\A'.preg_quote($tool, '/').':([1-9][0-9]{0,11})\z/', $text, $matches) !== 1) {
            throw self::refused();
        }

        return (int) $matches[1];
    }

    public static function refused(): ValidationException
    {
        return ValidationException::withMessages(['cursor' => "That cursor isn't from this tool. Leave it out to start again."]);
    }
}
