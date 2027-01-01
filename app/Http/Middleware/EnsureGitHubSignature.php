<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Lets through only what was signed with this Hub's webhook secret, so not another app's deliveries, which have a secret
 * of their own. With no secret set, nothing gets through.
 *
 * Nothing is logged: anyone could fill the log, and GitHub shows the reply beside each delivery.
 */
class EnsureGitHubSignature
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('services.github.webhook_secret');

        // An empty secret would accept anyone who signs with an empty key.
        if (! is_string($secret) || $secret === '') {
            return response()->json(['message' => 'The GitHub webhook has no secret set.'], 503);
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Hub-Signature-256'))) {
            return response()->json(['message' => 'The signature is missing or wrong.'], 401);
        }

        return $next($request);
    }
}
