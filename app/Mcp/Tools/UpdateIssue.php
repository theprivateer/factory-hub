<?php

namespace App\Mcp\Tools;

use App\Actions\Issues\AddComment as AddOneComment;
use App\Actions\Issues\UpdateIssue as UpdateOneIssue;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Http\Resources\IssueResource;
use App\Http\Resources\IssueSummaryResource;
use App\Mcp\Concerns\ActsAsCaller;
use App\Models\Issue;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('update_issue')]
#[Description('Changes an issue\'s status, title, priority, initiative, parent, labels and links, and adds a comment to go with them. Give only what should change. Everything in a call happens together, or none of it when any part is refused. Labels and links that aren\'t named stay. The reply lists what changed, and nothing when it was all so already. edit_description changes the description, and add_comment only comments.')]
#[IsReadOnly(false)]
#[IsDestructive(true)]
#[IsIdempotent(false)]
#[IsOpenWorld(false)]
class UpdateIssue extends HubTool
{
    use ActsAsCaller;

    /**
     * In each of `add_labels` and `remove_labels`.
     */
    private const int MAX_LABELS = 20;

    private const array CLEARABLE = ['initiative', 'parent'];

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->string()->description("The issue's id, such as HUB-12.")->required(),
            'status' => $schema->string()
                ->enum($this->statusNames(IssueStatus::cases()))
                ->description('The status to move it to. For Duplicate, give duplicate_of. Any other status stops it being a duplicate.'),
            'duplicate_of' => $schema->string()->description("The original's id. It moves this issue to Duplicate, and replaces any other original."),
            'title' => $schema->string()->description('A new title, up to 255 characters.'),
            'priority' => $schema->string()
                ->enum([...array_column(IssuePriority::cases(), 'name'), IssuePriority::None->label()])
                ->description('None and No priority are the same.'),
            'initiative' => $schema->integer()->description("The id of an initiative in the issue's project, such as 3."),
            'parent' => $schema->string()->description('The id of the issue to make this one a sub-issue of.'),
            'clear' => $schema->array()
                ->items($schema->string()->enum(self::CLEARABLE))
                ->description('Which of these to empty. Leaving one out, or giving null for it, keeps it as it is.'),
            'add_labels' => $schema->array()->items($schema->string())
                ->description('Up to '.self::MAX_LABELS.' label names. A group that allows one label refuses a second, unless the first is in remove_labels.'),
            'remove_labels' => $schema->array()->items($schema->string())->description('Up to '.self::MAX_LABELS.' label names.'),
            'add_links' => $this->linksSchema($schema, 'Links to add, up to '.self::MAX_LINKS.' issues in all, with the same keys as the links in get_issue.'),
            'remove_links' => $this->linksSchema($schema, 'Links to remove, up to '.self::MAX_LINKS.' issues in all.'),
            'comment' => $schema->string()->description('A comment to add with the change, in Markdown, such as the reason for it. The same comment sent again within '.AddOneComment::REPEAT_MINUTES." minutes isn't added twice, even if something else changes."),
        ];
    }

    private function linksSchema(JsonSchema $schema, string $description): Type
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

    protected function answer(Request $request): ResponseFactory
    {
        $issue = $this->issue($request, 'id');
        $clear = $this->fieldsToClear($request);

        $changes = [
            'title' => $this->givenText($request, 'title'),
            'status' => $request->get('status') === null ? null : $this->statusNamed($request->get('status'), IssueStatus::cases()),
            'duplicateOf' => $request->get('duplicate_of') === null ? null : $this->issue($request, 'duplicate_of'),
            'priority' => $this->priority($request),
            'initiative' => $request->get('initiative') === null ? null : $this->initiative($request, 'initiative'),
            'clearInitiative' => in_array('initiative', $clear, true),
            'parent' => $request->get('parent') === null ? null : $this->issue($request, 'parent'),
            'clearParent' => in_array('parent', $clear, true),
            'addLabels' => $this->namedLabels($request, 'add_labels', self::MAX_LABELS),
            'removeLabels' => $this->namedLabels($request, 'remove_labels', self::MAX_LABELS),
            'addLinks' => $this->links($request, 'add_links'),
            'removeLinks' => $this->links($request, 'remove_links'),
            'comment' => $this->givenText($request, 'comment'),
        ];

        if (array_filter($changes, fn (mixed $change): bool => ! in_array($change, [null, false, []], true)) === []) {
            throw $this->refusal('Give something to change as well as the id, such as status, add_labels or comment.');
        }

        ['issue' => $updated, 'changes' => $changed, 'comment' => $comment] = app(UpdateOneIssue::class)
            ->handle($this->actor($request), $issue, ...$changes);

        $summary = $changed === [] ? 'nothing to change, as it was all so already.' : implode('. ', $changed).'.';

        if ($changed !== [] && $comment?->wasRecentlyCreated === false) {
            $summary .= " The same comment was already there, so it wasn't added again.";
        }

        return $this->reply(
            "{$updated->identifier()}: {$summary}",
            [...$this->shown($updated), 'changes' => $changed, 'comment_id' => $comment?->id],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function shown(Issue $issue): array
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
     * @return list<string>
     *
     * @throws ValidationException
     */
    private function fieldsToClear(Request $request): array
    {
        $given = $request->get('clear') ?? [];

        if (! is_array($given) || ! array_is_list($given)) {
            throw $this->refusal('clear is a list of what to empty: initiative, parent or both.');
        }

        return array_map(fn (mixed $field): string => in_array($field, self::CLEARABLE, true)
            ? $field
            : throw $this->refusal("\"{$this->repeated($field)}\" can't be cleared. clear takes initiative and parent."), $given);
    }
}
