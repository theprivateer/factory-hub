<?php

namespace App\Http\Controllers;

use App\Actions\GitHub\AcceptDelivery;
use App\Models\GitHubDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Takes a delivery from GitHub, once EnsureGitHubSignature has let it through: a 202 when it's recorded and queued, and a
 * 200 when there's nothing to do. The statuses are for whoever reads GitHub's list of deliveries (docs/github-app.md).
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, AcceptDelivery $accept): JsonResponse
    {
        if ($request->header('X-GitHub-Event') !== 'pull_request') {
            return $this->ignored();
        }

        $payload = $this->payload($request);
        $action = $payload['action'] ?? null;

        if (is_string($action) && ! in_array($action, GitHubDelivery::ACTIONS, true)) {
            return $this->ignored();
        }

        $deliveryId = $request->header('X-GitHub-Delivery');
        $validator = Validator::make([...$payload, 'delivery_id' => $deliveryId], [
            'delivery_id' => ['required', 'uuid'],
            'action' => ['required', 'string'],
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
        ]);

        if ($validator->fails()) {
            // Names only: a private repository's text has no place in the log.
            Log::warning('A signed GitHub delivery could not be read.', [
                'delivery_id' => Str::isUuid($deliveryId) ? $deliveryId : null,
                'fields' => $validator->errors()->keys(),
            ]);

            return response()->json(['message' => 'The delivery could not be read.'], 422);
        }

        // Anyone can open one from a fork, so nothing of it is kept or logged. A null `head.repo` is a fork that's gone.
        // `head.repo.fork` is no use: it's true for a repository's own branches when the repository is itself a fork.
        if (($payload['pull_request']['head']['repo']['id'] ?? null) !== $payload['repository']['id']) {
            return response()->json(['message' => "Ignored: the pull request isn't from a branch of this repository."]);
        }

        $accepted = $accept->handle((string) $deliveryId, [
            'action' => $payload['action'],
            'repository_id' => $payload['repository']['id'],
            'repository_name' => $payload['repository']['full_name'],
            'number' => $payload['pull_request']['number'],
            'title' => $payload['pull_request']['title'],
            'body' => $payload['pull_request']['body'],
            'url' => $payload['pull_request']['html_url'],
            'head_branch' => $payload['pull_request']['head']['ref'],
            'state' => $payload['pull_request']['state'],
            'draft' => $payload['pull_request']['draft'],
            'merged' => $payload['pull_request']['merged'] ?? false,
            // Eloquent stores a time as it reads, whatever its zone.
            'pull_request_updated_at' => CarbonImmutable::parse($payload['pull_request']['updated_at'])->utc(),
        ]);

        return $accepted
            ? response()->json(['message' => 'Accepted.'], 202)
            : response()->json(['message' => 'Already handled.']);
    }

    /**
     * The payload, however the app is set to send it: as JSON, or as JSON in a form's `payload` field. Empty when it
     * can't be read.
     *
     * @return array<mixed>
     */
    private function payload(Request $request): array
    {
        if ($request->isJson()) {
            return $request->json()->all();
        }

        $field = $request->post('payload');
        $payload = is_string($field) ? json_decode($field, true) : null;

        return is_array($payload) ? $payload : [];
    }

    private function ignored(): JsonResponse
    {
        return response()->json(['message' => 'Ignored: Hub has no use for this event.']);
    }
}
