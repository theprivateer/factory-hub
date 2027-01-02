<?php

namespace App\Actions\Linear;

use App\Models\Issue;
use Carbon\CarbonImmutable;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use SensitiveParameter;
use stdClass;

/**
 * Reads from Linear's GraphQL API with a personal API key (docs/linear-import.md). It gives back the whole of a list or
 * nothing: an answer that's partial, or not in the form asked for, is a failure and never an empty list.
 *
 * Every failure is a LinearReadFailed, which says nothing secret or private. So never call throw() on a response here,
 * as Laravel's message quotes the body, and never let a client's own exception out.
 *
 * @phpstan-type LinearTeam array{id: string, name: string, key: string}
 * @phpstan-type LinearLabel array{id: string, name: string, color: string, description: string|null, isGroup: bool, groupType: 'singleSelect'|'multiSelect'|null, createdAt: string, parent: array{id: string}|null, team: array{key: string}|null, retiredBy: array{id: string}|null}
 * @phpstan-type LinearProject array{id: string, name: string, description: string, content: string|null, trashed: bool|null, createdAt: string, status: array{type: 'backlog'|'planned'|'started'|'paused'|'completed'|'canceled'}, teams: array{nodes: list<array{id: string, key: string}>, pageInfo: array{hasNextPage: false}}}
 * @phpstan-type LinearRelation array{id: string, type: 'blocks'|'duplicate'|'related'|'similar', relatedIssue: array{id: string}}
 * @phpstan-type LinearIssue array{id: string, number: int, title: string, description: string|null, priority: int, createdAt: string, updatedAt: string, startedAt: string|null, completedAt: string|null, trashed: bool|null, labelIds: list<string>, previousIdentifiers: list<string>, state: array{name: string, type: string}, team: array{id: string, key: string}, project: array{id: string}|null, parent: array{id: string}|null, relations: array{nodes: list<LinearRelation>, pageInfo: array{hasNextPage: false}}}
 */
class LinearApi
{
    private const string ADDRESS = 'https://api.linear.app/graphql';

    /** How many times each request is tried, a second apart, when Linear is down. */
    private const int TRIES = 3;

    /** The most Linear gives at once. */
    private const int PAGE_SIZE = 250;

    /** How many issues to ask for at once. A query can cost 10,000 points, and an issue with its links is about 130. */
    private const int ISSUES_PAGE_SIZE = 50;

    /** Postgres can't keep a null byte. */
    private const string NO_NULL_BYTE = 'not_regex:/\x00/';

    /** How Linear writes a time, always in UTC. */
    private const array TIME = ['required', 'string', self::TIME_PATTERN, 'date'];

    private const array TIME_OR_NULL = ['present', 'nullable', 'string', self::TIME_PATTERN, 'date'];

    private const string TIME_PATTERN = 'regex:/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(\.\d+)?Z\z/';

    /**
     * Check the key without asking Linear anything.
     *
     * @throws LinearReadFailed
     */
    public function ensureKey(): void
    {
        if ($this->key() === '') {
            throw new LinearReadFailed('Set LINEAR_API_KEY first (docs/linear-import.md).');
        }

        // The HTTP client would quote one that can't go in a header.
        if (preg_match('/\A[\x21-\x7E]+\z/', $this->key()) !== 1) {
            throw new LinearReadFailed("LINEAR_API_KEY has a space or another character that a key can't have.");
        }
    }

    /**
     * Every team the key can see, besides archived ones.
     *
     * @return non-empty-list<LinearTeam>
     *
     * @throws LinearReadFailed
     */
    public function teams(): array
    {
        /** @var list<LinearTeam> $teams */
        $teams = $this->everyPage('teams', 'id name key', [
            'id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
            'name' => ['required', 'string', self::NO_NULL_BYTE],
            'key' => ['required', 'string', self::NO_NULL_BYTE],
        ]);

        if ($teams === []) {
            throw new LinearReadFailed('Linear gave no teams. Check what the key in LINEAR_API_KEY can see.');
        }

        return $teams;
    }

