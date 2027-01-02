<?php

namespace App\Actions\SignIn;

use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Emails a person a single-use link that signs them in. An address that isn't a person's gets nothing.
 *
 * The person is locked until the link is saved, so a change of address (UpdatePerson), which deletes their unused links,
 * can't miss one being made for the old address. The email goes once the lock is gone.
 */
class SendSignInLink
{
    public function handle(#[\SensitiveParameter] string $email): void
    {
        $plainToken = Str::random(64);

        $user = DB::transaction(function () use ($email, $plainToken): ?User {
            $user = User::query()->where('email', User::normaliseEmail($email))->sharedLock()->first();

            $user?->loginTokens()->create([
                'token' => hash('sha256', $plainToken),
                'expires_at' => now()->addMinutes(SignInLink::EXPIRES_IN_MINUTES),
            ]);

            return $user;
        });

        if ($user === null) {
            return;
        }

        $url = rtrim((string) config('app.url'), '/').route('login.link', ['token' => $plainToken], absolute: false);

        $user->notify(new SignInLink($url));
    }
}
