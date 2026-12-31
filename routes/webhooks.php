<?php

use App\Http\Controllers\GitHubWebhookController;
use App\Http\Middleware\EnsureGitHubSignature;
use Illuminate\Support\Facades\Route;

// What other services send to Hub, loaded by bootstrap/app.php in no middleware group. The signature is the protection,
// so there's no session or CSRF check. There's no rate limit either: GitHub doesn't send a refused delivery again, so a
// limit would lose some in a burst. docs/github-app.md says how to set the app up.

Route::post('/webhooks/github', GitHubWebhookController::class)
    ->middleware(EnsureGitHubSignature::class)
    ->name('webhooks.github');
