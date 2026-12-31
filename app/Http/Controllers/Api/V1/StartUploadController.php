<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Uploads\StartUpload;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StartUploadRequest;
use App\Http\Resources\StartedUploadResource;
use Illuminate\Http\JsonResponse;

/**
 * Starts an upload, as the start_upload tool does, and says where to PUT the file.
 */
class StartUploadController extends Controller
{
    public function __invoke(StartUploadRequest $request, StartUpload $start): JsonResponse
    {
        $started = $start->handle(
            $request->actor(),
            $request->string('name')->value(),
            $request->integer('size'),
            $request->string('sha256')->value(),
        );

        return response()->json((new StartedUploadResource($started))->resolve());
    }
}
