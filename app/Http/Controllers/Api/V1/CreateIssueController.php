<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Issues\CreateIssueWithLinks;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\CreateIssueRequest;
use App\Http\Resources\MadeIssueResource;
use App\Models\Project;
use Illuminate\Http\JsonResponse;

/**
 * Makes an issue in Triage, as the create_issue tool does: 201 when it's made, and 200 when its `key` had made it.
 */
class CreateIssueController extends Controller
{
    public function __invoke(CreateIssueRequest $request, CreateIssueWithLinks $create): JsonResponse
    {
        /** @var Project $project `project` is required */
        $project = $request->project();

        ['issue' => $issue, 'created' => $created, 'personAdded' => $personAdded] = $create->handle(
            actor: $request->actor(),
            project: $project,
            title: $request->string('title')->value(),
            description: $request->input('description'),
            labels: $request->labels(),
            reporterEmail: $request->input('reporter_email'),
            reporterName: $request->input('reporter_name'),
            key: $request->input('key'),
        );

        return response()->json((new MadeIssueResource($issue, $created, $personAdded))->resolve(), $created ? 201 : 200);
    }
}
