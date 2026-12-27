<?php

namespace App\Actions\Issues;

use App\Actions\Labels\EnsureLabelsCanBeAdded;
use App\Contracts\Actor;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Makes an issue with the project's next number. The actor is whoever makes it, a person or a program; the reporter
 * is always a person, the one it came from.
 *
 * It checks everything first, then numbers, saves and labels the issue in one transaction, holding the project row's
 * lock until the issue is saved, so two issues made at the same moment never share a number and a refused issue
 * takes none.
 *
 * A new issue can't start in Duplicate, since it has no original yet: make it, then link it with LinkIssues.
 */
class CreateIssue
{
    public function __construct(private EnsureLabelsCanBeAdded $ensureLabelsCanBeAdded) {}

    /**
     * @param  Collection<int, Label>|null  $labels
     *
     * @throws ValidationException
     */
    public function handle(
        Actor $actor,
        Project $project,
        User $reporter,
        string $title,
        ?string $description = null,
        IssueStatus $status = IssueStatus::Triage,
        IssuePriority $priority = IssuePriority::None,
        ?Initiative $initiative = null,
        ?Issue $parent = null,
        ?Collection $labels = null,
    ): Issue {
        $title = trim($title);
        $description = Issue::normaliseDescription($description);
        $labels ??= new Collection;

        $validator = Validator::make(
            ['title' => $title, 'description' => $description],
            [
                'title' => ['required', 'string', 'max:255'],
                'description' => ['nullable', 'string'],
            ],
        );

        $validator->after(function ($validator) use ($project, $status, $initiative, $parent): void {
            if ($status === IssueStatus::Duplicate) {
                $validator->errors()->add('status', "Say which issue it's a duplicate of.");
            }

            if ($initiative !== null && $initiative->project_id !== $project->id) {
                $validator->errors()->add('initiative', "{$initiative->name} is in another project.");
            }

            if ($parent !== null && ! Issue::query()->whereKey($parent->getKey())->exists()) {
                $validator->errors()->add('parent', "The parent issue doesn't exist.");
            }
        });

        $validator->validate();

        $this->ensureLabelsCanBeAdded->handle(new Collection, $labels);

        return DB::transaction(function () use ($actor, $project, $reporter, $title, $description, $status, $priority, $initiative, $parent, $labels): Issue {
            $issue = new Issue([
                'title' => $title,
                'priority' => $priority,
                'reporter_id' => $reporter->id,
                'initiative_id' => $initiative?->id,
                'parent_id' => $parent?->id,
            ]);

            $issue->project()->associate($project);
            $issue->number = $project->allocateIssueNumber();
            $issue->setActor($actor);
            $issue->description = $description;
            $issue->recordStatus($status, $actor);
            $issue->recordDescription($description, $actor);

            if ($labels->isNotEmpty()) {
                $issue->labels()->attach(array_values(array_unique($labels->modelKeys())));
            }

            return $issue;
        });
    }
}
