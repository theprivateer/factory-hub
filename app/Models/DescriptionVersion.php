<?php

namespace App\Models;

use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of an issue's description: the whole text (null when there was none), who wrote it (a person or a
 * program) and when. Version 1 is the description as the issue was created, and each edit adds the next, so the one
 * with the highest number is the current one. A row is never changed. Written by Issue::recordDescription() only.
 *
 * @property int $id
 * @property int $issue_id
 * @property int $version
 * @property string|null $body
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue $issue
 */
#[Fillable(['version', 'body'])]
class DescriptionVersion extends Model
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
            'version' => 'integer',
        ];
    }

    /**
     * The issue whose description this was.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
