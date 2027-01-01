<?php

namespace App\Actions\GitHub;

use App\Enums\PullRequestState;
use App\Models\GitHubDelivery;
use App\Models\Issue;
use App\Models\PullRequest;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Links a pull request to the issues a delivery names, keeps its details and which of the issues it says it fixes, and
 * has CloseFixedIssues close those when it has just merged. Nothing is kept of one that has never named an issue.
 *
 * The delivery may be a reading of the pull request as GitHub has it now, which is never saved (CatchUpPullRequests). The
 * rules are the same for both.
 *
 * Call it inside a transaction with all the pull request's deliveries locked (GitHubDelivery::lockAllOf()), which makes
 * its jobs take turns. It then locks the pull request's own row, for a reading of one with no deliveries stored, and then
 * issues. Keep to that order, or two could deadlock.
 */
class LinkPullRequest
{
    public function __construct(private FindNamedIssues $findNamedIssues, private CloseFixedIssues $closeFixedIssues) {}

    /**
     * @param  Collection<int, GitHubDelivery>  $deliveries  every stored one of the pull request, and `$delivery`
     * @return bool whether Hub keeps the pull request, rather than it never having named an issue
     */
    public function handle(GitHubDelivery $delivery, Collection $deliveries): bool
    {
        // Locked before its state is read, or a merge saved in between would look new here and close an issue again.
        $pullRequest = PullRequest::query()
            ->where('repository_id', $delivery->repository_id)
            ->where('number', $delivery->number)
            ->lockForUpdate()
            ->first();
        $before = $pullRequest?->state;

        $deciding = $this->decidingFixes($pullRequest, $deliveries);
        $found = $this->find($delivery);
        $decided = $deciding === null || $deciding->is($delivery) ? $found : $this->find($deciding);

        // The deciding delivery may still be waiting, with its own issues not linked yet.
        $ids = $this->ids([...$found['named'], ...$decided['named']]);

        if ($pullRequest === null && $ids === []) {
            return false;
        }

        $pullRequest ??= new PullRequest(['repository_id' => $delivery->repository_id, 'number' => $delivery->number]);
        $this->keep($pullRequest, $deliveries);
        $hasJustMerged = $this->hasJustMerged($pullRequest, $before, $deliveries);

        if ($hasJustMerged) {
            // Before any link is added, as each new one locks its issue lightly. Two jobs that both had that light lock,
            // and then both wanted the full one to close the issue, would deadlock.
            Issue::lockTogether($ids);
        }

        $this->link($pullRequest, $ids);

        if ($deciding !== null) {
            $this->keepFixes($pullRequest, $this->ids($decided['fixed']));
        }

        if ($hasJustMerged) {
            $this->closeFixedIssues->handle($pullRequest);
        }

        return true;
    }

    /**
     * The delivery whose text says which issues are fixed: the newest until the pull request merges, and then the first
     * that says it has. Null when what's kept stands, as it was merged already or something newer has been kept.
     *
     * @param  Collection<int, GitHubDelivery>  $deliveries
     */
    private function decidingFixes(?PullRequest $pullRequest, Collection $deliveries): ?GitHubDelivery
    {
        $newest = $this->newest($deliveries);

        if ($pullRequest !== null && ($pullRequest->state === PullRequestState::Merged || $this->isOlder($newest, $pullRequest))) {
            return null;
        }

        return $deliveries->where('merged', true)->sortBy($this->age(...))->first() ?? $newest;
    }

    /**
     * Whether this is when Hub learns of the merge, which is the only time it closes issues: one reopened after that stays
     * open, whatever else comes for the same pull request.
     *
     * With no row before, it may be an old merge that Hub had no use for until an edit named an issue, or that a reading
     * has only now brought in. Only the merge's own delivery, still unhandled, shows that it's new.
     *
     * @param  PullRequestState|null  $before  null when it had no row
     * @param  Collection<int, GitHubDelivery>  $deliveries
     */
    private function hasJustMerged(PullRequest $pullRequest, ?PullRequestState $before, Collection $deliveries): bool
    {
        if ($pullRequest->state !== PullRequestState::Merged || $before === PullRequestState::Merged) {
            return false;
        }

        return $before !== null || $deliveries->contains(
            fn (GitHubDelivery $delivery): bool => $delivery->handled_at === null && $delivery->action === 'closed' && $delivery->merged,
        );
    }

    /**
     * Take the details from the newest delivery, which needn't be the one being handled. A later time that's already kept
     * stays, as its delivery may have been cleared.
     *
     * @param  Collection<int, GitHubDelivery>  $deliveries
     */
    private function keep(PullRequest $pullRequest, Collection $deliveries): void
    {
        $newest = $this->newest($deliveries);

        if ($pullRequest->exists && $this->isOlder($newest, $pullRequest)) {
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
     * @param  Collection<int, GitHubDelivery>  $deliveries
     */
    private function newest(Collection $deliveries): GitHubDelivery
    {
        return $deliveries->sortByDesc($this->age(...))->firstOrFail();
    }

    /**
     * What to sort deliveries by, the oldest first. Of two from the same second, the last to arrive is the newer, and a
     * reading, which has no id, came after them all.
     *
     * @return array{int, int}
     */
    private function age(GitHubDelivery $delivery): array
    {
        return [$delivery->pull_request_updated_at->getTimestamp(), $delivery->exists ? $delivery->id : PHP_INT_MAX];
    }

    private function isOlder(GitHubDelivery $delivery, PullRequest $pullRequest): bool
    {
        return $delivery->pull_request_updated_at->lt($pullRequest->pull_request_updated_at);
    }

    /**
     * @return array{named: array<string, Issue>, fixed: array<string, Issue>}
     */
    private function find(GitHubDelivery $delivery): array
    {
        return $this->findNamedIssues->handle($delivery->title, $delivery->body, $delivery->head_branch);
    }

    /**
     * @param  array<string, Issue>  $issues
     * @return list<int> in order
     */
    private function ids(array $issues): array
    {
        $ids = array_map(fn (Issue $issue): int => $issue->id, array_values($issues));
        sort($ids);

        return $ids;
    }

    /**
     * Each new link locks its issue lightly, so they're added in id order, as Issue::lockTogether() locks.
     *
     * @param  list<int>  $ids
     */
    private function link(PullRequest $pullRequest, array $ids): void
    {
        $now = now();

        DB::table('issue_pull_request')->insertOrIgnore(array_map(
            fn (int $id): array => ['issue_id' => $id, 'pull_request_id' => $pullRequest->id, 'created_at' => $now],
            $ids,
        ));
    }

    /**
     * Mark these links as fixes, and no others of the pull request.
     *
     * @param  list<int>  $ids
     */
    private function keepFixes(PullRequest $pullRequest, array $ids): void
    {
        $links = DB::table('issue_pull_request')->where('pull_request_id', $pullRequest->id);

        $links->clone()->where('fixes', true)->whereNotIn('issue_id', $ids)->update(['fixes' => false]);
        $links->clone()->where('fixes', false)->whereIn('issue_id', $ids)->update(['fixes' => true]);
    }
}
