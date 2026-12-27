<?php

namespace App\Console\Commands;

use App\Enums\IssueLinkType;
use App\Models\Issue;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Says what status an issue is in and lists its links, each named from this issue's end.
 */
#[Signature('issue:links {issue : The issue\'s identifier, such as HUB-1}')]
#[Description("List an issue's links")]
class ListIssueLinksCommand extends Command
{
    public function handle(): int
    {
        $identifier = (string) $this->argument('issue');
        $issue = Issue::findByIdentifier($identifier);

        if ($issue === null) {
            $this->components->error("There's no issue {$identifier}.");

            return self::FAILURE;
        }

        $issue->load(['project', 'outgoingLinks.relatedIssue.project', 'incomingLinks.issue.project']);

        $this->line("{$issue->identifier()} is in {$issue->status->label()}.");

        $rows = collect(IssueLinkType::cases())->flatMap(
            fn (IssueLinkType $type) => $issue->issuesLinkedAs($type)->map(fn (Issue $linked): array => [
                $type->label(),
                $linked->identifier(),
                $linked->status->label(),
                $linked->title,
            ])->all(),
        );

        if ($rows->isEmpty()) {
            $this->line("{$issue->identifier()} has no links.");

            return self::SUCCESS;
        }

        $this->table(['Link', 'Issue', 'Status', 'Title'], $rows->all());

        return self::SUCCESS;
    }
}
