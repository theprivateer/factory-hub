<?php

namespace App\Models;

use App\Enums\IssueField;
use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One change to a field of an issue, with whoever made it (a person or a program). The values are as people read them,
 * not ids, so they keep the names of the time. An initiative or a parent can be null on either side; a label or link added
 * has no old value, and one removed has no new value. A parent is an identifier (`HUB-5`), and a link its kind from this
 * issue's end and the other's identifier (`Blocks HUB-5`). Written by Issue::recordChange() only.
 *
 * @property int $id
 * @property int $issue_id
 * @property IssueField $field
 * @property string|null $old_value
 * @property string|null $new_value
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue $issue
 */
#[Fillable(['field', 'old_value', 'new_value'])]
class IssueChange extends Model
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
            'field' => IssueField::class,
        ];
    }

    /**
     * The issue that changed.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
