<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use Illuminate\Database\Eloquent\Builder;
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

        if ($exact !== null && $except !== null && $exact->is($except)) {
            $exact = null;
        }

        $matches = Issue::query()
            ->whereLike('title', "%{$search}%")
            ->when($except !== null, fn (Builder $query) => $query->whereKeyNot($except?->id))
            ->when($exact !== null, fn (Builder $query) => $query->whereKeyNot($exact?->id))
            ->with('project')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit($exact === null ? $limit : $limit - 1)
            ->get();

        if ($exact !== null) {
            $matches->prepend($exact->load('project'));
        }

        return $matches->take($limit);
    }
}
