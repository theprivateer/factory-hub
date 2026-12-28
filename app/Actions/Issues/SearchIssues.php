<?php

namespace App\Actions\Issues;

use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Searches every project's issues by the words in their titles, descriptions and comments, a page at a time, best match
 * first and then newest. The page number is the request's, as Laravel's paginator reads it. Each issue comes with its
 * project, and only the columns a result shows.
 *
 * All the words have to be in one place: the title and description together, or one comment. They match whole words,
 * with English endings ("widgets" finds "widget"). `"quoted words"` are a phrase and `or` is either side. A word can't
 * be excluded: an issue could still match through another of its comments.
 *
 * Someone who types an issue's id wants that issue, so a caller asks exact() first. With no statuses asked for, handle()
 * includes every one, finished issues too.
 */
class SearchIssues
{
    public const int PER_PAGE = 50;

    /**
     * How much of a text is searched for. It also keeps each word below the length at which Postgres refuses a query.
     */
    public const int MAX_LENGTH = 200;

    /**
     * A text as it can be searched for and shown again: it can come from an address, holding anything.
     */
    public function clean(string $text): string
    {
        $text = Str::trim(mb_scrub(str_replace("\0", '', $text)));

        return Str::trim(mb_substr($text, 0, self::MAX_LENGTH));
    }

    /**
     * The issue whose id is the whole text, in any case. Null when it isn't an id or there's no such issue.
     */
    public function exact(string $text): ?Issue
    {
        return Issue::findByIdentifier(Str::trim(mb_scrub($text)));
    }

    /**
     * @param  list<IssueStatus>  $statuses
     * @return LengthAwarePaginator<int, Issue>
     */
    public function handle(string $text, ?Project $project = null, array $statuses = [], int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        // `/` and `.` become spaces, as they do in what's indexed. A `-` excludes a word only when it isn't part of one.
        $words = preg_replace('/(?<![\p{L}\p{M}\p{N}])-/u', ' ', str_replace(['/', '.'], ' ', $this->clean($text)));

        $found = $this->matching('issues', 'id', $words)->unionAll($this->matching('comments', 'issue_id', $words));

        // An issue matching in several places is listed once, by the best of them.
        $best = DB::query()->fromSub($found, 'found')->selectRaw('issue_id, max(relevance) as relevance')->groupBy('issue_id');

        return Issue::query()
            ->select(['issues.id', 'issues.project_id', 'issues.number', 'issues.title', 'issues.status'])
            ->joinSub($best, 'best', 'best.issue_id', '=', 'issues.id')
            ->when($project !== null, fn (Builder $query) => $query->where('issues.project_id', $project?->id))
            ->when($statuses !== [], fn (Builder $query) => $query->whereIn('issues.status', $statuses))
            ->with('project')
            ->orderByDesc('best.relevance')
            ->orderByDesc('issues.created_at')
            ->orderByDesc('issues.id')
            ->paginate($perPage);
    }

    /**
     * A table's rows that hold the words, each with its issue's id and how well it matches. ts_rank, not ts_rank_cd,
     * which adds up every mention, so that a long description could come before a title.
     */
    private function matching(string $table, string $issueColumn, string $words): QueryBuilder
    {
        $query = "websearch_to_tsquery('english', ?)";

        return DB::table($table)
            ->select("{$issueColumn} as issue_id")
            ->selectRaw("ts_rank(search, {$query}) as relevance", [$words])
            ->whereRaw("search @@ {$query}", [$words]);
    }
}
