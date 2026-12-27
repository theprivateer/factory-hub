<?php

namespace App\Models;

use App\Enums\InitiativeStatus;
use Database\Factories\InitiativeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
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
