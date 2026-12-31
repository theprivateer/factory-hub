<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Projects\ListProjectsWithTriageCounts;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApiRequest;
use App\Http\Resources\ProjectListResource;
use Illuminate\Http\JsonResponse;

/**
 * The projects and the statuses, as the list_projects tool gives them.
 */
class ListProjectsController extends Controller
{
    public function __invoke(ApiRequest $request, ListProjectsWithTriageCounts $list): JsonResponse
    {
        return response()->json((new ProjectListResource($list->handle()))->resolve());
    }
}
