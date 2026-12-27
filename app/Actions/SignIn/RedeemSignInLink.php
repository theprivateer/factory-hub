<?php

namespace App\Actions\SignIn;

use App\Models\LoginToken;
use App\Models\User;

/**
 * Uses up a sign-in link's token and gives back its person, or null when the token is unknown, used or expired.
 */
class RedeemSignInLink
{
    public function handle(string $token): ?User
    {
        $hash = hash('sha256', $token);

        $redeemed = LoginToken::query()
            ->where('token', $hash)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->update(['used_at' => now()]);

        if ($redeemed !== 1) {
            return null;
        }

        return LoginToken::query()->where('token', $hash)->first()?->user;
    }
}
