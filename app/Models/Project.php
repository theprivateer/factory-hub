<?php

namespace App\Models;

use App\Enums\IssueStatus;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * A project: a name and a key, which prefixes every issue number in it. Every project uses the same statuses.
 *
 * `last_issue_number` is the last number given out in the project. It's only ever moved through
 * allocateIssueNumber() and, for an import, raiseLastIssueNumber(), which both lock the row.
 *
 * @property int $id
 * @property string $name
 * @property string $key
 * @property int $last_issue_number
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, Issue> $issues
 * @property-read Collection<int, Initiative> $initiatives
 * @property-read int|null $triage_count How many issues are in Triage, only on a project from ListProjectsWithTriageCounts
 */
#[Fillable(['name', 'key'])]
class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasFactory;

    /**
     * A key is 2 to 5 capital letters or digits, starting with a letter.
     */
    public const string KEY_PATTERN = '/^[A-Z][A-Z0-9]{1,4}$/';

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'last_issue_number' => 0,
    ];

    protected static function booted(): void
    {
        static::updating(function (Project $project): void {
            if ($project->isDirty('key') && $project->getOriginal('last_issue_number') > 0) {
                throw new LogicException("A project's key can't change once it has issues.");
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_issue_number' => 'integer',
        ];
    }

    /**
     * Normalise a key the way it's stored: trimmed and upper-case.
     */
    public static function normaliseKey(string $key): string
    {
        return Str::upper(trim($key));
    }

    /**
     * Find a project by its key, in any case and with any spaces around it. Null when there's none, without asking the
     * database about text that can't be a key.
     */
    public static function findByKey(string $key): ?self
    {
        $key = self::normaliseKey($key);

        return preg_match(self::KEY_PATTERN, $key) === 1 ? static::query()->where('key', $key)->first() : null;
    }

    /**
     * Keep keys trimmed and upper-case, because Postgres compares case-sensitively.
     *
     * @return Attribute<string, string>
     */
    protected function key(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => self::normaliseKey($value),
        );
    }

    /**
     * Whether an issue number has been given out in this project, which locks its key.
     */
    public function hasIssues(): bool
    {
        return $this->last_issue_number > 0;
    }

    /**
     * Give out the project's next issue number. It locks the project row and counts on from what's in the database,
     * never from this model, so two requests holding the same stale project still get different numbers. Call it
     * inside the transaction that saves the issue, so the lock is held until the issue is saved and a failed save
     * gives the number back.
     */
    public function allocateIssueNumber(): int
    {
        return DB::transaction(function (): int {
            $locked = static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            $number = $locked->last_issue_number + 1;

            static::query()->whereKey($locked->getKey())->update(['last_issue_number' => $number]);

            $this->last_issue_number = $number;
            $this->syncOriginalAttribute('last_issue_number');

            return $number;
        });
    }

    /**
     * Have the next number given out be higher than this one, for issues that bring their numbers with them. The counter
     * never goes down. It locks the project row, and writes only when the counter goes up.
     *
     * @return bool whether it went up
     */
    public function raiseLastIssueNumber(int $atLeast): bool
    {
        return DB::transaction(function () use ($atLeast): bool {
            $locked = static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();
            $isRaised = $atLeast > $locked->last_issue_number;

            if ($isRaised) {
                static::query()->whereKey($locked->getKey())->update(['last_issue_number' => $atLeast]);
            }

            $this->last_issue_number = max($atLeast, $locked->last_issue_number);
            $this->syncOriginalAttribute('last_issue_number');

            return $isRaised;
        });
    }

    /**
     * The project's issues.
     *
     * @return HasMany<Issue, $this>
     */
    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    /**
     * The project's initiatives.
     *
     * @return HasMany<Initiative, $this>
     */
    public function initiatives(): HasMany
    {
        return $this->hasMany(Initiative::class);
    }

    /**
     * The statuses every project uses, in the order they're shown.
     *
     * @return list<IssueStatus>
     */
    public function statuses(): array
    {
        return IssueStatus::cases();
    }
}
