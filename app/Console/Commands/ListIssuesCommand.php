<?php

namespace App\Console\Commands;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Lists a project's issues in number order, and says how many there are and what the project's last issue number is,
 * so it's plain whether every number was given out once.
 */
#[Signature('issue:list {project : The project\'s key, such as HUB}')]
#[Description("List a project's issues")]
class ListIssuesCommand extends Command
{
    public function handle(): int
    {
        $key = Project::normaliseKey((string) $this->argument('project'));
        $project = Project::query()->where('key', $key)->first();

        if ($project === null) {
            $this->components->error("There's no project with the key {$key}.");

            return self::FAILURE;
        }

        $issues = $project->issues()->with('reporter')->orderBy('number')->get();

        if ($issues->isEmpty()) {
            $this->line("{$project->key} has no issues yet.");

            return self::SUCCESS;
        }

        $this->table(
            ['Issue', 'Status', 'Priority', 'Reporter', 'Title'],
            $issues->map(fn (Issue $issue): array => [
                "{$project->key}-{$issue->number}",
                $issue->status->label(),
                $issue->priority->label(),
                $issue->reporter->name,
                $issue->title,
            ])->all(),
        );

        $issueCount = $issues->count().' '.Str::plural('issue', $issues->count());

        $this->line("{$project->key} has {$issueCount}, and its last issue number is {$project->last_issue_number}.");

        return self::SUCCESS;
    }
}
