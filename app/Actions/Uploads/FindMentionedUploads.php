<?php

namespace App\Actions\Uploads;

use App\Models\Upload;

/**
 * Finds the finished uploads some texts name by their address, `/uploads/<id>`, with or without a host, however many
 * texts there are.
 */
class FindMentionedUploads
{
    private const string PATTERN = '~/uploads/([0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})(?![0-9a-z-])~i';

    private const int CHUNK = 1000;

    /**
     * The ids a text names, once each, in the order they first appear. They may not be uploads at all.
     *
     * @return list<string>
     */
    public static function idsIn(string $text): array
    {
        preg_match_all(self::PATTERN, $text, $matches);

        return array_values(array_unique(array_map(strtolower(...), $matches[1])));
    }

    /**
     * @param  iterable<string>  $texts
     * @return array<string, Upload> by id
     */
    public function handle(iterable $texts): array
    {
        $ids = [];

        foreach ($texts as $text) {
            $ids = [...$ids, ...self::idsIn($text)];
        }

        $found = [];

        foreach (array_chunk(array_values(array_unique($ids)), self::CHUNK) as $chunk) {
            foreach (Upload::query()->whereKey($chunk)->whereNotNull('finished_at')->get() as $upload) {
                $found[$upload->id] = $upload;
            }
        }

        return $found;
    }
}
