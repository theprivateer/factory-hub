<?php

use App\Actions\SignIn\RecordSignIn;
use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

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

/**
 * Sign the person in with an emailed link, and give back what their browser would keep in the remember cookie.
 */
function rememberCookie(User $user): string
{
    $response = test()->get(emailedSignInLink($user));

    return $response->getCookie(Auth::guard()->getRecallerName())->getValue();
}

/**
 * Leave the session behind, as happens after two idle hours, so that only a cookie can sign anyone in.
 */
function loseSession(): void
{
    Auth::forgetGuards();
    test()->flushSession();
    Cookie::flushQueuedCookies();

    expect(session()->has(Auth::guard()->getName()))->toBeFalse();
    Auth::forgetGuards();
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

test('someone whose session has gone comes back through the remember cookie', function () {
    config(['session.lifetime' => 120]);
    $this->travelTo(Carbon::parse('2026-12-18 09:00:00'));
    $user = User::factory()->create();
    $cookie = rememberCookie($user);
    $sessionId = session()->getId();
    loseSession();

    // The browser still sends its session cookie, but three hours on that session has expired.
    $this->travelTo(Carbon::parse('2026-12-18 12:00:00'));
    $this->withCookie(session()->getName(), $sessionId)
        ->withCookie(Auth::guard()->getRecallerName(), $cookie)
        ->get('/triage')
        ->assertOk();

    $this->assertAuthenticatedAs($user);
    expect(session()->getId())->not->toBe($sessionId)
        ->and($user->fresh()->last_signed_in_at->toDateTimeString())->toBe('2026-12-18 12:00:00');

    // The session holds them now, so another page isn't another sign-in.
    $this->travelTo(Carbon::parse('2026-12-18 13:00:00'));
    Auth::forgetGuards();
    $this->withCookie(session()->getName(), session()->getId())->get('/initiatives')->assertOk();

    expect($user->fresh()->last_signed_in_at->toDateTimeString())->toBe('2026-12-18 12:00:00');
});

test('a remember cookie from before people had an empty password still works', function () {
    $user = User::factory()->create(['remember_token' => Str::random(60)]);
    // What Laravel put in the cookie when getAuthPassword() gave null.
    $cookie = implode('|', [$user->id, $user->remember_token, Auth::guard()->hashPasswordForCookie(null)]);

    $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get('/triage')->assertOk();

    $this->assertAuthenticatedAs($user);
});

test('a remember cookie with the wrong token signs nobody in', function () {
    $user = User::factory()->create();
    [$id, $token, $hash] = explode('|', rememberCookie($user));
    loseSession();
    $wrongToken = strrev($token);
    expect($wrongToken)->not->toBe($token);

    $this->withCookie(Auth::guard()->getRecallerName(), implode('|', [$id, $wrongToken, $hash]))
        ->get('/triage')
        ->assertRedirect('/login');

    $this->assertGuest();
});

test('a remember cookie for someone who has been removed signs nobody in', function () {
    $user = User::factory()->create();
    $cookie = rememberCookie($user);
    loseSession();
    $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get('/triage')->assertOk();

    $user->delete();
    loseSession();

    $this->get('/triage')->assertRedirect('/login');
    $this->assertGuest();
});

test('signing out ends the remember cookie in other browsers', function () {
    $user = User::factory()->create();
    $otherBrowser = rememberCookie($user);
    loseSession();

    $this->actingAs($user)->post('/logout')->assertRedirect('/login');
    loseSession();

    $this->withCookie(Auth::guard()->getRecallerName(), $otherBrowser)->get('/triage')->assertRedirect('/login');
    $this->assertGuest();
});

test('the sign-in page sends a remembered person on to Hub', function () {
    $user = User::factory()->create();
    $cookie = rememberCookie($user);
    loseSession();

    $this->withCookie(Auth::guard()->getRecallerName(), $cookie)->get('/login')->assertRedirect('/');

    $this->assertAuthenticatedAs($user);
});

test('signing in is recorded, but opening a page is not, and the person is otherwise left as they were', function () {
    $this->travelTo(Carbon::parse('2026-12-18 09:00:00'));
    $user = User::factory()->create();
    $someoneElse = User::factory()->create();
    $url = emailedSignInLink($user);
    expect($user->fresh()->last_signed_in_at)->toBeNull();

    $this->travelTo(Carbon::parse('2026-12-18 09:05:00'));
    $this->get($url)->assertRedirect('/');
    // Remembering the sign-in saves the person first, so that's when they were last changed.
    $changedAt = $user->fresh()->updated_at;

    $this->travelTo(Carbon::parse('2026-12-18 10:00:00'));
    Auth::forgetGuards();
    $this->get('/triage')->assertOk();

    expect($user->fresh()->last_signed_in_at->toDateTimeString())->toBe('2026-12-18 09:05:00')
        ->and($user->fresh()->updated_at->equalTo($changedAt))->toBeTrue()
        ->and($someoneElse->fresh()->last_signed_in_at)->toBeNull();
});

test('recording a sign-in leaves when the person was last changed', function () {
    $this->travelTo(Carbon::parse('2026-12-18 09:00:00'));
    $user = User::factory()->create();

    $this->travelTo(Carbon::parse('2026-12-18 10:00:00'));
    app(RecordSignIn::class)->handle($user);

    expect($user->fresh())
        ->last_signed_in_at->toDateTimeString()->toBe('2026-12-18 10:00:00')
        ->updated_at->toDateTimeString()->toBe('2026-12-18 09:00:00');
});

test('people who had signed in before it was recorded get the last link they used', function () {
    $migration = require database_path('migrations/2026_12_29_000000_add_last_signed_in_at_to_users_table.php');
    $migration->down();
    [$often, $asked, $never] = User::factory()->count(3)->create();
    $use = fn (User $user, string $token, ?string $usedAt) => $user->loginTokens()
        ->create(['token' => $token, 'expires_at' => now()])->forceFill(['used_at' => $usedAt])->save();
    $use($often, 'second', '2026-12-20 08:00:00');
    $use($often, 'first', '2026-12-18 08:00:00');
    $use($often, 'unused', null);
    $use($asked, 'asked', null);

    $migration->up();

    expect($often->fresh()->last_signed_in_at->toDateTimeString())->toBe('2026-12-20 08:00:00')
        ->and($asked->fresh()->last_signed_in_at)->toBeNull()
        ->and($never->fresh()->last_signed_in_at)->toBeNull();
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
