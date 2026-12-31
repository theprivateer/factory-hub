<?php

namespace App\Jobs;

use App\Models\GitHubDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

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

    public function handle(): void
    {
        (new GitHubDelivery)->getConnection()->transaction(function (): void {
            // Locked, so that another job for the same delivery waits, then finds it handled.
            $delivery = GitHubDelivery::query()->lockForUpdate()->find($this->deliveryId);

            if ($delivery === null || $delivery->handled_at !== null) {
                return;
            }

            // What a delivery changes in Hub goes here, in this transaction, so that it happens once or not at all.
            // Nothing yet: linking pull requests to issues is HUB-29.

            $delivery->forceFill(['handled_at' => now()])->save();
        });
    }
}
