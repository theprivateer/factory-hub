<?php

namespace App\Models;

use App\Enums\IssueStatus;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use LogicException;

/**
 * A project: a name and a key, which prefixes every issue number in it. Every project uses the same statuses.
 *
 * @property int $id
 * @property string $name
 * @property string $key
 * @property int $last_issue_number
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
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
     * The statuses every project uses, in the order they're shown.
     *
     * @return list<IssueStatus>
     */
    public function statuses(): array
    {
        return IssueStatus::cases();
    }
}
