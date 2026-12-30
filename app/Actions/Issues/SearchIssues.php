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
     * @param  int|null  $page  null for the request's
     * @return LengthAwarePaginator<int, Issue>
     */
    public function handle(string $text, ?Project $project = null, array $statuses = [], int $perPage = self::PER_PAGE, ?int $page = null): LengthAwarePaginator
    {
        $words = $this->words($this->clean($text));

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
            ->paginate($perPage, page: $page);
    }

    /**
     * Limit a query of issues to those whose title and description have a text's words, without ranking them.
     *
     * @param  Builder<Issue>  $query
     */
    public function whereIssueHasWords(Builder $query, string $text): void
    {
        $query->whereRaw("issues.search @@ websearch_to_tsquery('english', ?)", [$this->words($this->clean($text))]);
    }

    /**
     * A text as Postgres is asked for it. `/`, `.`, `<` and `>` become spaces, as they do in what's indexed. Outside
     * quotes, a `-` that isn't part of a word would exclude what follows, so it's dropped, except before a number:
     * `-9` is indexed with its sign, and quoting it keeps the sign.
     */
    private function words(string $text): string
    {
        $parts = explode('"', str_replace(['/', '.', '<', '>'], ' ', $text));

        // Every other part is outside quotes, starting with the first. A quote left open runs to the end.
        for ($i = 0; $i < count($parts); $i += 2) {
            $parts[$i] = (string) preg_replace_callback(
                '/(?<![\p{L}\p{M}\p{N}])(?:-+([0-9]\S*)|-)/u',
                fn (array $match): string => isset($match[1]) ? " \"-{$match[1]}\" " : ' ',
                $parts[$i],
            );
        }

        return implode('"', $parts);
    }

    /**
     * A table's rows that hold the words, each with its issue's id and how relevant it is. Where the words are comes
     * first: 2 for a title, 1 for the rest of an issue, 0 for a comment. ts_rank, which is never more than 1, orders
     * those alike. It can't do both: with several words it adds up mentions, whatever their weight.
     */
    private function matching(string $table, string $issueColumn, string $words): QueryBuilder
    {
        $query = "websearch_to_tsquery('english', ?)";
        $rank = "ts_rank(search, {$query})";
        $bindings = [$words];

        if ($table === 'issues') {
            $rank = "case when ts_filter(search, '{a}') @@ {$query} then 2 else 1 end + {$rank}";
            $bindings = [$words, $words];
        }

        return DB::table($table)
            ->select("{$issueColumn} as issue_id")
            ->selectRaw("{$rank} as relevance", $bindings)
            ->whereRaw("search @@ {$query}", [$words]);
    }
}
