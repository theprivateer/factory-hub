<?php

namespace App\Actions\Issues;

use App\Enums\IssueOrder;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * A page of every project's issues that match all the filters given. Each issue comes with its project and its labels
 * (by name, with their groups), and only the columns a list shows.
 *
 * The next page starts after the last issue given, not at a page number, so issues leaving the list between pages don't
 * make others be missed.
 */
class ListIssues
{
    public const int PER_PAGE = 50;

    /**
     * The most issues a caller can ask for by id at once: a page of them.
     */
    public const int MAX_IDS = self::PER_PAGE;

    /**
     * Where a priority comes when sorting by it: the most urgent first, and none last.
     */
    private const string RANK = 'case when priority = 0 then 5 else priority end';

    public function __construct(private SearchIssues $search) {}

    /**
     * The moment a caller means by `created_since`, or null when it can't be read. A date is from its start in UTC. A time
     * needs its zone, since it can't be guessed. Fractions of a second are dropped.
     */
    public static function momentFrom(string $given): ?CarbonImmutable
    {
        $pattern = '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})(?:T((?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?)(?:\.[0-9]+)?(Z|[+-](?:0[0-9]|1[0-4]):?[0-5][0-9]))?\z/i';

        if (preg_match($pattern, Str::trim($given), $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        $time = $parts[4] ?? '00:00';
        $zone = Str::upper($parts[5] ?? 'Z');

        return CarbonImmutable::parse("{$parts[1]}-{$parts[2]}-{$parts[3]}T{$time}{$zone}");
    }

    /**
     * An empty list or text is no filter, except for `ids`, where null is no filter and an empty list matches nothing.
     *
     * @param  list<IssueStatus>  $statuses  in any of them
     * @param  list<Label>  $labels  has all of them
     * @param  list<Label>  $withoutLabels  has none of them
     * @param  string  $text  words in the title or description, read as SearchIssues reads them
     * @param  list<int>|null  $ids  the issues' keys
     * @param  CarbonInterface|null  $createdSince  that second or later
     * @param  Issue|null  $after  the last issue already given. Its id, created_at and, when sorting by priority, the
     *                             priority it had then say where this page starts
     * @return array{issues: Collection<int, Issue>, total: int, hasMore: bool}
     */
    public function handle(
        IssueOrder $order = IssueOrder::Oldest,
        ?Project $project = null,
        array $statuses = [],
        array $labels = [],
        array $withoutLabels = [],
        ?Issue $parent = null,
        ?Initiative $initiative = null,
        string $text = '',
        ?array $ids = null,
        ?string $title = null,
        ?CarbonInterface $createdSince = null,
        ?Issue $after = null,
        int $perPage = self::PER_PAGE,
    ): array {
        // Each once, as each is a value bound in the query.
        $statuses = array_values(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => in_array($status, $statuses, true)));
        $labelIds = array_values(array_unique(array_column($labels, 'id')));
        $withoutIds = array_column($withoutLabels, 'id');

        $query = Issue::query()
            ->when($project !== null, fn (Builder $query) => $query->where('project_id', $project?->id))
            ->when($statuses !== [], fn (Builder $query) => $query->whereIn('status', $statuses))
            ->when($labelIds !== [], fn (Builder $query) => $query->whereHas('labels', fn (Builder $label) => $label->whereKey($labelIds), '=', count($labelIds)))
            ->when($withoutIds !== [], fn (Builder $query) => $query->whereDoesntHave('labels', fn (Builder $label) => $label->whereKey($withoutIds)))
            ->when($parent !== null, fn (Builder $query) => $query->where('parent_id', $parent?->id))
            ->when($initiative !== null, fn (Builder $query) => $query->where('initiative_id', $initiative?->id))
            ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
            ->when($title !== null, fn (Builder $query) => $query->where('title', Issue::normaliseTitle((string) $title)))
            // Laravel binds a date's own clock time, so it's made UTC first.
            ->when($createdSince !== null, fn (Builder $query) => $query->where('created_at', '>=', $createdSince?->toImmutable()->utc()->startOfSecond()));

        if ($text !== '') {
            $this->search->whereIssueHasWords($query, $text);
        }

        $total = $query->clone()->count();

        if ($after !== null) {
            $this->startAfter($query, $order, $after);
        }

        match ($order) {
            IssueOrder::Oldest => $query->orderBy('created_at')->orderBy('id'),
            IssueOrder::Newest => $query->orderByDesc('created_at')->orderByDesc('id'),
            IssueOrder::Priority => $query->orderByRaw(self::RANK)->orderBy('created_at')->orderBy('id'),
        };

        // One more than a page says whether there are more.
        $issues = $query
            ->select(['id', 'project_id', 'number', 'title', 'status', 'priority', 'created_at'])
            ->with(['project', 'labels' => fn ($labels) => $labels->orderBy('name'), 'labels.group'])
            ->limit($perPage + 1)
            ->get();

        return [
            'issues' => $issues->take($perPage),
            'total' => $total,
            'hasMore' => $issues->count() > $perPage,
        ];
    }

    /**
     * @param  Builder<Issue>  $query
     */
    private function startAfter(Builder $query, IssueOrder $order, Issue $after): void
    {
        match ($order) {
            IssueOrder::Oldest => $query->whereRaw('(created_at, id) > (?, ?)', [$after->created_at, $after->id]),
            IssueOrder::Newest => $query->whereRaw('(created_at, id) < (?, ?)', [$after->created_at, $after->id]),
            IssueOrder::Priority => $query->whereRaw('('.self::RANK.', created_at, id) > (?, ?, ?)', [
                $after->priority === IssuePriority::None ? 5 : $after->priority->value,
                $after->created_at,
                $after->id,
            ]),
        };
    }
}
