<?php

use App\Http\Controllers\OAuth\IssueTokenController;
use App\Http\Controllers\OAuth\RegisterClientController;
use App\Http\Middleware\AlwaysAskForApproval;
use App\Mcp\Servers\HubServer;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;
use Laravel\Passport\Http\Middleware\CheckToken;

// laravel/mcp loads this file by itself.

// For people, through OAuth, and for programs, with their own tokens.
Mcp::web('/mcp', HubServer::class)
    ->middleware(['token-auth', CheckToken::using('mcp:use'), 'throttle:mcp']);

// How a client finds out where to sign in.
Mcp::oauthRoutes(registration: false);

Route::prefix('oauth')->group(function () {
    // The discovery document looks for this name.
    Route::post('/register', RegisterClientController::class)
        ->middleware('throttle:oauth-register')
        ->name('mcp.oauth.register');

    // The only Passport routes Hub needs, with Passport's names, which its views, the discovery documents and the
    // headers against framing look for. Its others are off (AppServiceProvider::register()).
    Route::name('passport.')->group(function () {
        Route::post('/token', [IssueTokenController::class, 'issueToken'])
            ->middleware('throttle:60,1')
            ->name('token');

        Route::get('/authorize', [AuthorizationController::class, 'authorize'])
            ->middleware(['web', AlwaysAskForApproval::class])
            ->name('authorizations.authorize');

        Route::middleware(['web', 'auth:web'])->group(function () {
            Route::post('/authorize', [ApproveAuthorizationController::class, 'approve'])->name('authorizations.approve');
            Route::delete('/authorize', [DenyAuthorizationController::class, 'deny'])->name('authorizations.deny');
        });
    });
});
