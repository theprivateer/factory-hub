<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\SearchIssues as SearchEveryIssue;
use App\Enums\IssueStatus;
use App\Http\Resources\IssueSummaryResource;
use App\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('search_issues')]
#[Description('Searches issues by the words in their titles, descriptions and comments, best match first. Every word has to be in one place (the title and description together, or one comment), so use two or three words, then fewer, or "or" between them. "Quotes" make a phrase, and no word can be excluded. An issue\'s id as the query gives that issue alone, whatever the filters. get_issue gives a result in full.')]
#[IsReadOnly]
class SearchIssues extends HubTool
{
    public const int PER_PAGE = 25;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'query' => $schema->string()->description('The words to search for, or an issue\'s id.')->required(),
            'project' => $schema->string()->description("A project's key, such as HUB, for its issues only."),
            'statuses' => $schema->array()
                ->items($schema->string()->enum(array_map(fn (IssueStatus $status): string => $status->label(), IssueStatus::cases())))
                ->description('Only these statuses. Without it, every status is searched, finished ones too.'),
            'cursor' => $schema->string()->description('next_cursor from the last page, for the next one.'),
        ];
    }

    protected function answer(Request $request): ResponseFactory
    {
        $search = app(SearchEveryIssue::class);
        $query = $this->wantedQuery($request, $search);
        $project = $this->project($request);
        $statuses = $this->statuses($request, IssueStatus::cases());
        $number = $this->cursor($request) ?? 1;

        $exact = $search->exact($query);

        if ($exact !== null) {
            $results = [$exact->load('project')];
            $total = 1;
            $next = null;
        } else {
            $page = $search->handle($query, $project, $statuses, self::PER_PAGE, $number);
            $results = $page->items();
            $total = $page->total();
            $next = $this->nextCursor($page->hasMorePages() ? $page->currentPage() + 1 : null);
        }

        $said = "\"{$this->repeated($query)}\"";
        $summary = match ($total) {
            0 => "No issues match {$said}.",
            1 => "1 issue matches {$said}, best first.",
            default => "{$total} issues match {$said}, best first.",
        };

        return $this->reply($summary.($next === null ? '' : self::MORE), [
            'query' => $query,
            'total' => $total,
            'results' => array_map(fn (Issue $issue): array => (new IssueSummaryResource($issue))->resolve(), $results),
            'next_cursor' => $next,
        ]);
    }

    /**
     * @throws ValidationException
     */
    private function wantedQuery(Request $request, SearchEveryIssue $search): string
    {
        $given = $request->get('query');

        if (! is_string($given) || $search->clean($given) === '') {
            throw $this->refusal('Give query: the words to search for, such as two or three from the title.');
        }

        // Refused rather than cut, so nobody takes the results to be for all of it.
        if (mb_strlen(Str::trim($given)) > SearchEveryIssue::MAX_LENGTH) {
            throw $this->refusal('A query can be '.SearchEveryIssue::MAX_LENGTH.' characters at most. Search for fewer words.');
        }

        return $search->clean($given);
    }
}
