<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\ListIssues as ListEveryIssue;
use App\Actions\Issues\SearchIssues;
use App\Enums\IssueOrder;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\StatusType;
use App\Http\Resources\IssueListResource;
use App\Mcp\Cursor;
use App\Models\Issue;
use App\Models\Label;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_issues')]
#[Description('Lists the issues that match every filter given, or every issue with none, 50 at a time, oldest first unless sort says otherwise. Finished issues are included unless statuses or status_types leaves them out. To find an issue by what it\'s about, comments included, best match first, use search_issues. get_issue gives a result in full.')]
#[IsReadOnly]
class ListIssues extends HubTool
{
    public const int MAX_IDS = 50;

    /**
     * In each of `labels` and `without_labels`. Each name is a query of its own.
     */
    public const int MAX_LABELS = 50;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'project' => $schema->string()->description("A project's key, such as HUB, for its issues only."),
            'statuses' => $schema->array()
                ->items($schema->string()->enum($this->statusNames(IssueStatus::cases())))
                ->description('Only these statuses. With status_types too, an issue in either matches.'),
            'status_types' => $schema->array()
                ->items($schema->string()->enum(array_column(StatusType::cases(), 'value')))
                ->description('Only statuses of these types: started is In Progress and In Review, unstarted is Todo.'),
            'labels' => $schema->array()->items($schema->string())->description('Up to '.self::MAX_LABELS.' label names. An issue must have all of them.'),
            'without_labels' => $schema->array()->items($schema->string())->description('Up to '.self::MAX_LABELS.' label names. An issue must have none of them.'),
            'parent' => $schema->string()->description("An issue's id, such as HUB-12, for its direct sub-issues."),
            'initiative' => $schema->integer()->description("An initiative's id, such as 3, for its issues."),
            'text' => $schema->string()->description('Words in the title and description, not comments. Every word has to be there. "Quotes" make a phrase, and "or" is either side.'),
            'ids' => $schema->array()->items($schema->string())->description('Up to '.self::MAX_IDS." issue ids. Any with no such issue come back in missing_ids. One that another filter leaves out doesn't."),
            'title' => $schema->string()->description('The exact title, with the same capitals.'),
            'created_since' => $schema->string()->description('Created at this moment or later: a date, such as 2026-12-18 (from 00:00 UTC), or a time with its zone, such as 2026-12-18T09:30:00+11:00.'),
            'sort' => $schema->string()
                ->enum(array_column(IssueOrder::cases(), 'value'))
                ->description('oldest (the default), newest, or priority: Urgent first and none last, the oldest first in each.'),
            'cursor' => $schema->string()->description('next_cursor from the last page, for the next one. Send the same filters and sort with it.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $order = $this->order($request);
        $identifiers = $this->identifiers($request);
        $found = $identifiers === null ? null : Issue::findManyByIdentifier($identifiers, ['id', 'project_id', 'number']);
        $given = $request->get('parent');
        $initiative = $request->get('initiative');

        ['issues' => $issues, 'total' => $total, 'hasMore' => $hasMore] = app(ListEveryIssue::class)->handle(
            order: $order,
            project: $this->project($request),
            statuses: [...$this->statuses($request, IssueStatus::cases()), ...$this->statusesOfTypes($request)],
            labels: $this->labels($request, 'labels'),
            withoutLabels: $this->labels($request, 'without_labels'),
            parent: $given === null ? null : $this->issue($request, 'parent'),
            initiative: $initiative === null ? null : $this->initiative($request, 'initiative'),
            text: $this->text($request),
            ids: $found === null ? null : array_values($found->map(fn (Issue $issue): int => $issue->id)->all()),
            title: $this->exactTitle($request),
            createdSince: $this->createdSince($request),
            after: $this->after($request),
        );

        $last = $issues->last();
        // The priority goes with the id, as it may change before the next page is asked for.
        $next = $this->nextCursor($hasMore && $last !== null ? $last->id * 10 + $last->priority->value : null);
        $said = match ($order) {
            IssueOrder::Oldest => 'oldest first',
            IssueOrder::Newest => 'newest first',
            IssueOrder::Priority => 'most urgent first',
        };
        $summary = $total === 0 ? 'No issues match.' : "{$this->counted($total, 'issue')}, {$said}.";

        return $this->reply($summary.($next === null ? '' : self::MORE), [
            'total' => $total,
            'issues' => IssueListResource::collection($issues)->resolve(),
            'missing_ids' => array_values(array_diff($identifiers ?? [], $found?->keys()->all() ?? [])),
            'next_cursor' => $next,
        ]);
    }

    /**
     * The last issue of the page before, with the priority it had then. It's never saved.
     *
     * @throws ValidationException
     */
    private function after(Request $request): ?Issue
    {
        $number = $this->cursor($request);

        if ($number === null) {
            return null;
        }

        $priority = IssuePriority::tryFrom($number % 10) ?? throw Cursor::refused();
        $issue = Issue::query()->whereKey(intdiv($number, 10))->first(['id', 'created_at']) ?? throw Cursor::refused();
        $issue->priority = $priority;

        return $issue;
    }

