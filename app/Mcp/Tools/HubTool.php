<?php

namespace App\Mcp\Tools;

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Enums\InitiativeStatus;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Http\Resources\FileResource;
use App\Http\Resources\IssueResource;
use App\Http\Resources\IssueSummaryResource;
use App\Mcp\Cursor;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\Upload;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;

/**
 * What Hub's tools share: how they reply, and reading their arguments.
 *
 * A mistake of the caller's is thrown as a ValidationException, which laravel/mcp answers as a tool error with its
 * message, and doesn't log. So every message says what to do next.
 */
abstract class HubTool extends Tool
{
    /**
     * Added to a reply's short text when it has a next_cursor.
     */
    protected const string MORE = ' There are more: call again with next_cursor as cursor.';

    /**
     * The longest text a tool takes, in characters: as much as search reads.
     */
    protected const int MAX_TEXT = 100_000;

    /**
     * How many issues one argument can link.
     */
    protected const int MAX_LINKS = 20;

    /**
     * How many labels one argument can put on an issue or take off it.
     */
    protected const int MAX_LABELS_CHANGED = 20;

    /**
     * A refusal from a tool that changes things, its own or an action's, also says that nothing was changed.
     *
     * @throws ValidationException
     */
    public function handle(Request $request): ResponseFactory
    {
        try {
            // laravel/mcp ignores them, so a model would take unfiltered results as filtered.
            $this->refuseUnknownArguments($request);

            return $this->answer($request);
        } catch (ValidationException $refusal) {
            if (($this->annotations()['readOnlyHint'] ?? false) === true) {
                throw $refusal;
            }

            throw $this->refusal(collect($refusal->errors())->flatten()->push('Nothing was changed.')->implode(' '));
        }
    }

    /**
     * @throws ValidationException
     */
    abstract protected function answer(Request $request): ResponseFactory;

