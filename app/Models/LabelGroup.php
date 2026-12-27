<?php

namespace App\Models;

use App\Enums\LabelGroupType;
use Database\Factories\LabelGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A group of labels, either pick-one (an issue gets at most one of its labels) or pick-any.
 *
 * @property int $id
 * @property string $name
 * @property LabelGroupType $type
 * @property string $colour
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'type', 'colour', 'description'])]
class LabelGroup extends Model
{
    /** @use HasFactory<LabelGroupFactory> */
    use HasFactory;

    /**
     * A colour is # followed by six hex digits.
     */
    public const string COLOUR_PATTERN = '/^#[0-9A-Fa-f]{6}$/';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => LabelGroupType::class,
        ];
    }

    /**
     * Normalise a colour the way it's stored: trimmed and upper-case.
     */
    public static function normaliseColour(string $colour): string
    {
        return strtoupper(trim($colour));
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
     * The labels in this group.
     *
     * @return HasMany<Label, $this>
     */
    public function labels(): HasMany
    {
        return $this->hasMany(Label::class);
    }

    /**
     * Whether an issue can have at most one label from this group.
     */
    public function isPickOne(): bool
    {
        return $this->type === LabelGroupType::PickOne;
    }
}
