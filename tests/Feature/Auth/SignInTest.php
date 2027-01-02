<?php

use App\Models\LoginToken;
use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

function signInStatusFor(string $email): string
{
    return "Check your email. If {$email} belongs to someone in Hub, we've sent a link to sign in. It works once, within 15 minutes.";
}

test('the sign-in page is a plain form that QA can post', function () {
    $response = $this->get('/login');

    $response->assertOk()
        ->assertSee('Sign in to Hub')
        ->assertSee('name="_token" value="', escape: false)
        ->assertSee('name="email"', escape: false)
        ->assertSee('Email me a sign-in link')
        ->assertDontSee('type="password"', escape: false)
        ->assertDontSee('name="password"', escape: false)
        ->assertDontSee('remember', escape: false);
});

test('a known email is sent one sign-in link, and only its hash is stored', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $response = $this->post('/login', ['email' => 'ada@example.com']);

    $response->assertRedirect('/login')
        ->assertSessionHas('status', signInStatusFor('ada@example.com'));

    Notification::assertSentToTimes($user, SignInLink::class, 1);
    Notification::assertCount(1);

    $notification = Notification::sent($user, SignInLink::class)->first();
    $plainToken = Str::afterLast($notification->url, '/');

    expect(LoginToken::count())->toBe(1);

    $loginToken = LoginToken::first();
    expect($loginToken->user_id)->toBe($user->id)
        ->and($loginToken->token)->not->toBe($plainToken)
        ->and($loginToken->token)->toBe(hash('sha256', $plainToken))
        ->and($loginToken->used_at)->toBeNull();
});

test('an unknown email gets the same answer and is sent nothing', function () {
    Notification::fake();
    User::factory()->create(['email' => 'ada@example.com']);

    $known = $this->post('/login', ['email' => 'ada@example.com']);
    $this->flushSession();
    $unknown = $this->post('/login', ['email' => 'nobody@example.com']);

    $unknown->assertRedirect('/login')
        ->assertSessionHas('status', signInStatusFor('nobody@example.com'));

    expect($unknown->headers->get('Location'))->toBe($known->headers->get('Location'));

    Notification::assertCount(1);
    expect(LoginToken::count())->toBe(1);
});

test('an unknown email alone sends nothing and stores no link', function () {
    Notification::fake();

    $this->post('/login', ['email' => 'nobody@example.com'])
        ->assertRedirect('/login')
        ->assertSessionHas('status', signInStatusFor('nobody@example.com'));

    Notification::assertNothingSent();
    expect(LoginToken::count())->toBe(0);
});

test('case and spaces in the email do not matter', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'test@example.com']);

    $this->post('/login', ['email' => ' Test@Example.COM '])->assertRedirect('/login');

    Notification::assertSentToTimes($user, SignInLink::class, 1);
});

test('an email address is required', function () {
    $this->post('/login', [])
        ->assertSessionHasErrors('email');

    $this->post('/login', ['email' => ''])
        ->assertSessionHasErrors('email');
});

test('an email address must be valid', function () {
    $this->post('/login', ['email' => 'not an email'])
        ->assertSessionHasErrors('email');
});

test('an email sent as a list gets a validation error, not a server error', function () {
    Notification::fake();

    $this->post('/login', ['email' => ['ada@example.com']])
        ->assertRedirect()
        ->assertSessionHasErrors('email');

    Notification::assertNothingSent();
});

test('the link in the email is built from APP_URL, not the request host', function () {
    Notification::fake();
    config(['app.url' => 'http://127.0.0.1:8127']);
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $this->post('http://hub.other/login', ['email' => 'ada@example.com'])->assertRedirect();

    $notification = Notification::sent($user, SignInLink::class)->first();
    $mail = $notification->toMail($user);
    $html = (string) $mail->render();

    expect($mail->subject)->toBe('Sign in to Hub')
        ->and($mail->actionText)->toBe('Sign in')
        ->and($mail->actionUrl)->toStartWith('http://127.0.0.1:8127/login/');

    preg_match_all('~http://127\.0\.0\.1:8127/[^\s"\'<>()\[\]]*~', $html, $matches);

    expect($matches[0])->not->toBeEmpty();

    foreach ($matches[0] as $match) {
        expect($match)->toBe($mail->actionUrl);
    }

    expect($html)->not->toContain('hub.other');
});

test('a signed-in person is sent away from the sign-in page', function () {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/login')->assertRedirect('/');
});

test('a database error while asking for a link logs neither the address nor the name, even in its trace', function (string $table, string $column, string $failing, array $email) {
    config(['app.debug' => false]);
    User::factory()->create(['name' => 'Rae Reporter', 'email' => $email[0]]);
    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->renameColumn($column, 'renamed'));

    $logged = loggedWithArguments(fn () => $this->post('/login', ['email' => $email[0]])->assertStatus(500));

    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain("SQL: {$failing}", 'SignInController->store(Object(Illuminate\\Http\\Request), ')
        ->and(str_contains($logged[0], mb_substr($email[0], 0, 15)))->toBeFalse('The log has the address.')
        ->and(str_contains($logged[0], 'Rae Reporter'))->toBeFalse('The log has the name.');
})->with([
    'looking for the person' => ['users', 'email', 'select * from "users" where "email"'],
    'saving the link' => ['login_tokens', 'updated_at', 'insert into "login_tokens"'],
])->with([
    // In lists, as this test is in the trace too.
    'an address a trace would show whole' => [['rae@example.com']],
    'a longer one' => [['rae.the.reporter@example.com']],
]);

test('asking too often for the same email sends nothing more', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ada@example.com']);

    foreach (range(1, 5) as $attempt) {
        $this->post('/login', ['email' => 'ada@example.com'])->assertSessionHasNoErrors();
    }

    $this->post('/login', ['email' => 'ada@example.com'])
        ->assertRedirect('/login')
        ->assertSessionHasErrors(['email' => 'Too many sign-in requests. Try again in a minute.']);

    Notification::assertSentToTimes($user, SignInLink::class, 5);
});
