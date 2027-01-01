<?php

namespace App\Jobs;

use App\Actions\GitHub\LinkPullRequest;
use App\Models\GitHubDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Handles a delivery that AcceptDelivery recorded, once, however many jobs it has. It carries only the record's id, so
 * that no pull request's text is left in `jobs` or `failed_jobs`.
 */
class HandlePullRequestDelivery implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /**
     * How long to wait before each try after the first, in seconds.
     *
     * @var list<int>
     */
    public array $backoff = [10, 60, 300, 900];

    /** In seconds. Less than the queue's `retry_after`, or a second worker could start a job that's still running. */
    public int $timeout = 60;

    public function __construct(public int $deliveryId) {}

    public function handle(LinkPullRequest $linkPullRequest): void
    {
        DB::transaction(function () use ($linkPullRequest): void {
            $delivery = GitHubDelivery::query()->find($this->deliveryId);

            if ($delivery === null) {
                return;
            }

            // Every delivery of the pull request, so that its jobs take turns, even before it has a row of its own. Never
            // lock this one alone first: two jobs could then deadlock.
            $deliveries = GitHubDelivery::query()
                ->where('repository_id', $delivery->repository_id)
                ->where('number', $delivery->number)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            // Read again, as another job may have handled it, or it may have been cleared, while this one waited.
            $delivery = $deliveries->find($this->deliveryId);

            if ($delivery === null || $delivery->handled_at !== null) {
                return;
            }

            // What a delivery changes in Hub goes here, in this transaction, so that it happens once or not at all.
            $linkPullRequest->handle($delivery, $deliveries);

            $delivery->forceFill(['handled_at' => now()])->save();
        });
    }
}
