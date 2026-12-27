<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueLink;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Links two issues, in any projects and statuses, keeping the link with whoever added it (a person or a program). The
 * type is named from the first issue's end. Both issues are touched, because the link shows on both.
 *
 * Adding a link that's already there changes nothing. An issue can't be linked to itself, and blocks and duplicate
 * links can't go round in a loop, at any length.
 *
 * An issue is in Duplicate exactly when it has a "duplicate of" link, so this is the way into that status: linking
 * moves the duplicate there. An issue has one original, so linking it to another replaces the first.
 */
class LinkIssues
{
    /**
     * The link, whose `wasRecentlyCreated` says whether it's new.
     *
     * @throws ValidationException
     */
    public function handle(Actor $actor, Issue $issue, IssueLinkType $type, Issue $other): IssueLink
    {
        if ($issue->is($other)) {
            throw ValidationException::withMessages(['link' => "An issue can't be linked to itself."]);
        }

        [$fromId, $toId] = [$issue->id, $other->id];

        if (! $type->isStored() || ($type === IssueLinkType::Related && $fromId > $toId)) {
            [$fromId, $toId, $type] = [$toId, $fromId, $type->inverse()];
        }

        $link = DB::transaction(function () use ($actor, $type, $fromId, $toId): IssueLink {
            $locked = Issue::query()->whereKey([$fromId, $toId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $locked->get($fromId) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$fromId]);
            $to = $locked->get($toId) ?? throw (new ModelNotFoundException)->setModel(Issue::class, [$toId]);

            $existing = IssueLink::query()
                ->where(['issue_id' => $from->id, 'related_issue_id' => $to->id, 'type' => $type])
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            if ($type !== IssueLinkType::Related) {
                $this->ensureNoLoop($type, $from, $to);
            }

            if ($type === IssueLinkType::DuplicateOf) {
                $this->removeOriginal($from);
            }

            $link = new IssueLink(['issue_id' => $from->id, 'related_issue_id' => $to->id, 'type' => $type]);
            $link->setActor($actor);
            $link->save();

            if ($type === IssueLinkType::DuplicateOf && $from->status !== IssueStatus::Duplicate) {
                $from->recordStatus(IssueStatus::Duplicate, $actor);
            }

            $from->touch();
            $to->touch();

            return $link;
        }, attempts: 3);

        $issue->refresh();
        $other->refresh();

        return $link;
    }

    /**
     * Refuse a link whose target already leads back to its source through links of the same type. Issues already
     * visited aren't followed again, so bad data can't loop forever.
     *
     * @throws ValidationException
     */
    private function ensureNoLoop(IssueLinkType $type, Issue $from, Issue $to): void
    {
        $visited = [];
        $next = [$to->id];

        while ($next !== []) {
            if (in_array($from->id, $next, true)) {
                [$source, $target] = [$from->identifier(), $to->identifier()];

                throw ValidationException::withMessages(['link' => $type === IssueLinkType::Blocks
                    ? "{$target} already blocks {$source}, directly or through other issues, so {$source} can't block it."
                    : "{$target} is already a duplicate of {$source}, directly or through other issues, so {$source} can't be a duplicate of it.",
                ]);
            }

            $visited = [...$visited, ...$next];

            $next = IssueLink::query()
                ->where('type', $type)
                ->whereIn('issue_id', $next)
                ->whereNotIn('related_issue_id', $visited)
                ->pluck('related_issue_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }
    }

    /**
     * Remove the original an issue is a duplicate of, if it has one, touching that issue.
     */
    private function removeOriginal(Issue $duplicate): void
    {
        $link = $duplicate->outgoingLinks()->where('type', IssueLinkType::DuplicateOf)->first();

        if ($link === null) {
            return;
        }

        $link->delete();
        $link->relatedIssue->touch();
    }
}
