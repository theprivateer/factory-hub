<?php

namespace App\Models;

use App\Enums\IssueStatus;
use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One move of an issue from a status to another, with whoever moved it (a person or a program). A new issue's first
 * status is a change from nothing. Written by Issue::keepStatusChange() only.
 *
 * @property int $id
 * @property int $issue_id
 * @property IssueStatus|null $from_status
 * @property IssueStatus $to_status
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue $issue
 */
#[Fillable(['from_status', 'to_status'])]
class IssueStatusChange extends Model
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
            'from_status' => IssueStatus::class,
            'to_status' => IssueStatus::class,
        ];
    }

    /**
     * The issue that moved.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