    /**
     * A short text, the data as JSON text for clients that don't read structured content, and the structured content.
     *
     * @param  array<string, mixed>  $data
     */
    protected function reply(string $summary, array $data): ResponseFactory
    {
        return Response::make([Response::text($summary), Response::text($this->json($data))])
            ->withStructuredContent($data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The reply of a tool that finished an upload: the file, and how it goes into Markdown.
     */
    protected function uploaded(Upload $upload): ResponseFactory
    {
        return $this->reply(
            "{$upload->name} is uploaded. Put markdown in a description or comment.",
            [...(new FileResource($upload))->resolve(), 'markdown' => $upload->markdown()],
        );
    }

    protected function refusal(string $message): ValidationException
    {
        return ValidationException::withMessages(['argument' => $message]);
    }

    /**
     * What the caller sent, to repeat to them: cut to 50 characters.
     */
    protected function repeated(mixed $value): string
    {
        $text = is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return mb_substr($text, 0, 50);
    }

    protected function counted(int $count, string $noun): string
    {
        return $count.' '.Str::plural($noun, $count);
    }

    /**
     * An issue in the reply of a tool that made or changed it. It reads project, initiative, labels.group and
     * parent.project.
     *
     * @return array<string, mixed>
     */
    protected function shown(Issue $issue): array
    {
        return [
            'id' => $issue->identifier(),
            'title' => $issue->title,
            'url' => route('issues.show', $issue->identifier()),
            'status' => $issue->status->label(),
            'status_type' => $issue->status->type()->value,
            'priority' => $issue->priority->label(),
            'labels' => IssueResource::labelsOf($issue),
            'initiative' => IssueResource::initiativeOf($issue),
            'parent' => $issue->parent === null ? null : (new IssueSummaryResource($issue->parent))->resolve(),
        ];
    }

    /**
     * The issue whose id is in an argument, in any case and with any spaces around it.
     *
     * @throws ValidationException
     */
    protected function issue(Request $request, string $argument): Issue
    {
        $given = $request->get($argument);

        if ($given === null) {
            throw $this->refusal("Give {$argument}: an issue's id, such as HUB-12.");
        }

        $id = $this->issueId($given);

        return Issue::findByIdentifier($id) ?? throw $this->noIssue($id);
    }

    private function noIssue(string $id): ValidationException
    {
        return $this->refusal("There's no issue {$this->repeated(Str::upper($id))}. Use search_issues to find it by its words.");
    }

    /**
     * A value that has an issue id's shape, trimmed.
     *
     * @throws ValidationException
     */
    protected function issueId(mixed $given): string
    {
        $id = is_string($given) ? Str::trim($given) : $given;

        if (! is_string($id) || preg_match('/\A[a-z][a-z0-9]*-[0-9]+\z/i', $id) !== 1) {
            throw $this->refusal("\"{$this->repeated($id)}\" isn't an issue's id. An id is a project's key and a number, such as HUB-12.");
        }

        return $id;
    }

    /**
     * An issue's id as Hub writes it: in capitals, and without leading zeros, so hub-012 is HUB-12.
     *
     * @throws ValidationException
     */
    protected function identifier(mixed $given): string
    {
        return (string) preg_replace('/-0+(?=[0-9])/', '-', Str::upper($this->issueId($given)));
    }

    /**
     * An argument that links() reads.
     */
    protected function linksSchema(JsonSchema $schema, string $description): Type
    {
        $ids = fn (string $means) => $schema->array()->items($schema->string())->description($means);

        return $schema->object([
            'blocks' => $ids('This issue blocks these, so they wait for it.'),
            'blocked_by' => $ids('This issue is blocked by these, so it waits for them.'),
            'related' => $ids('This issue is related to these, with no order.'),
        ])
            ->withoutAdditionalProperties()
            ->description("{$description} Each reads as a sentence from this issue: {\"blocked_by\": [\"HUB-3\"]} is \"this issue is blocked by HUB-3\".");
    }

    /**
     * The links in an argument, an object of lists of issue ids by the kind of link. Each issue has only its id, number
     * and project. None when it wasn't given.
     *
     * @return list<array{type: IssueLinkType, issue: Issue}>
     *
     * @throws ValidationException
     */
    protected function links(Request $request, string $argument): array
    {
        $given = $request->get($argument) ?? [];
        $takes = 'It takes blocks, blocked_by and related.';

        // An empty object arrives as an empty list.
        if (! is_array($given) || ($given !== [] && array_is_list($given))) {
            throw $this->refusal("{$argument} is an object, such as {\"blocked_by\": [\"HUB-12\"]}. {$takes}");
        }

        $named = [];

        foreach ($given as $key => $ids) {
            $type = IssueLinkType::tryFrom((string) $key);

            if ($type === IssueLinkType::DuplicateOf || $type === IssueLinkType::DuplicatedBy) {
                throw $this->refusal("{$argument} doesn't take {$type->value}. To mark a duplicate, call update_issue on the duplicate with duplicate_of. To undo it, give the duplicate another status.");
            }

            if ($type === null) {
                throw $this->refusal("There's no \"{$this->repeated((string) $key)}\" in {$argument}. {$takes}");
            }

            $ids ??= [];

            if (! is_array($ids) || ! array_is_list($ids)) {
                throw $this->refusal("{$type->value} in {$argument} is a list of issue ids, such as [\"HUB-12\"].");
            }

            foreach ($ids as $id) {
                $named[] = ['type' => $type, 'id' => $this->identifier($id)];
            }
        }

        if (count($named) > self::MAX_LINKS) {
            throw $this->refusal("{$argument} takes ".self::MAX_LINKS.' issues at most. Give the rest in another call.');
        }

        $issues = Issue::findManyByIdentifier(array_column($named, 'id'), ['id', 'project_id', 'number']);

        return array_map(fn (array $link): array => [
            'type' => $link['type'],
            'issue' => $issues->get($link['id']) ?? throw $this->noIssue($link['id']),
        ], $named);
    }

    /**
     * The text in an argument, exactly as given. Null when it wasn't.
     *
     * @throws ValidationException
     */
    protected function givenText(Request $request, string $argument, int $most = self::MAX_TEXT): ?string
    {
        $given = $request->get($argument);

        if ($given === null) {
            return null;
        }

        if (! is_string($given)) {
            throw $this->refusal("{$argument} has to be text.");
        }

        if (mb_strlen($given) > $most) {
            throw $this->refusal("{$argument} can be ".number_format($most).' characters at most. Shorten it.');
        }

        return $given;
    }

    /**
     * The whole number, 0 or more, in an argument. Null when it wasn't given.
     *
     * @param  string  $mistake  what to say after repeating one that isn't
     *
     * @throws ValidationException
     */
    protected function wholeNumber(Request $request, string $argument, string $mistake): ?int
    {
        $given = $request->get($argument);

        if ($given === null) {
            return null;
        }

        $number = is_string($given) ? Str::trim($given) : $given;

        if ((! is_int($number) && ! is_string($number)) || preg_match('/\A[0-9]{1,9}\z/', (string) $number) !== 1) {
            throw $this->refusal("\"{$this->repeated($given)}\" {$mistake}");
        }

        return (int) $number;
    }

    /**
     * The labels named in an argument, retired ones too. One that doesn't exist is refused, so that a mistake in
     * list_issues' `without_labels` never gives issues that should be left out.
     *
     * @return list<Label>
     *
     * @throws ValidationException
     */
    protected function namedLabels(Request $request, string $argument, int $most): array
    {
        $given = $request->get($argument) ?? [];

        if (! is_array($given) || ! array_is_list($given)) {
            throw $this->refusal("{$argument} is a list of label names. Use list_labels to see them.");
        }

        if (count($given) > $most) {
            throw $this->refusal("{$argument} takes {$most} label names at most. Give each label once, and fewer of them.");
        }

        return array_map(function (mixed $name): Label {
            // Postgres refuses a null byte.
            $label = is_string($name) && ! str_contains($name, "\0") ? Label::findByName($name) : null;

            return $label ?? throw $this->refusal("There's no label \"{$this->repeated($name)}\". Use list_labels to see them.");
        }, $given);
    }

    /**
     * The priority named in `priority`. Null when it wasn't given.
     *
     * @throws ValidationException
     */
    protected function priority(Request $request): ?IssuePriority
    {
        $given = $request->get('priority');

        if ($given === null) {
            return null;
        }

        foreach (IssuePriority::cases() as $priority) {
            // None is also taken as get_issue gives it, "No priority".
            if (in_array($given, [$priority->name, $priority->label()], true)) {
                return $priority;
            }
        }

        $names = implode(', ', array_column(IssuePriority::cases(), 'name'));

        throw $this->refusal("\"{$this->repeated($given)}\" isn't a priority. The priorities are {$names}.");
    }

    /**
     * The initiative whose id is in an argument.
     *
     * @throws ValidationException
     */
    protected function initiative(Request $request, string $argument): Initiative
    {
        $given = $request->get($argument);

        if ($given === null) {
            throw $this->refusal("Give {$argument}: an initiative's id, such as 3. Use list_initiatives to find it.");
        }

        $id = is_string($given) ? Str::trim($given) : $given;

        // No more digits than an id can have, since Postgres fails on a bigger number.
        if ((! is_int($id) && ! is_string($id)) || preg_match('/\A[1-9][0-9]{0,17}\z/', (string) $id) !== 1) {
            throw $this->refusal("\"{$this->repeated($id)}\" isn't an initiative's id. An id is a number, such as 3. Use list_initiatives to find it.");
        }

        return Initiative::query()->find((int) $id)
            ?? throw $this->refusal("There's no initiative {$id}. Use list_initiatives to find it.");
    }

    /**
     * The project whose key is in `project`, in any case. Null when none was given.
     *
     * @throws ValidationException
     */
    protected function project(Request $request): ?Project
    {
        $given = $request->get('project');

        if ($given === null) {
            return null;
        }

        $key = is_string($given) ? Project::normaliseKey($given) : null;
        $project = $key !== null && preg_match(Project::KEY_PATTERN, $key) === 1
            ? Project::query()->where('key', $key)->first()
            : null;

        if ($project !== null) {
            return $project;
        }

        $keys = app(ListProjectsWithTriageCounts::class)->handle()->pluck('key')->join(', ');

        throw $this->refusal("There's no project {$this->repeated($key ?? $given)}. ".($keys === '' ? 'There are no projects yet.' : "The keys are {$keys}."));
    }

    /**
     * @param  list<IssueStatus|InitiativeStatus>  $cases
     * @return list<string>
     */
    protected function statusNames(array $cases): array
    {
        return array_map(fn (IssueStatus|InitiativeStatus $status): string => $status->label(), $cases);
    }

    /**
     * The statuses named in `statuses`, each once. None when it wasn't given.
     *
     * @template TStatus of IssueStatus|InitiativeStatus
     *
     * @param  list<TStatus>  $cases
     * @return list<TStatus>
     *
     * @throws ValidationException
     */
    protected function statuses(Request $request, array $cases): array
    {
        $given = $request->get('statuses') ?? [];
        $names = implode(', ', $this->statusNames($cases));

        if (! is_array($given) || ! array_is_list($given)) {
            throw $this->refusal("statuses is a list of names. The statuses are {$names}.");
        }

        $named = array_map(fn (mixed $name): IssueStatus|InitiativeStatus => $this->statusNamed($name, $cases), $given);

        // Each is a value bound in the query, and Postgres takes only so many.
        return array_values(array_filter($cases, fn (IssueStatus|InitiativeStatus $status): bool => in_array($status, $named, true)));
    }

    /**
     * @template TStatus of IssueStatus|InitiativeStatus
     *
     * @param  list<TStatus>  $cases
     * @return TStatus
     *
     * @throws ValidationException
     */
    protected function statusNamed(mixed $name, array $cases): IssueStatus|InitiativeStatus
    {
        foreach ($cases as $status) {
            if ($status->label() === $name) {
                return $status;
            }
        }

        $names = implode(', ', $this->statusNames($cases));

        throw $this->refusal("\"{$this->repeated($name)}\" isn't a status. The statuses are {$names}.");
    }

    /**
     * The number in `cursor`, or null when it wasn't given.
     *
     * @throws ValidationException
     */
    protected function cursor(Request $request): ?int
    {
        return Cursor::read($this->name(), $request->get('cursor'));
    }

    protected function nextCursor(?int $number): ?string
    {
        return $number === null ? null : Cursor::write($this->name(), $number);
    }

    /**
     * The cursor for the page after a paginator's, or null on its last.
     *
     * @param  LengthAwarePaginator<int, covariant Model>  $page
     */
    protected function nextPageCursor(LengthAwarePaginator $page): ?string
    {
        return $this->nextCursor($page->hasMorePages() ? $page->currentPage() + 1 : null);
    }

    /**
     * @throws ValidationException
     */
    private function refuseUnknownArguments(Request $request): void
    {
        $taken = array_keys($this->schema(new JsonSchemaTypeFactory));

        foreach (array_keys($request->all()) as $argument) {
            if (! in_array((string) $argument, $taken, true)) {
                $takes = $taken === [] ? 'no arguments' : implode(', ', $taken);

                throw $this->refusal("There's no \"{$this->repeated((string) $argument)}\" here. {$this->name()} takes {$takes}.");
            }
        }
    }
}
