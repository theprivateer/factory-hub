<?php

namespace App\Actions\GitHub;

use App\Enums\CatchUpResult;
use App\Enums\PullRequestState;
use App\Models\GitHubDelivery;
use App\Models\PullRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Reads pull requests from GitHub as they are now, for when Hub missed their deliveries, and has LinkPullRequest treat
 * each reading as it treats a delivery. Run every hour (routes/console.php), or by hand with github:catch-up.
 *
 * A reading is a GitHubDelivery that's never saved. It closes an issue only when Hub's own row goes from not merged to
 * merged, so a pull request that's new to Hub and has merged already is linked and closes nothing.
 *
 * @phpstan-type Target array{name: string, repositoryName: string, number: int, repositoryId: int|null}
 * @phpstan-type Result array{name: string, result: CatchUpResult, reason: string|null}
 */
class CatchUpPullRequests
{
    public function __construct(
        private GitHubApp $gitHub,
        private ReadPullRequestPayload $readPayload,
        private LinkPullRequest $linkPullRequest,
    ) {}

    /**
     * Give it the addresses of pull requests on github.com, or none for every one that Hub shows as open or a draft.
     *
     * It gives back a result for each, in order, and why it stopped if it did. One given twice is read once. A name is
     * such as `example/demo#7`, or for a bad address, what was given.
     *
     * @param  list<string>  $addresses
     * @return array{results: list<Result>, stopped: string|null}
     */
    public function handle(array $addresses = []): array
    {
        $targets = $addresses === [] ? $this->unfinished() : $this->addressed($addresses);
        $results = [];
        $merged = [];
        $accountId = null;
        $stopped = null;

        try {
            $this->gitHub->ensureSettings();

            if (array_filter($targets, is_array(...)) !== []) {
                $accountId = $this->gitHub->accountId();
            }
        } catch (GitHubReadFailed $failure) {
            $stopped = $failure->getMessage();
        }

        foreach ($targets as $place => $target) {
            if (is_string($target)) {
                $results[$place] = $this->result($target, CatchUpResult::BadAddress);

                continue;
            }

            if ($stopped !== null || $accountId === null) {
                $results[$place] = $this->result($target['name'], CatchUpResult::NotTried);

                continue;
            }

            try {
                $reading = $this->read($target, $accountId);
            } catch (GitHubReadFailed $failure) {
                $results[$place] = $this->result($target['name'], CatchUpResult::Failed, $failure->getMessage());
                $stopped = $failure->stops ? $failure->getMessage() : null;

                continue;
            }

            if ($reading instanceof CatchUpResult) {
                $results[$place] = $this->result($target['name'], $reading);
            } elseif ($reading->merged) {
                $merged[$place] = [$target['name'], $reading];
            } else {
                $results[$place] = $this->apply($target['name'], $reading);
            }
        }

        // Last, even after stopping early. If another pull request that fixes the same issue was closed while Hub was
        // down, Hub has to know that first, or that one holds the issue open for good. This helps only when this run
        // reads the closed one before it stops: otherwise the issue has to be moved by hand (docs/github-app.md).
        foreach ($merged as $place => [$name, $reading]) {
            $results[$place] = $this->apply($name, $reading);
        }

        ksort($results);

        return ['results' => array_values($results), 'stopped' => $stopped];
    }

    /**
     * The pull requests that can still change without being reopened. Two can have the same name, if one's repository was
     * renamed and another has its old name.
     *
     * @return list<Target>
     */
    private function unfinished(): array
    {
        return array_values(PullRequest::query()
            ->whereIn('state', [PullRequestState::Open, PullRequestState::Draft])
            ->orderBy('id')
            ->get(['id', 'repository_id', 'repository_name', 'number'])
            ->map(fn (PullRequest $pullRequest): array => [
                'name' => "{$pullRequest->repository_name}#{$pullRequest->number}",
                'repositoryName' => $pullRequest->repository_name,
                'number' => $pullRequest->number,
                'repositoryId' => $pullRequest->repository_id,
            ])
            ->all());
    }

    /**
     * @param  list<string>  $addresses
     * @return list<Target|string> a bad address as it was given
     */
    private function addressed(array $addresses): array
    {
        $targets = [];

        foreach ($addresses as $address) {
            // `.` and `..` are no repository's name, and would change the address that's asked for.
            if (preg_match('~\A(?i:https://github\.com)/([\w-]+/(?!\.{1,2}/)[\w.-]+)/pull/([1-9]\d{0,17})(?:[/?#].*)?\z~s', $address, $parts) !== 1) {
                // No name has a space, so this can't take a pull request's place.
                $targets["bad {$address}"] = $address;

                continue;
            }

            $name = "{$parts[1]}#{$parts[2]}";

            // GitHub's names are the same in any case.
            $targets[strtolower($name)] ??= [
                'name' => $name,
                'repositoryName' => $parts[1],
                'number' => (int) $parts[2],
                'repositoryId' => null,
            ];
        }

        return array_values($targets);
    }

    /**
     * @param  Target  $target
     *
     * @throws GitHubReadFailed
     */
    private function read(array $target, int $accountId): GitHubDelivery|CatchUpResult
    {
        $answer = $this->gitHub->pullRequest($target['repositoryName'], $target['number']);

        if ($answer === null) {
            return CatchUpResult::NotFound;
        }

        $payload = $this->readPayload->fromAnswer($answer);
        $validator = Validator::make($payload, [
            ...$this->readPayload->rules($payload),
            'repository.owner.id' => ['required', 'integer:strict'],
        ]);

        if ($validator->fails()) {
            // Names only, as they are in GitHub's answer.
            $fields = preg_replace(['/\Arepository\b/', '/\Apull_request\./'], ['base.repo', ''], $validator->errors()->keys());

            throw new GitHubReadFailed("GitHub's answer couldn't be read: ".implode(', ', $fields).'.');
        }

        // The app may be able to read anyone's public repository, and a stranger's text must not link to an issue.
        if ($payload['repository']['owner']['id'] !== $accountId) {
            throw new GitHubReadFailed("Its repository doesn't belong to the account the GitHub App is installed on.");
        }

        if ($target['repositoryId'] !== null && $payload['repository']['id'] !== $target['repositoryId']) {
            throw new GitHubReadFailed('Another repository has that name now.');
        }

        if (! $this->readPayload->isFromItsOwnRepository($payload)) {
            return CatchUpResult::Fork;
        }

        return new GitHubDelivery(['action' => GitHubDelivery::READ, ...$this->readPayload->values($payload)]);
    }

    /**
     * @return Result
     */
    private function apply(string $name, GitHubDelivery $reading): array
    {
        try {
            $isKept = DB::transaction(fn (): bool => $this->linkPullRequest->handle(
                $reading,
                GitHubDelivery::lockAllOf($reading->repository_id, $reading->number)->push($reading),
            ));
        } catch (Throwable $exception) {
            // Its class only: a database exception's message holds the title.
            return $this->result($name, CatchUpResult::Failed, "Hub couldn't save it (".$exception::class.').');
        }

        return $this->result($name, $isKept ? CatchUpResult::Read : CatchUpResult::NamesNoIssue);
    }

    /**
     * @return Result
     */
    private function result(string $name, CatchUpResult $result, ?string $reason = null): array
    {
        return ['name' => $name, 'result' => $result, 'reason' => $reason];
    }
}
