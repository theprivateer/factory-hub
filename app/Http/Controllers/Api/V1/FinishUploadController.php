<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Uploads\FinishUpload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ApiRequest;
use App\Http\Resources\UploadedFileResource;
use Illuminate\Http\JsonResponse;

/**
 * Finishes an upload, as the finish_upload tool does.
 */
class FinishUploadController extends Controller
{
    public function __invoke(ApiRequest $request, FinishUpload $finish, string $id): JsonResponse
    {
        return response()->json((new UploadedFileResource($finish->handle($request->actor(), $id)))->resolve());
    }
}
