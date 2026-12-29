<?php

use App\Http\Middleware\EnsureTokenFitsActor;
use App\Http\Middleware\RecordTokenUse;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->group('token-auth', [
            'auth:api,program',
            EnsureTokenFitsActor::class,
            RecordTokenUse::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // A file's address is opened by more than pages: an image on one, or curl with a token. Only a browser asking
        // for a page is sent to sign in; anything else would save or show the sign-in page as the file, and an image
        // that failed would become where the person lands after signing in. A refused token can't be looked for
        // instead, as Passport blanks the header.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*')
                || $request->expectsJson()
                || ($request->is('uploads/*') && ! str_contains((string) $request->header('Accept'), 'text/html')),
        );
    })->create();
