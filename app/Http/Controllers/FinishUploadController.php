<?php

namespace App\Http\Controllers;

use App\Actions\Uploads\FinishUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Finishes an upload the person signed in started, once the browser has sent the file, and gives its Markdown.
 */
class FinishUploadController extends Controller
{
    public function __invoke(Request $request, FinishUpload $finish, string $upload): JsonResponse
    {
        return response()->json(['markdown' => $finish->handle($request->user(), $upload)->markdown()]);
    }
}
