<?php

namespace App\Models;

use App\Contracts\Actor;
use App\Enums\InitiativeField;
use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
use App\Models\Concerns\HasActor;
use App\Models\Concerns\KeepsDescriptionVersions;
use Closure;
use Database\Factories\InitiativeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An initiative (what Linear calls a project): a body of work in one project, with a name that's unique in it, a
 * one-line summary, a status and a Markdown description. Issues in the same project can belong to it. Its actor is whoever
 * made it, a person or a program, or null when it's from before Hub kept that.
 *
 * The name, summary and description are saved only by UpdateInitiative, which refuses an out-of-date edit, and the
 * status only by ChangeInitiativeStatus. The status is set by hand, never worked out from the issues. A caller that sends
 * only what changes uses ChangeInitiative or EditInitiativeDescription, which read the rest with the row locked and save
 * through those two.
 *
 * Both keep each change with its actor: the name, summary and status through recordChange(), and every version of the
 * description through recordDescription(). The description isn't fillable, and setting it and saving would skip the
 * history, so don't.
 *
 * Lock only the initiative's own row to change it, never an issue: saving an issue locks its initiative's row after its
 * own, so the other way round could deadlock.
 *
 * @property int $id
 * @property int $project_id
 * @property string $name
 * @property string|null $summary
 * @property InitiativeStatus $status
 * @property string|null $description
 * @property string|null $actor_type
 * @property int|null $actor_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Collection<int, Issue> $issues
 * @property-read Collection<int, InitiativeChange> $fieldChanges
 * @property-read Collection<int, DescriptionVersion> $descriptionVersions
 * @property-read DescriptionVersion|null $latestDescriptionVersion
 * @property-read int|null $counted_issues_count How many issues count towards the progress, once progressCounts() is loaded
 * @property-read int|null $done_issues_count How many of those are Done, once progressCounts() is loaded
 */
#[Fillable(['name', 'summary', 'status'])]
class Initiative extends Model
{
    /** @use HasFactory<InitiativeFactory> */
    use HasActor, HasFactory, KeepsDescriptionVersions;

    /**
     * A new initiative starts in the backlog.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'backlog',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => InitiativeStatus::class,
        ];
    }

    /**
     * Whether the project already has an initiative with this name, ignoring case.
     */
    public static function nameIsTaken(Project $project, string $name, ?self $ignoring = null): bool
    {
        return self::named($project, $name)
            ->when($ignoring !== null, fn ($query) => $query->whereKeyNot($ignoring?->getKey()))
            ->exists();
    }

    /**
     * The project's initiative with this name, ignoring case, or null. It has only its id and name.
     */
    public static function findByName(Project $project, string $name): ?self
    {
        return self::named($project, $name)->first(['id', 'name']);
    }

    /**
     * @return Builder<self>
     */
    private static function named(Project $project, string $name): Builder
    {
        return self::query()
            ->where('project_id', $project->id)
            // Postgres folds both sides, as the unique index does: PHP folds some letters another way.
            ->whereRaw('lower(name) = lower(cast(? as text))', [$name]);
    }

    /**
     * What to say when nameIsTaken(), or when the database refuses the name because it was taken a moment ago.
     */
    public static function nameTakenMessage(Project $project, string $name): string
    {
        return "{$project->key} already has an initiative called {$name}.";
    }

    /**
     * The three texts as they're stored and compared, cleaned as an issue's title and description are. A blank summary or
     * description is null.
     *
     * @return array{name: string, summary: string|null, description: string|null}
     */
    public static function normaliseTexts(string $name, #[\SensitiveParameter] ?string $summary, #[\SensitiveParameter] ?string $description): array
    {
        $summary = Issue::normaliseTitle($summary ?? '');

        return [
            'name' => Issue::normaliseTitle($name),
            'summary' => $summary === '' ? null : $summary,
            'description' => Issue::normaliseDescription($description),
        ];
    }

    /**
     * A hash of the three texts, the same for texts that would be saved as the same.
     */
    public static function fingerprintOf(string $name, #[\SensitiveParameter] ?string $summary, #[\SensitiveParameter] ?string $description): string
    {
        return hash('sha256', serialize(self::normaliseTexts($name, $summary, $description)));
    }

    /**
     * What stands for the name, summary and description as they are in this model. Take it when they're read, and give it
     * to UpdateInitiative with the edit, which is refused if they've changed since. The status isn't part of it.
     */
    public function textFingerprint(): string
    {
        return self::fingerprintOf($this->name, $this->summary, $this->description);
    }

    /**
     * Keep a change to a field with its actor, and the initiative's `updated_at` as its time. The values are as people
     * read them. The caller saves the change itself first, and leaves out one that changes nothing.
     *
     * Call it inside a transaction, with the initiative row locked. The values are marked sensitive to keep a summary out
     * of a logged error's trace.
     */
    public function recordChange(InitiativeField $field, #[\SensitiveParameter] ?string $old, #[\SensitiveParameter] ?string $new, Actor $actor): void
    {
        $change = new InitiativeChange([
            'field' => $field,
            'old_value' => $old,
            'new_value' => $new,
        ]);
        $change->setActor($actor);
        $change->setAttribute('created_at', $this->updated_at);

        $this->fieldChanges()->save($change);
    }

    /**
     * The counts progress() needs, for withCount() or loadCount().
     *
     * @return array<string, Closure(Builder<Issue>): mixed>
     */
    public static function progressCounts(): array
    {
        $counted = array_values(array_filter(IssueStatus::cases(), fn (IssueStatus $status): bool => $status->countsTowardsProgress()));

        return [
            'issues as counted_issues_count' => fn (Builder $query) => $query->whereIn('status', $counted),
            'issues as done_issues_count' => fn (Builder $query) => $query->where('status', IssueStatus::Done),
        ];
    }

    /**
     * The percentage of the issues that are Done, leaving out Canceled and Duplicate, or null with none to count. It's
     * rounded down, so only all of them done is 100, but it's at least 1 once any is.
     *
     * Load progressCounts() first for a list, or each initiative counts its own.
     */
    public function progress(): ?int
    {
        if ($this->counted_issues_count === null || $this->done_issues_count === null) {
            $this->loadCount(self::progressCounts());
        }

        $counted = (int) $this->counted_issues_count;
        $done = (int) $this->done_issues_count;

        return match (true) {
            $counted === 0 => null,
            $done === 0 => 0,
            default => max(1, intdiv($done * 100, $counted)),
        };
    }

    /**
     * The project the initiative belongs to.
     *
     * @return BelongsTo<Project, $this>
     */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * The issues in the initiative.
     *
     * @return HasMany<Issue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * The changes to the initiative's name, summary and status, oldest first. It isn't called `changes`, which Eloquent
     * already uses.
     *
     * @return HasMany<InitiativeChange, $this>
     */
    public function fieldChanges(): HasMany
    {
        return $this->hasMany(InitiativeChange::class)->orderBy('id');
    }
}
