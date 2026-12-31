<?php

namespace App\Actions\GitHub;

use App\Jobs\HandlePullRequestDelivery;
use App\Models\GitHubDelivery;
use Carbon\CarbonImmutable;

/**
 * Records a delivery from GitHub and queues the job that handles it. The same delivery sent again adds no record: it does
 * nothing once handled, and until then it queues another job, which is how one that failed is run again. Two jobs for one
 * delivery are harmless, as the job sees to it that only one does the work.
 *
 * The record and the job are saved together or not at all. That depends on the queue being in Hub's own database:
 * QUEUE_CONNECTION=database, and DB_QUEUE_CONNECTION empty.
 */
class AcceptDelivery
{
    /**
     * @param  array{action: string, repository_id: int, repository_name: string, number: int, title: string, body: string|null, url: string, head_branch: string, state: string, draft: bool, merged: bool, pull_request_updated_at: CarbonImmutable}  $pullRequest
     * @return bool whether it was queued, rather than handled already
     */
    public function handle(string $deliveryId, array $pullRequest): bool
    {
        // Postgres can't store a NUL.
        $values = array_map(
            fn (mixed $value): mixed => is_string($value) ? str_replace("\0", '', $value) : $value,
            $pullRequest,
        );

        return (new GitHubDelivery)->getConnection()->transaction(function () use ($deliveryId, $values): bool {
            $delivery = GitHubDelivery::query()->firstOrCreate(['delivery_id' => $deliveryId], $values);

            if ($delivery->handled_at !== null) {
                return false;
            }

            // Queued inside the transaction, whatever `after_commit` is set to. As a statement of its own, since the job
            // is only sent when what dispatch() gives back is let go.
            HandlePullRequestDelivery::dispatch($delivery->id)->beforeCommit();

            return true;
        });
    }
}
