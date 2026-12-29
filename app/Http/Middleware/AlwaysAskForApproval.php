<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shows the approval page every time, whatever `prompt` a client sends. Otherwise Passport skips the page for a client
 * that's already connected, whose id any program on the computer could use, and `prompt=login` signs the person out of
 * every browser.
 */
class AlwaysAskForApproval
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $request->merge(['prompt' => 'consent']);

        return $next($request);
    }
}
