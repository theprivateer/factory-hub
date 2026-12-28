<?php

namespace App\Models;

use App\Enums\InitiativeStatus;
use App\Enums\IssueStatus;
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
 * one-line summary, a status and a Markdown description. Issues in the same project can belong to it.
 *
 * The name, summary and description are changed only by UpdateInitiative, which refuses an out-of-date edit, and the
 * status only by ChangeInitiativeStatus. The status is set by hand, never worked out from the issues.
 *
 * @property int $id
 * @property int $project_id
 * @property string $name
 * @property string|null $summary
 * @property InitiativeStatus $status
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Project $project
 * @property-read Collection<int, Issue> $issues
 * @property-read int|null $counted_issues_count How many issues count towards the progress, once progressCounts() is loaded
 * @property-read int|null $done_issues_count How many of those are Done, once progressCounts() is loaded
 */
#[Fillable(['name', 'summary', 'status', 'description'])]
class Initiative extends Model
{
    /** @use HasFactory<InitiativeFactory> */
    use HasFactory;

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
        return static::query()
            ->where('project_id', $project->id)
            ->whereRaw('lower(name) = ?', [mb_strtolower($name)])
            ->when($ignoring !== null, fn ($query) => $query->whereKeyNot($ignoring?->getKey()))
            ->exists();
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
    public static function normaliseTexts(string $name, ?string $summary, ?string $description): array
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
    public static function fingerprintOf(string $name, ?string $summary, ?string $description): string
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
}
