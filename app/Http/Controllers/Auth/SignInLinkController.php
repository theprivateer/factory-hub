<?php

namespace App\Http\Controllers\Auth;

use App\Actions\SignIn\RedeemSignInLink;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SignInLinkController extends Controller
{
    /**
     * Sign in the link's person, and remember them until they sign out.
     */
    public function __invoke(Request $request, string $token, RedeemSignInLink $redeemSignInLink): RedirectResponse
    {
        $user = $redeemSignInLink->handle($token);

        if ($user === null) {
            return redirect()->route('login')->with(
                'error',
                'That sign-in link has expired or has already been used. Ask for a new one below.',
            );
        }

        Auth::login($user, remember: true);

        $request->session()->regenerate();

        return redirect()->intended(route('home'));
    }
}
