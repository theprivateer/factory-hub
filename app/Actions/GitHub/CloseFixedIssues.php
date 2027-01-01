<?php

namespace App\Actions\GitHub;

use App\Actions\Issues\ChangeIssueStatus;
use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Models\Issue;
use App\Models\Program;
use App\Models\PullRequest;
use Illuminate\Support\Facades\DB;

/**
 * Moves the issues a pull request fixes to Done, as GitHub, except those closed already and those that another pull
 * request, still open or a draft, fixes too. Nothing else from GitHub changes an issue.
 *
 * Only for a pull request that has just merged, or an issue that was reopened would close again. Call it inside the
 * transaction that saved it as merged.
 */
class CloseFixedIssues
{
    public function __construct(private ChangeIssueStatus $changeIssueStatus) {}

    public function handle(PullRequest $pullRequest): void
    {
        $fixed = DB::table('issue_pull_request')
            ->where('pull_request_id', $pullRequest->id)
            ->where('fixes', true)
            ->pluck('issue_id')
            ->all();

        if ($fixed === []) {
            return;
        }

        $open = Issue::lockTogether($fixed)->reject(fn (Issue $issue): bool => $issue->status->isClosed());

        // Only once they're locked: of two pull requests merging together, the second waits above for the first, and has to
        // see here that it has merged.
        $heldOpen = DB::table('issue_pull_request')
            ->join('pull_requests', 'pull_requests.id', '=', 'issue_pull_request.pull_request_id')
            ->whereIntegerInRaw('issue_pull_request.issue_id', $open->modelKeys())
            ->where('issue_pull_request.fixes', true)
            ->whereIn('pull_requests.state', [PullRequestState::Open, PullRequestState::Draft])
            ->distinct()
            ->pluck('issue_pull_request.issue_id')
            ->all();

        $closing = $open->except($heldOpen);

        if ($closing->isEmpty()) {
            return;
        }

        $gitHub = Program::gitHub();

        foreach ($closing as $issue) {
            $this->changeIssueStatus->handle($gitHub, $issue, IssueStatus::Done);
        }
    }
}
