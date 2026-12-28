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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

/**
 * Makes an issue with the project's next number. The actor is whoever makes it, a person or a program; the reporter
 * is always a person, the one it came from.
 *
 * It checks everything first, then numbers, saves and labels the issue in one transaction, holding the project row's
 * lock until the issue is saved, so two issues made at the same moment never share a number and a refused issue
 * takes none. The reporter is locked too, so they can't be removed meanwhile, and one who has been is refused.
 *
 * A new issue can't start in Duplicate, since it has no original yet: make it, then link it with LinkIssues.
 *
 * A caller that might ask twice, such as after an answer was lost, gives the same `$creationKey` (a UUID) each time. If
 * an issue was made with it already, that one is returned as it is, whatever else is given, and its `wasRecentlyCreated`
 * is false.
 */
class CreateIssue
{
    public function __construct(private EnsureLabelsCanBeAdded $ensureLabelsCanBeAdded) {}

    /**
     * @param  Collection<int, Label>|null  $labels
     *
     * @throws ValidationException
     * @throws LogicException when the creation key isn't a UUID, which is the caller's mistake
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
        ?string $creationKey = null,
    ): Issue {
        // Postgres fails on one that isn't, and that would end a transaction the caller has open.
        if ($creationKey !== null && ! Str::isUuid($creationKey)) {
            throw new LogicException("An issue's creation key has to be a UUID.");
        }

        $made = $this->madeWith($creationKey);

        if ($made !== null) {
            return $made;
        }

        $title = Issue::normaliseTitle($title);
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

        try {
            return DB::transaction(function () use ($actor, $project, $reporter, $title, $description, $status, $priority, $initiative, $parent, $labels, $creationKey): Issue {
                if ($creationKey !== null) {
                    // An earlier try still running holds this lock until its issue is saved, so look again once it's free.
                    Project::query()->whereKey($project->getKey())->lockForUpdate()->firstOrFail();
                    $made = $this->madeWith($creationKey);

                    if ($made !== null) {
                        return $made;
                    }
                }

                // Every try locks the project, then the parent, then the reporter. Someone changing the parent's reporter
                // also locks the issue before the person, so none of them can each hold what another waits for.
                $number = $project->allocateIssueNumber();

                if ($parent !== null) {
                    Issue::lockTogether([$parent->id]);
                }

                User::lockReporter($reporter);

                $issue = new Issue([
                    'title' => $title,
                    'priority' => $priority,
                    'reporter_id' => $reporter->id,
                    'initiative_id' => $initiative?->id,
                    'parent_id' => $parent?->id,
                ]);

                $issue->project()->associate($project);
                $issue->number = $number;
                $issue->creation_key = $creationKey;
                $issue->setActor($actor);
                $issue->description = $description;
                $issue->recordStatus($status, $actor);
                $issue->recordDescription($description, $actor);

                if ($labels->isNotEmpty()) {
                    $issue->labels()->attach(array_values(array_unique($labels->modelKeys())));
                }

                return $issue;
            });
        } catch (UniqueConstraintViolationException $e) {
            // The other try was in another project, so the lock didn't hold this one back. Its number has been given back
            // by now. Postgres answers nothing more in a transaction that failed, so this has to be outside it.
            return $this->madeWith($creationKey) ?? throw $e;
        }
    }

    private function madeWith(?string $creationKey): ?Issue
    {
        return $creationKey === null ? null : Issue::query()->where('creation_key', $creationKey)->first();
    }
}
