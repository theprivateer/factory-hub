<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\GitHubDeliveryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * A `pull_request` delivery from GitHub: the pull request as it was when GitHub sent it. Written by AcceptDelivery,
 * marked handled by HandlePullRequestDelivery and deleted by ClearOldDeliveries.
 *
 * Deliveries can come out of order. `pull_request_updated_at` says which is newer, to the second, and `id` is the order
 * they came in.
 *
 * CatchUpPullRequests also makes one of what it reads from GitHub's API, a reading, so that the same rules decide. That's
 * never saved, so it has no `id` or `delivery_id`, and counts as the last to come.
 *
 * @property int $id
 * @property string $delivery_id GitHub's own id for it, the same each time it's sent
 * @property string $action
 * @property int $repository_id
 * @property string $repository_name With its owner, such as `example/demo`
 * @property int $number
 * @property string $title
 * @property string|null $body
 * @property string $url
 * @property string $head_branch
 * @property string $state `open` or `closed`
 * @property bool $draft
 * @property bool $merged
 * @property CarbonImmutable $pull_request_updated_at
 * @property CarbonImmutable|null $handled_at
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 */
#[Fillable(['delivery_id', 'action', 'repository_id', 'repository_name', 'number', 'title', 'body', 'url', 'head_branch', 'state', 'draft', 'merged', 'pull_request_updated_at'])]
class GitHubDelivery extends Model
{
    /** @use HasFactory<GitHubDeliveryFactory> */
    use HasFactory;

    /**
     * The `pull_request` actions Hub uses. Any other is ignored.
     *
     * @var list<string>
     */
    public const array ACTIONS = ['opened', 'edited', 'closed', 'reopened', 'ready_for_review', 'converted_to_draft'];

    /** The action of a reading, which GitHub never sends. */
    public const string READ = 'read';

    /** How long a delivery is kept, in days. GitHub can send one again for 3. */
    public const int KEPT_DAYS = 30;

    /** Laravel would make it `git_hub_deliveries`. */
    protected $table = 'github_deliveries';

    /**
     * Lock every stored delivery of a pull request, in id order, so that whatever handles them takes turns, even before
     * the pull request has a row of its own. Call it inside a transaction and before any other lock. Never lock one alone
     * first: two jobs could then deadlock.
     *
     * @return Collection<int, self>
     */
    public static function lockAllOf(int $repositoryId, int $number): Collection
    {
        return self::query()
            ->where('repository_id', $repositoryId)
            ->where('number', $number)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'repository_id' => 'integer',
            'number' => 'integer',
            'draft' => 'boolean',
            'merged' => 'boolean',
            'pull_request_updated_at' => 'datetime',
            'handled_at' => 'datetime',
        ];
    }
}
