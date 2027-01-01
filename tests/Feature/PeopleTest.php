<?php

use App\Enums\Role;
use App\Models\Label;
use App\Models\LoginToken;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use App\Notifications\SignInLink;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;

test('a new person is a member by default', function () {
    $user = User::create(['name' => 'Ada', 'email' => 'ada@example.com']);

    expect($user->role)->toBe(Role::Member)
        ->and($user->fresh()->role)->toBe(Role::Member);
});

test('a role is stored as its value and read back as the enum', function () {
    $user = User::factory()->admin()->create();

    $this->assertDatabaseHas('users', ['id' => $user->id, 'role' => 'admin']);
    expect($user->fresh()->role)->toBe(Role::Admin)
        ->and(User::factory()->member()->create()->fresh()->role)->toBe(Role::Member);
});

test('email addresses are kept trimmed and lower-case', function () {
    $user = User::factory()->create(['email' => '  Ada@Example.COM ']);

    expect($user->fresh()->email)->toBe('ada@example.com');
});

test('people have no password', function () {
    expect(Schema::hasColumn('users', 'password'))->toBeFalse()
        ->and(Schema::hasColumn('users', 'role'))->toBeTrue();
});

test('no password signs anyone in', function (string $password) {
    $user = User::factory()->create();

    expect(Auth::attempt(['email' => $user->email, 'password' => $password]))->toBeFalse();

    $this->assertGuest();
})->with(['', 'password']);

test('a person who has never signed in can ask for a link', function () {
    Notification::fake();
    $user = User::factory()->create(['email' => 'ada@example.com']);

    expect(LoginToken::count())->toBe(0);

    $this->post('/login', ['email' => 'ada@example.com']);

    Notification::assertSentToTimes($user, SignInLink::class, 1);
    expect($user->loginTokens()->count())->toBe(1);
});

test('the seeder makes the configured admin and the test person', function () {
    config(['hub.admin.name' => 'Ada Admin', 'hub.admin.email' => 'Ada@Example.com']);

    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(User::count())->toBe(2);

    $admin = User::where('email', 'ada@example.com')->sole();
    expect($admin->name)->toBe('Ada Admin')
        ->and($admin->role)->toBe(Role::Admin);

    expect(User::where('email', 'test@example.com')->sole()->role)->toBe(Role::Admin);
});

test('the seeder names the admin from their address when no name is set', function () {
    config(['hub.admin.name' => null, 'hub.admin.email' => 'ada@example.com']);

    $this->seed(DatabaseSeeder::class);

    expect(User::where('email', 'ada@example.com')->sole()->name)->toBe('ada');
});

test('the seeder skips the admin when no email is set', function () {
    config(['hub.admin.name' => 'Ada Admin', 'hub.admin.email' => null]);

    $this->seed(DatabaseSeeder::class);

    expect(User::pluck('email')->all())->toBe(['test@example.com']);
});

test('in production the seeder makes only the configured admin, with the projects, labels and programs', function () {
    config(['hub.admin.name' => 'Ada Admin', 'hub.admin.email' => 'ada@example.com']);
    $environment = app()->environment();
    app()->instance('env', 'production');

    try {
        // As on the server: $this->seed() gives no --force, so in production it would stop to ask.
        expect(Artisan::call('db:seed', ['--force' => true]))->toBe(0);
    } finally {
        app()->instance('env', $environment);
    }

    expect(User::pluck('email')->all())->toBe(['ada@example.com'])
        ->and(Project::count())->toBeGreaterThan(0)
        ->and(Label::count())->toBeGreaterThan(0)
        ->and(Program::count())->toBeGreaterThan(0);
});
