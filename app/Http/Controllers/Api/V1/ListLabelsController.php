<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Labels\ListLabelsToChoose;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApiRequest;
use App\Http\Resources\LabelListResource;
use Illuminate\Http\JsonResponse;

/**
 * The labels that can be added to an issue, as the list_labels tool gives them.
 */
class ListLabelsController extends Controller
{
    public function __invoke(ApiRequest $request, ListLabelsToChoose $list): JsonResponse
    {
        return response()->json((new LabelListResource($list->handle([])))->resolve());
    }
}
