<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\Token;
use Symfony\Component\HttpFoundation\Response;

/**
 * Records when a token was last used, for people's and programs' tokens alike, so Admin can show the access history.
 * Tokens with no row of their own (a transient cookie token, or `Passport::actingAs` in tests) are skipped. It writes
 * through the base query builder so the token's `updated_at` stays when it was made or revoked.
 */
class RecordTokenUse
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user instanceof OAuthenticatable ? $user->currentAccessToken() : null;
        $tokenId = $token instanceof AccessToken ? $token->toArray()['oauth_access_token_id'] ?? null : null;

        if (is_string($tokenId) && $tokenId !== '') {
            Token::query()->whereKey($tokenId)->toBase()->update(['last_used_at' => now()]);
        }

        return $next($request);
    }
}
