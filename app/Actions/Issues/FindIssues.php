<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use Illuminate\Database\Eloquent\Collection;

/**
 * Finds issues for someone picking one, by identifier or part of the title: an exact identifier first, then titles
 * containing the text, in any case, newest first. Each comes with its project. Blank text finds nothing.
 */
class FindIssues
{
    /**
     * @return Collection<int, Issue>
     */
    public function handle(string $search, ?Issue $except = null, int $limit = 10): Collection
    {
        // Postgres refuses a null byte in text.
        $search = trim(str_replace("\0", '', $search));

        if ($search === '') {
            return new Collection;
        }

        $exact = Issue::findByIdentifier($search);

        if ($except?->is($exact)) {
            $exact = null;
        }

        // `\` escapes the next character in LIKE on Postgres but not on SQLite, so no escaping of it suits both.
        // Matching any one character instead does, and can only widen the results.
        $pattern = '%'.str_replace('\\', '_', $search).'%';

        $matches = Issue::query()
            ->whereLike('title', $pattern)
            ->whereKeyNot(array_filter([$except?->id, $exact?->id]))
            ->with('project')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get();

        if ($exact !== null) {
            $matches->prepend($exact->load('project'));
        }

        return $matches->take($limit);
    }
}
