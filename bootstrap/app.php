<?php

use App\Http\Middleware\EnsureTokenFitsActor;
use App\Http\Middleware\RecordTokenUse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->group('token-auth', [
            'auth:api,program',
            EnsureTokenFitsActor::class,
            RecordTokenUse::class,
        ]);

        // The HTTP API is for programs only. Passport refuses the guard a person's token and an app's.
        $middleware->group('program-auth', [
            'auth:program',
            EnsureTokenFitsActor::class,
            RecordTokenUse::class,
        ]);

        // The API reads arguments as they're sent: a blank reporter_email made null would be "not given", and the issue
        // would silently be the default reporter's.
        $isApi = fn (Request $request): bool => $request->is('api/*');
        $middleware->trimStrings(except: [$isApi]);
        $middleware->convertEmptyStringsToNull(except: [$isApi]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A file's address is opened by more than pages: an image on one, or curl with a token. Only a browser asking
        // for a page is sent to sign in; anything else would save or show the sign-in page as the file, and an image
        // that failed would become where the person lands after signing in. A refused token can't be looked for
        // instead, as Passport blanks the header.
        //
        // An MCP client is never sent to sign in either: it needs the 401 that says how.
        //
        // The API's paths are compared as bytes: is() matches nothing when a path isn't UTF-8, and Laravel's refusal of
        // one would then be a page.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => str_starts_with($request->decodedPath(), 'api/')
                || $request->is('mcp', 'oauth/token', 'oauth/register')
                || $request->expectsJson()
                || ($request->is('uploads/*') && ! str_contains((string) $request->header('Accept'), 'text/html')),
        );

        // Passport reports every token it refuses, and an MCP client's runs out each day.
        $exceptions->dontReportWhen(
            fn (Throwable $exception) => $exception instanceof OAuthServerException && $exception->getHttpStatusCode() < 500,
        );
    })->create();
