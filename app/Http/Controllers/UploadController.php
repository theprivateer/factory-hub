<?php

namespace App\Http\Controllers;

use App\Models\Upload;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives a finished upload to whoever is signed in, or has a token: every person can see every issue, so there's no
 * narrower rule. The route does that check.
 *
 * On R2 it redirects to a short-lived signed URL, which is on R2's address, so the file can't act as one of Hub's
 * pages. A local disk's file is on Hub's address, so Hub sends it itself, with its recorded type, `nosniff`, and a
 * sandbox. PDFs have no sandbox, which would likely stop a browser opening them.
 *
 * Neither answer is cached, so Hub's address refuses at once after signing out. A signed R2 URL already given out
 * still works until it expires, up to Upload::DOWNLOAD_MINUTES.
 */
class UploadController extends Controller
{
    public function __invoke(string $upload): Response
    {
        // An unfinished upload is no different from one that doesn't exist, even to whoever started it.
        $upload = Upload::query()->whereKey($upload)->whereNotNull('finished_at')->first() ?? abort(404);

        $signedUrl = $upload->signedUrl();

        if ($signedUrl !== null) {
            return redirect()->away($signedUrl, headers: ['Cache-Control' => 'private, no-store']);
        }

        $disk = Upload::disk();

        abort_unless($disk->fileExists($upload->path), 404);

        $headers = [
            'Content-Type' => $upload->mime_type,
            'Content-Disposition' => $upload->contentDisposition(),
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ];

        if ($upload->mime_type !== 'application/pdf') {
            $headers['Content-Security-Policy'] = "default-src 'none'; sandbox";
        }

        return $disk->response($upload->path, headers: $headers);
    }
}
