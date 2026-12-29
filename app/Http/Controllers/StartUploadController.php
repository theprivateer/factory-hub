<?php

namespace App\Http\Controllers;

use App\Actions\Uploads\StartUpload;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Starts an upload for the person signed in, and says where the browser sends the file. One they've uploaded before has
 * nothing to send, so it gives its Markdown and no URL.
 */
class StartUploadController extends Controller
{
    public function __invoke(Request $request, StartUpload $start): JsonResponse
    {
        // Only their types. The rules are StartUpload's.
        $request->validate([
            'name' => ['required', 'string'],
            'size' => ['required', 'integer:strict'],
            'sha256' => ['required', 'string'],
        ]);

        $started = $start->handle(
            $request->user(),
            $request->string('name')->value(),
            $request->integer('size'),
            $request->string('sha256')->value(),
        );

        return response()->json([
            'id' => $started->upload->id,
            'url' => $started->url,
            'headers' => (object) $started->headers, // An empty array would be a list in JSON.
            'markdown' => $started->upload->finished_at === null ? null : $started->upload->markdown(),
        ]);
    }
}