    /**
     * Every label and group of labels the key can see, the workspace's and the teams', besides archived ones. It can't
     * tell whether Linear gives retired ones, so they come with `retiredBy` when it does.
     *
     * @return list<LinearLabel>
     *
     * @throws LinearReadFailed
     */
    public function labels(): array
    {
        /** @var list<LinearLabel> $labels */
        $labels = $this->everyPage(
            'issueLabels',
            'id name color description isGroup groupType createdAt parent { id } team { key } retiredBy { id }',
            [
                'id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                'name' => ['required', 'string', self::NO_NULL_BYTE],
                'color' => ['required', 'string'],
                'description' => ['present', 'nullable', 'string', self::NO_NULL_BYTE],
                'isGroup' => ['required', 'boolean:strict'],
                'groupType' => ['present', 'nullable', 'string', 'in:singleSelect,multiSelect'],
                'createdAt' => self::TIME,
                'parent' => ['present', 'nullable', 'array', 'required_array_keys:id'],
                'parent.id' => ['filled', 'string'],
                'team' => ['present', 'nullable', 'array', 'required_array_keys:key'],
                'team.key' => ['filled', 'string'],
                'retiredBy' => ['present', 'nullable', 'array', 'required_array_keys:id'],
                'retiredBy.id' => ['filled', 'string'],
            ],
            // The validator passes over empty text, whatever the rule.
            notEmpty: ['groupType', 'parent', 'team', 'retiredBy'],
        );

        return $labels;
    }

    /**
     * Every project the key can see, archived ones too, with its teams. One in the trash has `trashed`, if Linear gives it
     * at all.
     *
     * The number of teams is limited, as what a query costs is multiplied by it. A project in more of them is a failure,
     * so that none is missed. One with no teams isn't, as Linear gives only those the key can see.
     *
     * @return list<LinearProject>
     *
     * @throws LinearReadFailed
     */
    public function projects(): array
    {
        /** @var list<LinearProject> $projects */
        $projects = $this->everyPage(
            'projects',
            'id name description content trashed createdAt status { type } teams(first: 10) { nodes { id key } pageInfo { hasNextPage } }',
            [
                'id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                'name' => ['required', 'string', self::NO_NULL_BYTE],
                'description' => ['present', 'string', self::NO_NULL_BYTE],
                'content' => ['present', 'nullable', 'string', self::NO_NULL_BYTE],
                'trashed' => ['present', 'nullable', 'boolean:strict'],
                'createdAt' => self::TIME,
                'status' => ['required', 'array', 'required_array_keys:type'],
                'status.type' => ['filled', 'string', 'in:backlog,planned,started,paused,completed,canceled'],
                'teams' => ['required', 'array', 'required_array_keys:nodes,pageInfo'],
                'teams.nodes.*' => ['required', 'array'],
                'teams.nodes.*.id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                'teams.nodes.*.key' => ['required', 'string', self::NO_NULL_BYTE],
                'teams.pageInfo' => ['filled', 'array', 'required_array_keys:hasNextPage'],
                'teams.pageInfo.hasNextPage' => ['filled', 'boolean:strict', 'declined'],
            ],
            notEmpty: ['trashed'],
            arguments: ', includeArchived: true',
            lists: ['teams.nodes'],
        );

        return $projects;
    }

