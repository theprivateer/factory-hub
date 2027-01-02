<?php

namespace App\Models;

use App\Enums\IssueLinkType;
use App\Models\Concerns\HasActor;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A link from one issue to another, with whoever added it (a person or a program). One row shows on both issues:
 * `issue_id` blocks, or is a duplicate of, `related_issue_id`. A related link has no direction, so it's kept with the
 * lower issue id first. Written by LinkIssues, UnlinkIssues, ChangeIssueStatus and, for the import from Linear,
 * ImportIssueLinks only, which hold the rules and keep each link added or removed as a change on both issues. An issue
 * that's new in the import keeps none for the links it came with.
 *
 * @property int $id
 * @property int $issue_id
 * @property int $related_issue_id
 * @property IssueLinkType $type
 * @property string $actor_type
 * @property int $actor_id
 * @property CarbonImmutable|null $created_at
 * @property-read Issue $issue
 * @property-read Issue $relatedIssue
 */
#[Fillable(['issue_id', 'related_issue_id', 'type'])]
class IssueLink extends Model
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
            'issue_id' => 'integer',
            'related_issue_id' => 'integer',
            'type' => IssueLinkType::class,
        ];
    }

    /**
     * The issue the link goes from.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }

    /**
     * The issue the link goes to.
     *
     * @return BelongsTo<Issue, $this>
     */
    public function relatedIssue(): BelongsTo
    {
        return $this->belongsTo(Issue::class, 'related_issue_id');
    }
}
