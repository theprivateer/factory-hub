<?php

namespace App\Http\Controllers\Auth;

use App\Actions\SignIn\SendSignInLink;
use App\Http\Controllers\Controller;
use App\Notifications\SignInLink;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SignInController extends Controller
{
    /**
     * Show the sign-in page.
     */
    public function create(): View
    {
        return view('auth.sign-in');
    }

    /**
     * Email a sign-in link, answering the same whether or not the address is a person's.
     */
    public function store(Request $request, SendSignInLink $sendSignInLink): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
        ]);

        $email = trim($validated['email']);

        $sendSignInLink->handle($email);

        return redirect()->route('login')->with(
            'status',
            "Check your email. If {$email} belongs to someone in Hub, we've sent a link to sign in. It works once, within ".SignInLink::EXPIRES_IN_MINUTES.' minutes.',
        );
    }
}
