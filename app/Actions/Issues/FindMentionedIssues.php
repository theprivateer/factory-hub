<?php

namespace App\Actions\Issues;

use App\Models\Issue;
use App\Models\Project;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds the issues some texts could mention by identifier, such as `HUB-5`, in two queries at most however many there
 * are, and none when no text has anything that could be one. Which mentions become links is LinkIssueIdentifiers'
 * business, so this finds at least every issue it could link.
 */
class FindMentionedIssues
{
    /**
     * Looser than the pattern that links, because this reads the Markdown as written: `_HUB-1_` is `HUB-1` once parsed,
     * and so is `HUB\-1`.
     */
    private const string PATTERN = '/(?<![A-Za-z0-9])([A-Z][A-Z0-9]{1,4})\\\\?-([1-9][0-9]*+)/';

    /**
     * Only each issue's id, number, title, status and project (its id and key) are loaded.
     *
     * @param  iterable<string>  $texts
     * @return array<string, Issue> by identifier
     */
    public function handle(iterable $texts): array
    {
        $numbers = [];

        foreach ($texts as $text) {
            preg_match_all(self::PATTERN, $text, $matches);

            foreach ($matches[2] as $match => $digits) {
                // Digits past PHP's limit cast to PHP_INT_MAX, so they're left out here too.
                $number = (int) $digits;

                if ($number <= Issue::NUMBER_MAX) {
                    $numbers[$matches[1][$match]][$number] = $number;
                }
            }
        }

        if ($numbers === []) {
            return [];
        }

        // Every project, since a text can name more keys than a query can have bindings, and there are few projects.
        $projects = Project::query()->get(['id', 'key'])
            ->filter(fn (Project $project): bool => isset($numbers[$project->key]))
            ->keyBy(fn (Project $project): int => $project->id);

        if ($projects->isEmpty()) {
            return [];
        }

        $issues = Issue::query()
            ->select(['id', 'project_id', 'number', 'title', 'status'])
            ->where(function (Builder $query) use ($projects, $numbers): void {
                foreach ($projects as $project) {
                    // Raw integers, since there can be more numbers than Postgres allows bindings.
                    $query->orWhere(fn (Builder $query) => $query
                        ->where('project_id', $project->id)
                        ->whereIntegerInRaw('number', array_values($numbers[$project->key])));
                }
            })
            ->get();

        $found = [];

        foreach ($issues as $issue) {
            $issue->setRelation('project', $projects[$issue->project_id]);
            $found[$issue->identifier()] = $issue;
        }

        return $found;
    }
}
