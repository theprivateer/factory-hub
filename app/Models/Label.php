<?php

namespace App\Models;

use Database\Factories\LabelFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A label, defined once for every project. It can sit in a group or outside any. A retired label stays on old issues
 * but can't be added to new ones.
 *
 * @property int $id
 * @property int|null $label_group_id
 * @property string $name
 * @property string $colour
 * @property string|null $description
 * @property Carbon|null $retired_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read LabelGroup|null $group
 */
#[Fillable(['label_group_id', 'name', 'colour', 'description'])]
class Label extends Model
{
    /** @use HasFactory<LabelFactory> */
    use HasFactory;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'retired_at' => 'datetime',
        ];
    }

    /**
     * Normalise a colour the way it's stored: trimmed and upper-case.
     */
    public static function normaliseColour(string $colour): string
    {
        return LabelGroup::normaliseColour($colour);
    }

    /**
     * Keep colours upper-case.
     *
     * @return Attribute<string, string>
     */
    protected function colour(): Attribute
    {
        return Attribute::make(
            set: fn (string $value): string => self::normaliseColour($value),
        );
    }

    /**
     * Find a label by its name, ignoring case.
     */
    public static function findByName(string $name): ?self
    {
        // Postgres refuses a null byte, so no label has one.
        if (str_contains($name, "\0")) {
            return null;
        }

        return static::query()->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }

    /**
     * Whether any label or group already has this name, ignoring case, besides the one given.
     */
    public static function nameIsTaken(string $name, self|LabelGroup|null $except = null): bool
    {
        $lowered = mb_strtolower($name);
        $isTakenIn = fn (string $model): bool => $model::query()
            ->whereRaw('lower(name) = ?', [$lowered])
            ->when($except instanceof $model, fn (Builder $query) => $query->whereKeyNot($except?->getKey()))
            ->exists();

        return $isTakenIn(self::class) || $isTakenIn(LabelGroup::class);
    }

    /**
     * The group this label sits in, if any.
     *
     * @return BelongsTo<LabelGroup, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(LabelGroup::class, 'label_group_id');
    }

    /**
     * Whether this label has been retired.
     */
    public function isRetired(): bool
    {
        return $this->retired_at !== null;
    }

    /**
     * Labels that can still be added to issues.
     *
     * @param  Builder<Label>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('retired_at');
    }
}
