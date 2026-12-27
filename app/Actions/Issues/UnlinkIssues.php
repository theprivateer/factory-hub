<?php

namespace App\Actions\Issues;

use App\Contracts\Actor;
use App\Enums\IssueLinkType;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\IssueLink;
use Illuminate\Support\Facades\DB;

/**
 * Removes a link between two issues, naming it from either end as LinkIssues does, and touches both. Removing a link
 * that isn't there changes nothing.
 *
 * Removing a "duplicate of" link also takes the duplicate out of Duplicate, back to the status it had before, or to
 * Triage if there's no record of one. The move is kept with the actor, like any other.
 */
class UnlinkIssues
{
    /**
     * Whether there was a link to remove.
     */
    public function handle(Actor $actor, Issue $issue, IssueLinkType $type, Issue $other): bool
    {
        [$fromId, $toId] = [$issue->id, $other->id];

        if (! $type->isStored() || ($type === IssueLinkType::Related && $fromId > $toId)) {
            [$fromId, $toId, $type] = [$toId, $fromId, $type->inverse()];
        }

        $removed = DB::transaction(function () use ($actor, $type, $fromId, $toId): bool {
            $locked = Issue::query()->whereKey([$fromId, $toId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');

            $link = IssueLink::query()
                ->where(['issue_id' => $fromId, 'related_issue_id' => $toId, 'type' => $type])
                ->first();

            if ($link === null) {
                return false;
            }

            $link->delete();

            $from = $link->issue()->firstOrFail();

            if ($type === IssueLinkType::DuplicateOf && $from->status === IssueStatus::Duplicate) {
                $from->recordStatus($this->statusBeforeDuplicate($from), $actor);
            }

            $locked->each->touch();

            return true;
        }, attempts: 3);

        $issue->refresh();
        $other->refresh();

        return $removed;
    }

    private function statusBeforeDuplicate(Issue $issue): IssueStatus
    {
        return $issue->statusChanges()
            ->where('to_status', IssueStatus::Duplicate)
            ->reorder('id', 'desc')
            ->first()
            ->from_status ?? IssueStatus::Triage;
    }
}
