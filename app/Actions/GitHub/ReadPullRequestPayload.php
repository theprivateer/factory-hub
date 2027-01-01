<?php

namespace App\Actions\GitHub;

use Carbon\CarbonImmutable;
use Illuminate\Validation\Rule;

/**
 * How Hub reads a pull request in GitHub's JSON, for both the webhook and the catch-up. A payload here has a delivery's
 * shape, with `repository` and `pull_request`. fromAnswer() gives that shape to an answer from GitHub's API.
 */
class ReadPullRequestPayload
{
    /**
     * @param  array<mixed>  $answer  a pull request, as GitHub's API gives it
     * @return array<string, mixed>
     */
    public function fromAnswer(array $answer): array
    {
        return [
            'repository' => data_get($answer, 'base.repo'),
            // GitHub doesn't promise `draft` here.
            'pull_request' => ['draft' => false, ...$answer],
        ];
    }

    /**
     * What a payload has to hold before the other methods can read it.
     *
     * @param  array<mixed>  $payload
     * @return array<string, list<mixed>>
     */
    public function rules(array $payload): array
    {
        return [
            'repository.id' => ['required', 'integer:strict'],
            'repository.full_name' => ['required', 'string'],
            'pull_request.number' => ['required', 'integer:strict'],
            'pull_request.title' => ['required', 'string'],
            'pull_request.body' => ['present', 'nullable', 'string'],
            'pull_request.html_url' => ['required', 'string', 'url:https'],
            'pull_request.head.ref' => ['required', 'string'],
            'pull_request.head.repo' => ['present', 'nullable', 'array'],
            'pull_request.head.repo.id' => [Rule::requiredIf(is_array(data_get($payload, 'pull_request.head.repo'))), 'integer:strict'],
            'pull_request.state' => ['required', 'string', 'in:open,closed'],
            'pull_request.draft' => ['required', 'boolean:strict'],
            // GitHub can send null here when a pull request is opened or edited.
            'pull_request.merged' => ['present', 'nullable', 'boolean:strict'],
            // `p` takes UTC only as `Z`, and `P` only as `+00:00`.
            'pull_request.updated_at' => ['required', 'string', 'date_format:Y-m-d\TH:i:sp,Y-m-d\TH:i:sP,Y-m-d\TH:i:s.vp,Y-m-d\TH:i:s.vP'],
        ];
    }

    /**
     * Whether its branch is in the repository itself. Anyone can open one from a fork, so nothing of that is kept or
     * logged. A null `head.repo` is a fork that's gone. `head.repo.fork` is no use: it's true for a repository's own
     * branches when the repository is itself a fork.
     *
     * @param  array<mixed>  $payload
     */
    public function isFromItsOwnRepository(array $payload): bool
    {
        return ($payload['pull_request']['head']['repo']['id'] ?? null) === $payload['repository']['id'];
    }

    /**
     * What a GitHubDelivery holds of it, all but the action.
     *
     * @param  array<mixed>  $payload
     * @return array{repository_id: int, repository_name: string, number: int, title: string, body: string|null, url: string, head_branch: string, state: string, draft: bool, merged: bool, pull_request_updated_at: CarbonImmutable}
     */
    public function values(array $payload): array
    {
        $pullRequest = $payload['pull_request'];

        return [
            'repository_id' => $payload['repository']['id'],
            'repository_name' => $this->storable($payload['repository']['full_name']),
            'number' => $pullRequest['number'],
            'title' => $this->storable($pullRequest['title']),
            'body' => $pullRequest['body'] === null ? null : $this->storable($pullRequest['body']),
            'url' => $this->storable($pullRequest['html_url']),
            'head_branch' => $this->storable($pullRequest['head']['ref']),
            'state' => $pullRequest['state'],
            'draft' => $pullRequest['draft'],
            'merged' => $pullRequest['merged'] ?? false,
            // Eloquent stores a time as it reads, whatever its zone.
            'pull_request_updated_at' => CarbonImmutable::parse($pullRequest['updated_at'])->utc(),
        ];
    }

    /**
     * Postgres can't store a NUL.
     */
    private function storable(string $text): string
    {
        return str_replace("\0", '', $text);
    }
}