    /**
     * Every issue the key can see, archived ones and those in the trash too, with the links that go out from it. Linear
     * gives each link once, on the issue it goes from.
     *
     * A page is smaller than the others', as the links multiply what it costs. An issue with more links than are asked for
     * is a failure, so that none is missed. Labels are only their ids, which come whole, and so do the identifiers an issue
     * had before it moved between teams.
     *
     * @return list<LinearIssue>
     *
     * @throws LinearReadFailed
     */
    public function issues(): array
    {
        /** @var list<LinearIssue> $issues */
        $issues = $this->everyPage(
            'issues',
            'id number title description priority createdAt updatedAt startedAt completedAt trashed labelIds previousIdentifiers state { name type } team { id key } project { id } parent { id } relations(first: 50) { nodes { id type relatedIssue { id } } pageInfo { hasNextPage } }',
            [
                'id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                // Linear's schema has both of these as floats, such as 5.0.
                'number' => ['required', 'numeric:strict', 'integer', 'between:1,'.Issue::NUMBER_MAX],
                'priority' => ['required', 'numeric:strict', 'integer', 'between:0,4'],
                'title' => ['required', 'string', self::NO_NULL_BYTE],
                'description' => ['present', 'nullable', 'string', self::NO_NULL_BYTE],
                'createdAt' => self::TIME,
                'updatedAt' => self::TIME,
                'startedAt' => self::TIME_OR_NULL,
                'completedAt' => self::TIME_OR_NULL,
                'trashed' => ['present', 'nullable', 'boolean:strict'],
                'labelIds.*' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                // Any text, as one that isn't an identifier is passed over.
                'previousIdentifiers.*' => ['string'],
                'state' => ['required', 'array', 'required_array_keys:name,type'],
                'state.name' => ['filled', 'string', self::NO_NULL_BYTE],
                'state.type' => ['filled', 'string', 'in:triage,backlog,unstarted,started,completed,canceled,duplicate'],
                'team' => ['required', 'array', 'required_array_keys:id,key'],
                'team.id' => ['filled', 'string', 'max:255', self::NO_NULL_BYTE],
                'team.key' => ['filled', 'string', self::NO_NULL_BYTE],
                'project' => ['present', 'nullable', 'array', 'required_array_keys:id'],
                'project.id' => ['filled', 'string', 'max:255', self::NO_NULL_BYTE],
                'parent' => ['present', 'nullable', 'array', 'required_array_keys:id'],
                'parent.id' => ['filled', 'string', 'max:255', self::NO_NULL_BYTE],
                'relations' => ['required', 'array', 'required_array_keys:nodes,pageInfo'],
                'relations.nodes.*' => ['required', 'array'],
                'relations.nodes.*.id' => ['required', 'string', 'max:255', self::NO_NULL_BYTE],
                'relations.nodes.*.type' => ['required', 'string', 'in:blocks,duplicate,related,similar'],
                'relations.nodes.*.relatedIssue' => ['required', 'array', 'required_array_keys:id'],
                'relations.nodes.*.relatedIssue.id' => ['filled', 'string', 'max:255', self::NO_NULL_BYTE],
                'relations.pageInfo' => ['filled', 'array', 'required_array_keys:hasNextPage'],
                'relations.pageInfo.hasNextPage' => ['filled', 'boolean:strict', 'declined'],
            ],
            notEmpty: ['startedAt', 'completedAt', 'trashed', 'project', 'parent'],
            arguments: ', includeArchived: true',
            lists: ['labelIds', 'previousIdentifiers', 'relations.nodes'],
            pageSize: self::ISSUES_PAGE_SIZE,
        );

        return array_map(fn (array $issue): array => [
            ...$issue,
            'number' => (int) $issue['number'],
            'priority' => (int) $issue['priority'],
        ], $issues);
    }

