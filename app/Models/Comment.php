<?php

namespace App\Models;

use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Database\Factories\CommentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on an issue: a Markdown body and whoever wrote it, a person or a program, whose name is
 * `$comment->actor->actorName()`. Written by AddComment only.
 *
 * `search` is a column Postgres generates from the body, for SearchIssues. It's never written or shown.
 *
 * @property int $id
 * @property int $issue_id
 * @property string $body
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue $issue
 */
#[Fillable(['body'])]
#[Hidden(['search'])]
class Comment extends Model
{
    /** @use HasFactory<CommentFactory> */
    use HasActor, HasFactory;

    public const UPDATED_AT = null;

    /**
     * The issue the comment is on.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