    /**
     * @throws ValidationException
     */
    private function order(Request $request): IssueOrder
    {
        $given = $request->get('sort');

        if ($given === null) {
            return IssueOrder::Oldest;
        }

        return (is_string($given) ? IssueOrder::tryFrom($given) : null)
            ?? throw $this->refusal("\"{$this->repeated($given)}\" isn't a sort. Use oldest, newest or priority.");
    }

    /**
     * Every status of the types named in `status_types`.
     *
     * @return list<IssueStatus>
     *
     * @throws ValidationException
     */
    private function statusesOfTypes(Request $request): array
    {
        $given = $request->get('status_types') ?? [];
        $names = implode(', ', array_column(StatusType::cases(), 'value'));

        if (! is_array($given) || ! array_is_list($given)) {
            throw $this->refusal("status_types is a list of types. The types are {$names}.");
        }

        $types = array_map(fn (mixed $name): StatusType => (is_string($name) ? StatusType::tryFrom($name) : null)
            ?? throw $this->refusal("\"{$this->repeated($name)}\" isn't a status type. The types are {$names}."), $given);

        return array_values(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => in_array($status->type(), $types, true)));
    }

    /**
     * The labels named in an argument, retired ones too. One that doesn't exist is refused, so that a mistake in
     * `without_labels` never gives issues that should be left out.
     *
     * @return list<Label>
     *
     * @throws ValidationException
     */
    private function labels(Request $request, string $argument): array
    {
        $given = $request->get($argument) ?? [];

        if (! is_array($given) || ! array_is_list($given)) {
            throw $this->refusal("{$argument} is a list of label names. Use list_labels to see them.");
        }

        if (count($given) > self::MAX_LABELS) {
            throw $this->refusal("{$argument} takes ".self::MAX_LABELS.' label names at most. Give each label once, and fewer of them.');
        }

        return array_map(function (mixed $name): Label {
            // Postgres refuses a null byte.
            $label = is_string($name) && ! str_contains($name, "\0") ? Label::findByName($name) : null;

            return $label ?? throw $this->refusal("There's no label \"{$this->repeated($name)}\". Use list_labels to see them.");
        }, $given);
    }

    /**
     * The ids in `ids`, each once, as Hub writes them. Null when it wasn't given.
     *
     * @return list<string>|null
     *
     * @throws ValidationException
     */
    private function identifiers(Request $request): ?array
    {
        $given = $request->get('ids');

        if ($given === null) {
            return null;
        }

        $wrongSize = 'ids is a list of 1 to '.self::MAX_IDS.' issue ids, such as HUB-12. Leave it out to list every issue.';

        if (! is_array($given) || ! array_is_list($given) || $given === []) {
            throw $this->refusal($wrongSize);
        }

        $identifiers = array_values(array_unique(array_map(
            // Without leading zeros, so hub-012 is found as HUB-12 and not also reported missing.
            fn (mixed $id): string => (string) preg_replace('/-0+(?=[0-9])/', '-', Str::upper($this->issueId($id))),
            $given,
        )));

        if (count($identifiers) > self::MAX_IDS) {
            throw $this->refusal($wrongSize);
        }

        return $identifiers;
    }

    /**
     * @throws ValidationException
     */
    private function text(Request $request): string
    {
        $given = $request->get('text');

        if ($given === null) {
            return '';
        }

        $search = app(SearchIssues::class);

        if (! is_string($given) || $search->clean($given) === '') {
            throw $this->refusal('text is the words to look for in titles and descriptions. Leave it out to list every issue.');
        }

        if (mb_strlen(Str::trim($given)) > SearchIssues::MAX_LENGTH) {
            throw $this->refusal('text can be '.SearchIssues::MAX_LENGTH.' characters at most. Use fewer words.');
        }

        return $search->clean($given);
    }

    /**
     * @throws ValidationException
     */
    private function exactTitle(Request $request): ?string
    {
        $given = $request->get('title');

        if ($given === null) {
            return null;
        }

        if (! is_string($given) || Issue::normaliseTitle($given) === '') {
            throw $this->refusal("title is an issue's exact title. Leave it out to list every issue.");
        }

        return $given;
    }

    /**
     * A date is from its start in UTC. A time needs its zone, since it can't be guessed. Fractions of a second are
     * dropped.
     *
     * @throws ValidationException
     */
    private function createdSince(Request $request): ?CarbonImmutable
    {
        $given = $request->get('created_since');

        if ($given === null) {
            return null;
        }

        $pattern = '/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})(?:T((?:[01][0-9]|2[0-3]):[0-5][0-9](?::[0-5][0-9])?)(?:\.[0-9]+)?(Z|[+-](?:0[0-9]|1[0-4]):?[0-5][0-9]))?\z/i';

        if (! is_string($given) || preg_match($pattern, Str::trim($given), $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw $this->refusal('created_since is a date, such as 2026-12-18, or a time with its zone, such as 2026-12-18T09:30:00Z.');
        }

        $time = $parts[4] ?? '00:00';
        $zone = Str::upper($parts[5] ?? 'Z');

        return CarbonImmutable::parse("{$parts[1]}-{$parts[2]}-{$parts[3]}T{$time}{$zone}");
    }
}
