<?php

namespace App\Models;

use App\Enums\InitiativeField;
use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a field of an initiative, with whoever made it (a person or a program). The values are as people read
 * them, so a status is its label ("In Progress"). A summary can be null on either side. Written by
 * Initiative::recordChange() only.
 *
 * @property int $id
 * @property int $initiative_id
 * @property InitiativeField $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Initiative $initiative
 */
#[Fillable(['field', 'old_value', 'new_value'])]
class InitiativeChange extends Model
{
    use HasActor;

    public const UPDATED_AT = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'field' => InitiativeField::class,
        ];
    }

    /**
     * The initiative that changed.
     *
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }
}
