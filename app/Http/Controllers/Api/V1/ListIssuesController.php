<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Issues\ListIssues;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListIssuesRequest;
use App\Http\Resources\IssueListResource;
use App\Models\Issue;
use Illuminate\Http\JsonResponse;

/**
 * Finds issues by their ids or exact title, as the list_issues tool does: oldest first, and one page only. `total` says
 * how many matched.
 */
class ListIssuesController extends Controller
{
    public function __invoke(ListIssuesRequest $request, ListIssues $list): JsonResponse
    {
        $identifiers = $request->identifiers();
        $found = $identifiers === null ? null : Issue::findManyByIdentifier($identifiers, ['id', 'project_id', 'number']);

        ['issues' => $issues, 'total' => $total] = $list->handle(
            project: $request->project(),
            ids: $found === null ? null : array_values($found->map(fn (Issue $issue): int => $issue->id)->all()),
            title: $request->input('title'),
            createdSince: $request->createdSince(),
        );

        return response()->json([
            'total' => $total,
            'issues' => IssueListResource::collection($issues)->resolve(),
            'missing_ids' => array_values(array_diff($identifiers ?? [], $found?->keys()->all() ?? [])),
        ]);
    }
}