    /**
     * Read a list to its end, and check everything in it. Something given twice, as when the list changes between pages,
     * is kept once.
     *
     * @param  string  $list  the list's name in Linear's API
     * @param  array<string, list<string>>  $rules  for each thing in it
     * @param  list<string>  $notEmpty  fields that can be null but not empty text
     * @param  string  $arguments  more of the list's arguments, each after a comma
     * @param  list<string>  $lists  fields that have to be a list, by path, and can be an empty one
     * @return list<array<string, mixed>>
     */
    private function everyPage(string $list, string $fields, array $rules, array $notEmpty = [], string $arguments = '', array $lists = [], int $pageSize = self::PAGE_SIZE): array
    {
        $query = "query (\$first: Int, \$after: String) { {$list}(first: \$first, after: \$after{$arguments}) { nodes { {$fields} } pageInfo { hasNextPage endCursor } } }";
        $found = [];
        $read = [];
        $after = null;

        do {
            $answer = $this->ask($query, $after, $pageSize);
            $nodes = data_get($answer, "data.{$list}.nodes");
            $hasNextPage = data_get($answer, "data.{$list}.pageInfo.hasNextPage");
            $after = data_get($answer, "data.{$list}.pageInfo.endCursor");

            if (! is_array($nodes) || ! is_bool($hasNextPage)) {
                throw $this->unreadable($list, 'nodes or pageInfo');
            }

            foreach ($nodes as $node) {
                $node = $this->checked($node, $list, $rules, $notEmpty, $lists);
                $found[$node['id']] ??= $node;
            }

            if ($hasNextPage && (! is_string($after) || $after === '' || isset($read[$after]))) {
                throw $this->unreadable($list, 'endCursor');
            }

            if ($hasNextPage) {
                $read[$after] = true;
            }
        } while ($hasNextPage);

        return array_values($found);
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @param  list<string>  $notEmpty
     * @param  list<string>  $lists
     * @return array<string, mixed>
     */
    private function checked(mixed $node, string $list, array $rules, array $notEmpty, array $lists): array
    {
        if (! $node instanceof stdClass) {
            throw $this->unreadable($list, 'nodes');
        }

        // Before it's made an array, where an empty object would look like an empty list.
        $notLists = array_filter($lists, fn (string $field): bool => ! is_array(data_get($node, $field)));

        /** @var array<string, mixed> $node */
        $node = json_decode((string) json_encode($node), true);

        // Only the fields' names: the messages could quote what's in them.
        $wrong = [...Validator::make($node, $rules)->errors()->keys(), ...$notLists];

        foreach ($notEmpty as $field) {
            if (is_string($node[$field] ?? null) && trim($node[$field]) === '') {
                $wrong[] = $field;
            }
        }

        if ($wrong !== []) {
            throw $this->unreadable($list, implode(', ', $wrong));
        }

        return $node;
    }

    /**
     * Ask Linear, and again if it's down. Any other failure, and any error at all beside the data, ends it.
     */
    private function ask(string $query, ?string $after, int $pageSize): stdClass
    {
        $this->ensureKey();

        for ($try = 1; $try <= self::TRIES; $try++) {
            if ($try > 1) {
                Sleep::for(1)->second();
            }

            $response = $this->send($query, $after, $pageSize, $this->key());

            if ($response === null) {
                continue;
            }

            // Objects, as in an array an empty one would look like an empty list.
            $answer = json_decode($response->body());
            $codes = $this->errorCodes($answer);

            if ($response->status() === 429 || in_array('RATELIMITED', $codes, true)) {
                throw $this->limited($response);
            }

            if (! $response->serverError()) {
                return $this->accepted($response->status(), $answer, $codes);
            }
        }

        throw new LinearReadFailed($response === null
            ? "Linear couldn't be reached."
            : "Linear is having trouble ({$response->status()}).");
    }

    /**
     * @return Response|null null when no whole answer came
     */
    private function send(string $query, ?string $after, int $pageSize, #[SensitiveParameter] string $key): ?Response
    {
        try {
            return Http::connectTimeout(5)
                ->timeout(30)
                ->acceptJson()
                ->withUserAgent('Hub')
                // A personal key goes as it is, without "Bearer".
                ->withHeader('Authorization', $key)
                ->withoutRedirecting()
                ->post(self::ADDRESS, ['query' => $query, 'variables' => ['first' => $pageSize, 'after' => $after]]);
        } catch (ConnectionException|RequestException|TransferException) {
            return null;
        }
    }

    /**
     * The answer, if it's the whole of what was asked for.
     *
     * @param  list<string|null>  $codes  of the errors in it
     */
    private function accepted(int $status, mixed $answer, array $codes): stdClass
    {
        $code = $codes[0] ?? null;
        $shown = $code !== null && preg_match('/\A[A-Z_]{1,40}\z/', $code) === 1 ? "{$status}, {$code}" : (string) $status;

        return match (true) {
            in_array($status, [401, 403], true) => throw new LinearReadFailed("Linear refused Hub ({$shown}). Check LINEAR_API_KEY."),
            $status >= 300 && $status < 400 => throw new LinearReadFailed("Linear sent Hub to another address that it won't follow ({$status})."),
            $status !== 200, $codes !== [] => throw new LinearReadFailed("Linear didn't give what Hub asked for ({$shown}). Check LINEAR_API_KEY. If it's right, Hub may need a change."),
            ! $answer instanceof stdClass => throw new LinearReadFailed("Linear's answer couldn't be read: it isn't a JSON object."),
            default => $answer,
        };
    }

    /**
     * The code of each error in an answer, null for one without. Errors in a form Hub doesn't know count as one.
     *
     * @return list<string|null>
     */
    private function errorCodes(mixed $answer): array
    {
        $errors = data_get($answer, 'errors');

        if ($errors === null || $errors === []) {
            return [];
        }

        return array_map(function (mixed $error): ?string {
            $code = data_get($error, 'extensions.code');

            return is_string($code) ? $code : null;
        }, is_array($errors) ? array_values($errors) : [null]);
    }

    /**
     * When to try again, by Linear's word or in a minute.
     */
    private function limited(Response $response): LinearReadFailed
    {
        $wait = $response->header('retry-after');
        $seconds = preg_match('/\A\d{1,6}\z/', $wait) === 1 ? (int) $wait : 60;
        $tryAgainAt = CarbonImmutable::now()->addSeconds($seconds)->utc()->format('Y-m-d H:i:s');

        return new LinearReadFailed("Linear's limit is reached ({$response->status()}). Try again after {$tryAgainAt} UTC.");
    }

    private function unreadable(string $list, string $fields): LinearReadFailed
    {
        return new LinearReadFailed("Linear's answer isn't in the form Hub expects. In {$list}, look at: {$fields}.");
    }

    private function key(): string
    {
        return (string) config('services.linear.api_key');
    }
}
