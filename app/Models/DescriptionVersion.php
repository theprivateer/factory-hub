<?php

namespace App\Models;

use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One version of an issue's or an initiative's description: the whole text (null when there was none), who wrote it (a
 * person or a program) and when. Version 1 is the description as it was created with, and each edit adds the next, so the
 * one with the highest number is the current one. A row is never changed. Written by keepDescriptionVersion() only,
 * in KeepsDescriptionVersions.
 *
 * It's of an issue or an initiative, never both. An issue's always has its actor. Version 1 of an initiative from before
 * Hub kept versions has none, since who wrote it isn't known, and is dated when the initiative was last updated.
 *
 * @property int $id
 * @property int|null $issue_id
 * @property int|null $initiative_id
 * @property int $version
 * @property string|null $body
 * @property string|null $actor_type
 * @property int|null $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue|null $issue
 * @property-read Initiative|null $initiative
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
     * Leave the text out, for a list of versions: each can be long.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function withoutText(Builder $query): void
    {
        $query->select(['id', 'issue_id', 'initiative_id', 'version', 'actor_type', 'actor_id', 'created_at']);
    }

    /**
     * The issue whose description this was, or null when it was an initiative's.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    /**
     * The initiative whose description this was, or null when it was an issue's.
     *
     * @return BelongsTo<Initiative, $this>
     */
    public function initiative(): BelongsTo
    {
        return $this->belongsTo(Initiative::class);
    }
}
