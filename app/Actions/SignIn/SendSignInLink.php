<?php

namespace App\Actions\SignIn;

use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Support\Str;

/**
 * Emails a person a single-use link that signs them in. An address that isn't a person's gets nothing.
 */
class SendSignInLink
{
    public function handle(string $email): void
    {
        $user = User::query()->where('email', User::normaliseEmail($email))->first();

        if ($user === null) {
            return;
        }

        $plainToken = Str::random(64);

        $user->loginTokens()->create([
            'token' => hash('sha256', $plainToken),
            'expires_at' => now()->addMinutes(SignInLink::EXPIRES_IN_MINUTES),
        ]);

        $url = rtrim((string) config('app.url'), '/').route('login.link', ['token' => $plainToken], absolute: false);

        $user->notify(new SignInLink($url));
    }
}
