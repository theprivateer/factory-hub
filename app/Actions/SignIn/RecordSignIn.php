<?php

namespace App\Actions\SignIn;

use App\Models\User;

/**
 * Keeps when a person last signed in, for Admin. It's called for Laravel's `Login` event (AppServiceProvider). A sign-in
 * is a link used, or a return through the remember cookie once the session has gone, and not a page view. It writes
 * through the base query builder so the person's `updated_at` stays.
 */
class RecordSignIn
{
    public function handle(User $user): void
    {
        User::query()->whereKey($user->getKey())->toBase()->update(['last_signed_in_at' => now()]);
    }
}
