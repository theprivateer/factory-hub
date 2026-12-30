<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Makes several changes to an issue at once, with whoever made them (a person or a program): all of them, or none when any
 * is refused. Each is made by its own action, which keeps it in the history. What's already so is left as it is, so the
 * same call again changes nothing.
 *
 * It's for callers that say what they want without naming what's there now. Screens use the actions that guard against an
 * out-of-date page, such as MoveIssue.
 */
class UpdateIssue
{
    public function __construct(
        private RemoveIssueLabels $removeIssueLabels,
        private AddIssueLabels $addIssueLabels,
        private ChangeIssueTitle $changeIssueTitle,
        private ChangeIssuePriority $changeIssuePriority,
        private ChangeIssueInitiative $changeIssueInitiative,
        private SetIssueParent $setIssueParent,
        private UnlinkIssues $unlinkIssues,
        private LinkIssues $linkIssues,
        private ChangeIssueStatus $changeIssueStatus,
        private AddComment $addComment,
    ) {}

    /**
     * Null and empty lists change nothing.
     *
     * @param  Issue|null  $duplicateOf  the original, which moves the issue to Duplicate. Another status moves it out
     * @param  list<Label>  $addLabels
     * @param  list<Label>  $removeLabels
     * @param  list<array{type: IssueLinkType, issue: Issue}>  $addLinks  each named from this issue's end
     * @param  list<array{type: IssueLinkType, issue: Issue}>  $removeLinks
     * @return array{issue: Issue, changes: list<string>, comment: Comment|null} the issue as it was left, with its
     *                                                                           project, labels.group, initiative and
     *                                                                           parent.project, what changed in words, and
     *                                                                           the comment, new or already there
     *
     * @throws ValidationException
     */
    public function handle(
        Actor $actor,
        Issue $issue,
        ?string $title = null,
        ?IssueStatus $status = null,
        ?Issue $duplicateOf = null,
        ?IssuePriority $priority = null,
        ?Initiative $initiative = null,
        bool $clearInitiative = false,
        ?Issue $parent = null,
        bool $clearParent = false,
        array $addLabels = [],
        array $removeLabels = [],
        array $addLinks = [],
        array $removeLinks = [],
        ?string $comment = null,
    ): array {
        $this->ensureNoContradiction($issue, $status, $duplicateOf, $initiative, $clearInitiative, $parent, $clearParent, $addLabels, $removeLabels, $addLinks, $removeLinks);

        // A deadlock inside one of the actions comes out to here and is tried again. By then what the first try read is out
        // of date, so everything is read again inside, and only ids are taken from what was given.
        $result = DB::transaction(function () use ($actor, $issue, $title, $status, $duplicateOf, $priority, $initiative, $clearInitiative, $parent, $clearParent, $addLabels, $removeLabels, $addLinks, $removeLinks, $comment): array {
            // Every issue the actions will lock, so two calls naming the same ones can't each hold what the other needs.
            $locked = Issue::lockTogether([
                $issue->id,
                $duplicateOf?->id,
                Issue::originalIdOf($issue->id),
                $parent?->id,
                ...array_map(fn (array $link): int => $link['issue']->id, [...$addLinks, ...$removeLinks]),
            ]);
            $lockedFor = fn (Issue $named): Issue => $locked->get($named->id)
                ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$named->id]);

            $current = $lockedFor($issue);
            $before = $this->read($issue->id);

            // Removed first, so a pick-one label can be swapped.
            if ($removeLabels !== []) {
                $this->removeIssueLabels->handle($actor, $current, $this->readLabels($removeLabels));
            }

            if ($addLabels !== []) {
                $adding = $this->readLabels($addLabels);
                $this->ensureSwapIsNamed($current, $adding);
                $this->addIssueLabels->handle($actor, $current, $adding);
            }

            if ($title !== null) {
                $this->changeIssueTitle->handle($actor, $current, $title);
            }

            if ($priority !== null) {
                $this->changeIssuePriority->handle($actor, $current, $priority);
            }

            if ($initiative !== null || $clearInitiative) {
                $this->changeIssueInitiative->handle($actor, $current, $initiative === null ? null : Initiative::query()->findOrFail($initiative->id));
            }

            if ($parent !== null || $clearParent) {
                $this->setIssueParent->handle($actor, $current, $parent === null ? null : $lockedFor($parent));
            }

            foreach ($removeLinks as $link) {
                $this->unlinkIssues->handle($actor, $current, $link['type'], $lockedFor($link['issue']));
            }

            foreach ($addLinks as $link) {
                $this->linkIssues->handle($actor, $current, $link['type'], $lockedFor($link['issue']));
            }

            if ($duplicateOf !== null) {
                $this->linkIssues->handle($actor, $current, IssueLinkType::DuplicateOf, $lockedFor($duplicateOf));
            } elseif ($status !== null) {
                if ($status === IssueStatus::Duplicate && $current->status !== $status) {
                    throw ValidationException::withMessages(['status' => "Give duplicate_of: the original's id."]);
                }

                $this->changeIssueStatus->handle($actor, $current, $status);
            }

            // Last, so it reads as the reason for what's above it.
            $comment = $comment === null ? null : $this->addComment->handle($actor, $current, $comment, once: true);
            $after = $this->read($issue->id);

            return [
                'issue' => $after,
                'changes' => [...$this->changes($before, $after), ...($comment?->wasRecentlyCreated === true ? ['Comment added'] : [])],
                'comment' => $comment,
            ];
        }, attempts: 3);

        $issue->refresh();

        return $result;
    }

    /**
     * Refuse a call that asks for two opposite things.
     *
     * @param  list<Label>  $addLabels
     * @param  list<Label>  $removeLabels
     * @param  list<array{type: IssueLinkType, issue: Issue}>  $addLinks
     * @param  list<array{type: IssueLinkType, issue: Issue}>  $removeLinks
     *
     * @throws ValidationException
     */
    private function ensureNoContradiction(
        Issue $issue,
        ?IssueStatus $status,
        ?Issue $duplicateOf,
        ?Initiative $initiative,
        bool $clearInitiative,
        ?Issue $parent,
        bool $clearParent,
        array $addLabels,
        array $removeLabels,
        array $addLinks,
        array $removeLinks,
    ): void {
        if ($duplicateOf !== null && $status !== null && $status !== IssueStatus::Duplicate) {
            throw ValidationException::withMessages(['status' => "duplicate_of moves the issue to Duplicate, so it can't go with the status {$status->label()}. Give one of them."]);
        }

        foreach (['initiative' => $initiative !== null && $clearInitiative, 'parent' => $parent !== null && $clearParent] as $field => $both) {
            if ($both) {
                throw ValidationException::withMessages([$field => "{$field} is both given and in clear. Give one of them."]);
            }
        }

        $removing = array_column($removeLabels, 'id');

        foreach ($addLabels as $label) {
            if (in_array($label->id, $removing, true)) {
                throw ValidationException::withMessages(['labels' => "{$label->name} is in both add_labels and remove_labels. Leave it out of one."]);
            }
        }

        // As they're stored, so a related link is the same from either end.
        $stored = fn (array $link): array => $link['type']->asStored($issue->id, $link['issue']->id);
        $unlinking = array_map($stored, $removeLinks);

        foreach ($addLinks as $link) {
            if (in_array($stored($link), $unlinking, true)) {
                throw ValidationException::withMessages(['link' => "{$link['type']->value} {$link['issue']->identifier()} is in both add_links and remove_links. Leave it out of one."]);
            }
        }
    }

    /**
     * Refuse a second label from a pick-one group unless the first is being removed. A screen swaps it, but there the
     * person can see what comes off.
     *
     * @param  Collection<int, Label>  $adding
     *
     * @throws ValidationException
     */
    private function ensureSwapIsNamed(Issue $issue, Collection $adding): void
    {
        $has = $issue->labels()->get();

        foreach ($adding->except($has->modelKeys()) as $label) {
            $other = $label->group?->isPickOne() === true ? $has->firstWhere('label_group_id', $label->label_group_id) : null;

            if ($other !== null) {
                throw ValidationException::withMessages([
                    'labels' => "{$issue->identifier()} already has {$other->name}, and can have only one {$label->group->name} label. To swap it for {$label->name}, put {$other->name} in remove_labels.",
                ]);
            }
        }
    }

    /**
     * @param  list<Label>  $labels
     * @return Collection<int, Label>
     */
    private function readLabels(array $labels): Collection
    {
        return Label::query()->with('group')->whereKey(array_column($labels, 'id'))->orderBy('name')->get();
    }

    /**
     * Everything a change can show in, in queries that don't grow with the issue's links or labels.
     */
    private function read(int $id): Issue
    {
        $summary = fn ($query) => $query->select(['id', 'project_id', 'number', 'title', 'status']);

        return Issue::query()
            ->select(['id', 'project_id', 'number', 'title', 'status', 'priority', 'initiative_id', 'parent_id'])
            ->with([
                'project',
                'initiative' => fn ($query) => $query->select(['id', 'name', 'status']),
                'parent' => $summary,
                'parent.project',
                'labels' => fn ($query) => $query->orderBy('name'),
                'labels.group',
                'outgoingLinks.relatedIssue' => $summary,
                'outgoingLinks.relatedIssue.project',
                'incomingLinks.issue' => $summary,
                'incomingLinks.issue.project',
            ])
            ->findOrFail($id);
    }

    /**
     * @return list<string>
     */
    private function changes(Issue $before, Issue $after): array
    {
        $changes = [];

        // Compared by what's stored, not by the words: an initiative can be called "none", or be renamed meanwhile.
        $fields = [
            'status' => ['Status', fn (Issue $issue): string => $issue->status->label()],
            'title' => ['Title', fn (Issue $issue): string => "\"{$issue->title}\""],
            'priority' => ['Priority', fn (Issue $issue): string => $issue->priority->label()],
            'initiative_id' => ['Initiative', fn (Issue $issue): string => $issue->initiative->name ?? 'none'],
            'parent_id' => ['Parent', fn (Issue $issue): string => $issue->parent?->identifier() ?? 'none'],
        ];

        foreach ($fields as $column => [$name, $shown]) {
            if ($before->getAttribute($column) !== $after->getAttribute($column)) {
                $changes[] = "{$name}: {$shown($before)} to {$shown($after)}";
            }
        }

        foreach ($before->labels->except($after->labels->modelKeys()) as $label) {
            $changes[] = "Removed label {$label->name}";
        }

        foreach ($after->labels->except($before->labels->modelKeys()) as $label) {
            $changes[] = "Added label {$label->name}";
        }

        [$linksBefore, $linksAfter] = [$this->linksInWords($before), $this->linksInWords($after)];

        return [
            ...$changes,
            ...array_map(fn (string $link): string => "No longer {$link}", array_values(array_diff($linksBefore, $linksAfter))),
            ...array_map(fn (string $link): string => "Now {$link}", array_values(array_diff($linksAfter, $linksBefore))),
        ];
    }

    /**
     * @return list<string>
     */
    private function linksInWords(Issue $issue): array
    {
        $links = [];

        foreach (IssueLinkType::cases() as $type) {
            $words = match ($type) {
                IssueLinkType::Related => 'related to',
                IssueLinkType::Blocks => 'blocks',
                IssueLinkType::BlockedBy => 'blocked by',
                IssueLinkType::DuplicateOf => 'a duplicate of',
                IssueLinkType::DuplicatedBy => 'duplicated by',
            };

            foreach ($issue->issuesLinkedAs($type) as $other) {
                $links[] = "{$words} {$other->identifier()}";
            }
        }

        return $links;
    }
}
