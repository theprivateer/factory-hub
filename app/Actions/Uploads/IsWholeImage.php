<?php

namespace App\Actions\Uploads;

/**
 * Whether an image goes on to its end, for the four kinds shown to a model. Reading its size only reads the start, so
 * one that's cut off passes that. It doesn't decode, so damage in the middle isn't found.
 *
 * Whatever follows the end is allowed, since phones and cameras add to their pictures.
 */
class IsWholeImage
{
    /**
     * @param  string  $type  what the bytes start as: `image/png`, `image/jpeg`, `image/gif` or `image/webp`
     */
    public function handle(#[\SensitiveParameter] string $bytes, string $type): bool
    {
        return match ($type) {
            'image/png' => str_contains($bytes, "IEND\xAE\x42\x60\x82"),
            'image/jpeg' => $this->jpeg($bytes),
            'image/gif' => $this->gif($bytes),
            'image/webp' => $this->webp($bytes),
            default => false,
        };
    }

    /**
     * Follows the markers to the one that ends the picture. Segments are stepped over by their length, so the end of a
     * thumbnail inside one isn't taken for the picture's, and what's appended is never read.
     */
    private function jpeg(string $bytes): bool
    {
        $length = strlen($bytes);
        $at = 2;

        while ($at < $length && ($at = strpos($bytes, "\xFF", $at)) !== false && $at + 1 < $length) {
            $marker = ord($bytes[$at + 1]);

            if ($marker === 0xD9) {
                return true;
            }

            if ($marker === 0xFF) {
                // Padding before a marker.
                $at++;
            } elseif ($marker <= 0x01 || ($marker >= 0xD0 && $marker <= 0xD8)) {
                // These have no length, and 0x00 is an 0xFF in the picture's data.
                $at += 2;
            } elseif ($at + 3 < $length) {
                $at += 2 + (ord($bytes[$at + 2]) << 8 | ord($bytes[$at + 3]));
            } else {
                return false;
            }
        }

        return false;
    }

    /**
     * Follows the blocks to the trailer.
     */
    private function gif(string $bytes): bool
    {
        $length = strlen($bytes);

        if ($length < 13) {
            return false;
        }

        $at = 13 + $this->gifColourTable(ord($bytes[10]));
        $pictures = 0;

        while ($at < $length) {
            if ($bytes[$at] === ';') {
                return true;
            }

            if ($bytes[$at] === '!') {
                $at += 2;
            } elseif ($bytes[$at] === ',' && $at + 9 < $length) {
                $at += 11 + $this->gifColourTable(ord($bytes[$at + 9]));
                $pictures++;
            } else {
                // Something else in place of the trailer, after a whole picture. A file that's cut off runs out instead.
                return $pictures > 0 && $bytes[$at] !== ',';
            }

            // The block's data, in pieces that each start with their length, up to an empty one.
            do {
                if ($at >= $length) {
                    return false;
                }

                $size = ord($bytes[$at]);
                $at += 1 + $size;
            } while ($size > 0);
        }

        return false;
    }

    private function gifColourTable(int $flags): int
    {
        return ($flags & 0x80) === 0 ? 0 : 3 * (2 << ($flags & 0x07));
    }

    /**
     * The file says how long it is, after its first 8 bytes. One byte short is allowed: some writers count a last
     * padding byte and leave it off.
     */
    private function webp(string $bytes): bool
    {
        if (strlen($bytes) < 12) {
            return false;
        }

        /** @var array{1: int} $size */
        $size = unpack('V', $bytes, 4);

        return strlen($bytes) >= 7 + $size[1];
    }
}
