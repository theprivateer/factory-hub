<?php

namespace App\Actions\GitHub;

use App\Enums\PullRequestState;
use App\Models\GitHubDelivery;
use App\Models\Issue;
use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Links a pull request to the issues a delivery names, and keeps its details. Nothing is kept of one that has never named
 * an issue. No issue is changed.
 *
 * Call it inside a transaction with all the pull request's deliveries locked, which is what makes its jobs take turns.
 */
class LinkPullRequest
{
    public function __construct(private FindNamedIssues $findNamedIssues) {}

    /**
     * @param  Collection<int, GitHubDelivery>  $deliveries  every stored one of the pull request, including `$delivery`
     */
    public function handle(GitHubDelivery $delivery, Collection $deliveries): void
    {
        $issues = $this->findNamedIssues->handle($delivery->title, $delivery->body, $delivery->head_branch);
        $pullRequest = PullRequest::query()
            ->where('repository_id', $delivery->repository_id)
            ->where('number', $delivery->number)
            ->first();

        if ($pullRequest === null && $issues === []) {
            return;
        }

        $pullRequest ??= new PullRequest(['repository_id' => $delivery->repository_id, 'number' => $delivery->number]);
        $this->keep($pullRequest, $deliveries);
        $this->link($pullRequest, $issues);
    }

    /**
     * Take the details from the newest delivery, which needn't be the one being handled. Of two from the same second, the
     * last to arrive is the newer. A later time that's already kept stays, as its delivery may have been cleared.
     *
     * @param  Collection<int, GitHubDelivery>  $deliveries
     */
    private function keep(PullRequest $pullRequest, Collection $deliveries): void
    {
        /** @var GitHubDelivery $newest */
        $newest = $deliveries->sortBy([['pull_request_updated_at', 'desc'], ['id', 'desc']])->first();

        if ($pullRequest->exists && $newest->pull_request_updated_at->lt($pullRequest->pull_request_updated_at)) {
            return;
        }

        // A merged pull request can't be unmerged, but some later deliveries say null for `merged`, stored as false.
        $merged = ($pullRequest->exists && $pullRequest->state === PullRequestState::Merged)
            || $deliveries->contains('merged', true);

        $pullRequest->fill([
            'repository_name' => $newest->repository_name,
            'title' => $newest->title,
            'url' => $newest->url,
            'state' => $merged ? PullRequestState::Merged : PullRequestState::fromDelivery($newest),
            'pull_request_updated_at' => $newest->pull_request_updated_at,
        ])->save();
    }

    /**
     * Each new link locks its issue lightly, so they're added in id order, as Issue::lockTogether() locks.
     *
     * @param  array<string, Issue>  $issues
     */
    private function link(PullRequest $pullRequest, array $issues): void
    {
        $ids = array_map(fn (Issue $issue): int => $issue->id, array_values($issues));
        sort($ids);
        $now = now();

        DB::table('issue_pull_request')->insertOrIgnore(array_map(
            fn (int $id): array => ['issue_id' => $id, 'pull_request_id' => $pullRequest->id, 'created_at' => $now],
            $ids,
        ));
    }
}
