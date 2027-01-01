<?php

namespace App\Http\Controllers;

use App\Actions\GitHub\AcceptDelivery;
use App\Actions\GitHub\ReadPullRequestPayload;
use App\Models\GitHubDelivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Takes a delivery from GitHub, once EnsureGitHubSignature has let it through: a 202 when it's recorded and queued, and a
 * 200 when there's nothing to do. The statuses are for whoever reads GitHub's list of deliveries (docs/github-app.md).
 */
class GitHubWebhookController extends Controller
{
    public function __invoke(Request $request, ReadPullRequestPayload $read, AcceptDelivery $accept): JsonResponse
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
            ...$read->rules($payload),
        ]);

        if ($validator->fails()) {
            // Names only: a private repository's text has no place in the log.
            Log::warning('A signed GitHub delivery could not be read.', [
                'delivery_id' => Str::isUuid($deliveryId) ? $deliveryId : null,
                'fields' => $validator->errors()->keys(),
            ]);

            return response()->json(['message' => 'The delivery could not be read.'], 422);
        }

        if (! $read->isFromItsOwnRepository($payload)) {
            return response()->json(['message' => "Ignored: the pull request isn't from a branch of this repository."]);
        }

        $accepted = $accept->handle((string) $deliveryId, ['action' => $payload['action'], ...$read->values($payload)]);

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
