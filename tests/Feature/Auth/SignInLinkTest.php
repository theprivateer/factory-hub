<?php

use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;

const SIGN_IN_LINK_ERROR = 'That sign-in link has expired or has already been used. Ask for a new one below.';

/**
 * Ask for a sign-in link for the person, and give back the URL that was emailed to them.
 */
function emailedSignInLink(User $user): string
{
    Notification::fake();

    test()->post('/login', ['email' => $user->email]);

    return Notification::sent($user, SignInLink::class)->last()->url;
}

test('a link signs its person in once', function () {
    $user = User::factory()->create();
    $url = emailedSignInLink($user);

    $this->get($url)->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
    expect(LoginToken::first()->used_at)->not->toBeNull();

    Auth::forgetGuards();
    $this->flushSession();

    $this->get($url)
        ->assertRedirect('/login')
        ->assertSessionHas('error', SIGN_IN_LINK_ERROR);

    $this->assertGuest();
});

test('a sign-in is remembered', function () {
    $user = User::factory()->create(['remember_token' => null]);
    $url = emailedSignInLink($user);

    $response = $this->get($url);

    $response->assertCookie(Auth::guard()->getRecallerName());
    expect($user->fresh()->remember_token)->not->toBeNull();
});

test('a link still works after 14 minutes', function () {
    $user = User::factory()->create();
    $url = emailedSignInLink($user);

    $this->travel(14)->minutes();

    $this->get($url)->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

test('a link expires after 15 minutes', function () {
    $user = User::factory()->create();
    $url = emailedSignInLink($user);

    $this->travel(16)->minutes();

    $this->get($url)
        ->assertRedirect('/login')
        ->assertSessionHas('error', SIGN_IN_LINK_ERROR);
    $this->assertGuest();
    expect(LoginToken::first()->used_at)->toBeNull();
});

test('a made-up token signs nobody in', function () {
    User::factory()->create();

    $this->get('/login/'.str_repeat('a', 64))
        ->assertRedirect('/login')
        ->assertSessionHas('error', SIGN_IN_LINK_ERROR);

    $this->assertGuest();
});

test('asking again leaves the earlier link working until it expires', function () {
    $user = User::factory()->create();
    $first = emailedSignInLink($user);
    emailedSignInLink($user);

    $this->get($first)->assertRedirect('/');
    $this->assertAuthenticatedAs($user);
});

test('a link signs in its own person even when someone else is signed in', function () {
    $someoneElse = User::factory()->create();
    $user = User::factory()->create();
    $url = emailedSignInLink($user);

    $this->actingAs($someoneElse)->get($url)->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

test('signing out makes the visitor a guest and ends remembered sign-ins', function () {
    $user = User::factory()->create(['remember_token' => 'remembered-token']);

    $this->actingAs($user)->post('/logout')->assertRedirect('/login');

    $this->assertGuest();
    expect($user->fresh()->remember_token)->not->toBe('remembered-token');
});
