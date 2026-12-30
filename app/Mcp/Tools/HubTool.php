<?php

namespace App\Mcp\Tools;

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
use App\Mcp\Cursor;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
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
     * @throws ValidationException
     */
    public function handle(Request $request): ResponseFactory
    {
        // laravel/mcp ignores them, so a model would take unfiltered results as filtered.
        $this->refuseUnknownArguments($request);

        return $this->answer($request);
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

        return Issue::findByIdentifier($id)
            ?? throw $this->refusal("There's no issue {$this->repeated(Str::upper($id))}. Use search_issues to find it by its words.");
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

        $named = array_map(function (mixed $name) use ($cases, $names): IssueStatus|InitiativeStatus {
            foreach ($cases as $status) {
                if ($status->label() === $name) {
                    return $status;
                }
            }

            throw $this->refusal("\"{$this->repeated($name)}\" isn't a status. The statuses are {$names}.");
        }, $given);

        // Each is a value bound in the query, and Postgres takes only so many.
        return array_values(array_filter($cases, fn (IssueStatus|InitiativeStatus $status): bool => in_array($status, $named, true)));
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
