<?php

namespace App\Http\Middleware;

use App\Models\Program;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Laravel\Passport\Guards\TokenGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * Refuses a program signed in with a token that wasn't made for programs. Passport's guard takes a token from a client
 * with no provider under any guard, so a person's token whose person has gone would otherwise pass, under the
 * `program` guard, as the program with the same id. Programs' tokens always come from a client whose provider is
 * `programs` (CreateProgramToken).
 */
class EnsureTokenFitsActor
{
    /**
     * @param  Closure(Request): (Response)  $next
     *
     * @throws AuthenticationException
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user() instanceof Program) {
            $guard = auth()->guard();

            if (! $guard instanceof TokenGuard || $guard->client()?->provider !== 'programs') {
                throw new AuthenticationException;
            }
        }

        return $next($request);
    }
}
