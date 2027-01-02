<?php

use App\Actions\People\AddPerson;
use App\Actions\People\RemovePerson;
use App\Actions\People\UpdatePerson;
use App\Actions\SignIn\SendSignInLink;
use App\Enums\IssueStatus;
use App\Enums\Role;
use App\Models\Comment;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueLink;
use App\Models\IssueStatusChange;
use App\Models\LoginToken;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
    $this->member = User::factory()->create(['name' => 'Max Member', 'email' => 'max@example.com']);
    $this->actingAs($this->admin);
});

function peopleSection(): Testable
{
    return Livewire::test('admin-people');
}

/**
 * The link emailed to an address that asks for one, or null when nothing is sent.
 */
function linkSentTo(string $email): ?string
{
    Notification::fake();
    app(SendSignInLink::class)->handle($email);
    $person = User::query()->where('email', $email)->first();

    return $person === null ? null : Notification::sent($person, SignInLink::class)->last()?->url;
}

/**
 * The queries on people that take a lock, while something runs.
 *
 * @return list<string>
 */
function peopleLockedBy(Closure $action): array
{
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (preg_match('/from "users".* for (update|share)$/', $query->sql) === 1) {
            $locks[] = $query->sql;
        }
    });
    $action();

    return $locks;
}

describe('the list', function () {
    test('people are listed by name, with their role and when they last signed in', function () {
        $this->travelTo('2026-12-18 09:00:00');
        $this->member->forceFill(['last_signed_in_at' => now()->subHours(3)])->save();

        $rows = shownTexts(peopleSection(), '[data-flux-row]');

        expect($rows)->toHaveCount(2)
            ->and($rows[0])->toContain('Ada Admin (you)', 'ada@example.com', 'Admin', 'Never')
            ->and($rows[1])->toContain('Max Member', 'max@example.com', 'Member', '3 hours ago')
            ->and($rows[1])->not->toContain('(you)', 'Never');
    });

    test("a person's name is escaped, in the list and in the question", function () {
        $this->member->update(['name' => '"><script>alert(1)</script>']);

        $page = peopleSection()->assertDontSee('<script>alert(1)</script>', escape: false);

        expect(issueDocument($page)->getElementById("remove-person-{$this->member->id}")->getAttribute('wire:confirm'))
            ->toStartWith('Remove "><script>alert(1)</script> from Hub?');
    });
});

describe('adding', function () {
    test('a person is added with a trimmed name and a lower-case address, and can then sign in', function () {
        $page = peopleSection()->call('openAdd')->assertDispatched('modal-show')
            ->set('name', "  Rae\0 Reporter ")->set('email', ' Rae@Example.com ')->call('chooseRole', 'admin')->call('save')
            ->assertHasNoErrors()->assertDispatched('modal-close')->assertDispatched('people-changed')->assertSet('boxOpen', false);

        expectToast($page, 'Rae Reporter added.');
        expect(User::query()->where('email', 'rae@example.com')->sole()->only(['name', 'role', 'last_signed_in_at']))
            ->toBe(['name' => 'Rae Reporter', 'role' => Role::Admin, 'last_signed_in_at' => null])
            ->and(shownTexts($page, '[data-flux-row]'))->toHaveCount(3)
            ->and(linkSentTo('rae@example.com'))->not->toBeNull();
    });

    test('the role box says what only an admin can do', function () {
        peopleSection()->call('openAdd')
            ->assertSee("Only an admin can open this page, or add people through an app they've connected. Everything else is the same for both.");
    });

    test('a new person is a member unless they are made an admin', function () {
        peopleSection()->call('openAdd')->set('name', 'Rae')->set('email', 'rae@example.com')->call('save')->assertHasNoErrors();

        expect(User::query()->where('email', 'rae@example.com')->sole()->role)->toBe(Role::Member);
    });

    test('what is refused is shown by its field, with the focus on the first, and what was typed stays', function (string $name, string $email, string $field, string $message) {
        peopleSection()->call('openAdd')->set('name', $name)->set('email', $email)->call('save')
            ->assertHasErrors($field)->assertSee($message)->assertJs("document.getElementById('person-{$field}')?.focus()")
            ->assertSet('name', $name)->assertSet('email', $email)->assertSet('boxOpen', true)->assertNotDispatched('modal-close');

        expect(User::query()->count())->toBe(2);
    })->with([
        'no name' => [" \0", 'rae@example.com', 'name', 'The name field is required.'],
        'a name too long' => [str_repeat('a', 256), 'rae@example.com', 'name', 'must not be greater than 255 characters'],
        'no address' => ['Rae', ' ', 'email', 'The email field is required.'],
        'not an address' => ['Rae', 'rae', 'email', 'must be a valid email address'],
        'an address too long' => ['Rae', str_repeat('a', 250).'@example.com', 'email', 'must be a valid email address'],
        'an address taken, in another case' => ['Rae', 'MAX@example.com', 'email', 'Someone in Hub already has the address max@example.com.'],
    ]);

    test('the second press of a double click adds nobody else, and says nothing', function () {
        $page = peopleSection()->call('openAdd')->set('name', 'Rae')->set('email', 'rae@example.com')->call('save')->call('save');

        $page->assertHasNoErrors()->assertNotDispatched('toast-show');
        expect(User::query()->count())->toBe(3);
    });

    test('an address taken since it was checked is refused by the database, with the same message', function () {
        $taken = false;
        DB::listen(function (QueryExecuted $query) use (&$taken): void {
            if (! $taken && str_starts_with($query->sql, 'select exists') && str_contains($query->sql, '"users"')) {
                $taken = true;
                User::factory()->create(['email' => 'rae@example.com']);
            }
        });

        expect(refusal(fn () => app(AddPerson::class)->handle('Rae', 'rae@example.com', Role::Member)))
            ->toBe(['email' => ['Someone in Hub already has the address rae@example.com.']])
            ->and(User::query()->where('email', 'rae@example.com')->count())->toBe(1);
    });
});

describe('changing', function () {
    test("the box opens with the person's details, and saves them", function () {
        $page = peopleSection()->call('openEdit', $this->member->id)
            ->assertSet('name', 'Max Member')->assertSet('email', 'max@example.com')->assertSet('role', Role::Member)
            ->set('name', 'Maxine Member')->set('email', 'Maxine@example.com')->call('chooseRole', 'admin')->call('save')
            ->assertHasNoErrors()->assertDispatched('modal-close')->assertDispatched('people-changed');

        expectToast($page, 'Maxine Member saved.');
        expect($this->member->fresh()->only(['name', 'email', 'role']))
            ->toBe(['name' => 'Maxine Member', 'email' => 'maxine@example.com', 'role' => Role::Admin])
            ->and(User::query()->count())->toBe(2);
    });

    test('opening the box again shows nothing from the last time', function () {
        peopleSection()->call('openEdit', $this->member->id)->set('name', '')->call('save')->assertHasErrors('name')
            ->call('openAdd')->assertHasNoErrors()
            ->assertSet('name', '')->assertSet('email', '')->assertSet('role', Role::Member)->assertSet('personId', null);
    });

    test("someone else's address is refused, and the person's own is not", function () {
        peopleSection()->call('openEdit', $this->member->id)->set('email', 'ADA@example.com')->call('save')
            ->assertHasErrors('email')->assertSee('Someone in Hub already has the address ada@example.com.')
            ->set('email', 'MAX@example.com')->call('save')->assertHasNoErrors();

        expect($this->member->fresh()->email)->toBe('max@example.com');
    });

    test('an address taken since it was checked is refused by the database, with the same message', function () {
        $taken = false;
        DB::listen(function (QueryExecuted $query) use (&$taken): void {
            if (! $taken && str_starts_with($query->sql, 'select exists') && str_contains($query->sql, '"users"')) {
                $taken = true;
                User::factory()->create(['email' => 'rae@example.com']);
            }
        });

        expect(refusal(fn () => app(UpdatePerson::class)->handle($this->admin, $this->member, 'Max', 'rae@example.com', Role::Member)))
            ->toBe(['email' => ['Someone in Hub already has the address rae@example.com.']])
            ->and($this->member->fresh()->only(['name', 'email']))->toBe(['name' => 'Max Member', 'email' => 'max@example.com']);
    });

    test('a database error logs neither the address nor the name, even in its trace', function (string $column, string $failing, array $email) {
        $page = peopleSection()->call('openEdit', $this->member->id)->set('name', 'Rae Reporter')->set('email', $email[0]);
        Schema::table('users', fn (Blueprint $table) => $table->renameColumn($column, 'renamed'));

        // Livewire's test helper throws the error instead of logging it, so it's reported here as a request would.
        $logged = loggedWithArguments(function () use ($page): void {
            try {
                $page->call('save');
            } catch (QueryException $exception) {
                report($exception);
            }
        });

        expect($logged)->toHaveCount(1)
            ->and($logged[0])->toContain("SQL: {$failing}", 'UpdatePerson->handle(Object(App\\Models\\User), Object(App\\Models\\User), ')
            ->and(str_contains($logged[0], mb_substr($email[0], 0, 15)))->toBeFalse('The log has the address.')
            ->and(str_contains($logged[0], 'Rae Reporter'))->toBeFalse('The log has the name.');
    })->with([
        'checking the address' => ['email', 'select exists(select * from "users" where "email"'],
        'saving the person' => ['updated_at', 'update "users" set'],
    ])->with([
        // In lists, as this test is in the trace too.
        'an address a trace would show whole' => [['rae@example.com']],
        'a longer one' => [['rae.the.reporter@example.com']],
    ]);

    test('a new address ends the links sent to the old one, which then gets nothing', function () {
        $this->member->loginTokens()->create(['token' => 'used', 'expires_at' => now()->addMinute()])->forceFill(['used_at' => now()])->save();
        $old = linkSentTo('max@example.com');
        $another = linkSentTo('ada@example.com');

        app(UpdatePerson::class)->handle($this->admin, $this->member, 'Max Member', 'new@example.com', Role::Member);

        Auth::logout();
        $this->get($old)->assertRedirect('/login');
        $this->assertGuest();
        expect(linkSentTo('max@example.com'))->toBeNull()
            ->and(LoginToken::query()->where('user_id', $this->member->id)->pluck('token')->all())->toBe(['used']);

        $this->get($another)->assertRedirect('/');
        $this->assertAuthenticatedAs($this->admin);
        $this->get(linkSentTo('new@example.com'))->assertRedirect('/');
        $this->assertAuthenticatedAs($this->member);
    });

    test('a new name or role leaves the links working', function () {
        $link = linkSentTo('max@example.com');

        app(UpdatePerson::class)->handle($this->admin, $this->member, 'Maxine', 'Max@example.com', Role::Admin);

        $this->get($link)->assertRedirect('/');
        $this->assertAuthenticatedAs($this->member);
    });

    test('nobody can change their own role, but they can change their name', function () {
        User::factory()->admin()->create();

        $page = peopleSection()->call('openEdit', $this->admin->id)->assertSee("You can't change your own role: another admin has to.");
        expect(issueDocument($page)->querySelector('dialog [wire\:click^="chooseRole"]'))->toBeNull();

        $page->set('name', 'Ada Lovelace')->call('chooseRole', 'member')->call('save')
            ->assertHasErrors('role')->assertJs("document.getElementById('person-role')?.focus()");
        expect($this->admin->fresh()->only(['name', 'role']))->toBe(['name' => 'Ada Admin', 'role' => Role::Admin]);

        $page->call('chooseRole', 'admin')->call('save')->assertHasNoErrors();
        expect($this->admin->fresh()->only(['name', 'role']))->toBe(['name' => 'Ada Lovelace', 'role' => Role::Admin]);
    });

    test('someone removed while their box was open is not brought back', function () {
        $page = peopleSection()->call('openEdit', $this->member->id)->set('name', 'Maxine');
        $this->member->delete();

        $page->call('save')->assertDispatched('modal-close')->assertSet('boxOpen', false)
            ->assertJs("setTimeout(() => document.getElementById('add-person')?.focus())");

        expectToast($page, "That person isn't in Hub any more.");
        expect(User::query()->count())->toBe(1)
            ->and(refusal(fn () => app(UpdatePerson::class)->handle($this->admin, $this->member, 'Maxine', 'max@example.com', Role::Member)))
            ->toBe(['person' => ["Max Member isn't in Hub any more."]]);
    });
});

describe('removing', function () {
    test('a person who has done nothing is removed, with their links and tokens', function () {
        linkSentTo('max@example.com');
        app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
        $token = $this->member->createToken('Laptop')->accessToken;
        Route::middleware('token-auth')->get('/test-api/whoami', fn (): array => []);
        $call = function () use ($token): int {
            Auth::forgetGuards();

            return $this->withToken($token)->getJson('/test-api/whoami')->status();
        };
        expect($call())->toBe(200);
        $this->actingAs($this->admin);

        $page = peopleSection()->call('remove', $this->member->id)
            ->assertDispatched('people-changed')->assertJs("document.getElementById('add-person')?.focus()")->assertDontSee('max@example.com');

        expectToast($page, 'Max Member removed.');
        expect($this->member->fresh())->toBeNull()
            ->and(LoginToken::query()->count())->toBe(0)
            ->and(DB::table('oauth_access_tokens')->where('revoked', false)->count())->toBe(0)
            ->and($call())->toBe(401);
    });

    test('a person who is signed in is signed out by being removed', function () {
        Auth::logout();
        $this->get(linkSentTo('max@example.com'))->assertRedirect('/');
        Auth::forgetGuards();
        $this->get('/triage')->assertOk();

        app(RemovePerson::class)->handle($this->admin, $this->member);

        Auth::forgetGuards();
        $this->get('/triage')->assertRedirect('/login');
    });

    test("a reporter can't be removed, whatever the status of their issues", function (IssueStatus $status) {
        Issue::factory()->withStatus($status)->create(['reporter_id' => $this->member->id]);

        $page = peopleSection()->call('remove', $this->member->id)->assertSee('max@example.com')->assertNotDispatched('people-changed');

        expectToast($page, "Max Member can't be removed, because they're the reporter of an issue.");
        expect($this->member->fresh())->not->toBeNull();
    })->with([IssueStatus::Triage, IssueStatus::Done, IssueStatus::Canceled]);

    test('the message counts the issues', function () {
        Issue::factory()->count(2)->create(['reporter_id' => $this->member->id]);

        expect(refusal(fn () => app(RemovePerson::class)->handle($this->admin, $this->member)))
            ->toBe(['person' => ["Max Member can't be removed, because they're the reporter of 2 issues."]]);
    });

    test('a person on the history of anything stays, and so do their tokens', function (string $model, array $values, bool $ofInitiative = false) {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
        $this->member->createToken('Laptop');
        [$issue, $other] = Issue::factory()->count(2)->create();
        $initiative = Initiative::factory()->create();
        $record = match ($model) {
            Issue::class => $issue,
            Initiative::class => $initiative,
            default => (new $model)->forceFill([
                ...$values,
                ...match (true) {
                    $model === Upload::class => [],
                    $model === InitiativeChange::class, $ofInitiative => ['initiative_id' => $initiative->id],
                    default => ['issue_id' => $issue->id],
                },
                ...($model === IssueLink::class ? ['related_issue_id' => $other->id] : []),
            ]),
        };
        $record->setActor($this->member)->save();

        expect(refusal(fn () => app(RemovePerson::class)->handle($this->admin, $this->member)))
            ->toBe(['person' => ["Max Member can't be removed, because the history of what's been done in Hub has their name on it."]])
            ->and($this->member->fresh())->not->toBeNull()
            ->and($this->member->tokens()->where('revoked', false)->count())->toBe(1);
    })->with([
        'an issue' => [Issue::class, []],
        'a status change' => [IssueStatusChange::class, ['to_status' => 'todo']],
        'a change' => [IssueChange::class, ['field' => 'title', 'new_value' => 'New']],
        'a link' => [IssueLink::class, ['type' => 'blocks']],
        'a comment' => [Comment::class, ['body' => 'Hello']],
        'a version of a description' => [DescriptionVersion::class, ['version' => 9]],
        'an initiative' => [Initiative::class, []],
        'a change to an initiative' => [InitiativeChange::class, ['field' => 'name', 'new_value' => 'New']],
        "a version of an initiative's description" => [DescriptionVersion::class, ['version' => 9], true],
        'an upload' => [Upload::class, ['name' => 'a.png', 'mime_type' => 'image/png', 'size' => 1, 'sha256' => str_repeat('a', 64), 'path' => 'uploads/a.png', 'expires_at' => '2026-12-29 09:00:00']],
    ]);

    test('every table with an actor is looked in', function () {
        $tables = collect(Schema::getTables(DB::connection()->getConfig('search_path')))->pluck('name')
            ->filter(fn (string $table): bool => Schema::hasColumn($table, 'actor_type'))->values()->all();

        expect($tables)->not->toBe([])
            ->and($tables)->toEqualCanonicalizing(array_map(fn (string $model): string => (new $model)->getTable(), User::MADE));
    });

    test('what a program with the same id made is not theirs', function () {
        Issue::factory()->by(Program::factory()->create(['id' => $this->member->id]))->create();

        app(RemovePerson::class)->handle($this->admin, $this->member);

        expect($this->member->fresh())->toBeNull();
    });

    test('nobody can remove themselves, even with another admin', function () {
        User::factory()->admin()->create();

        expectToast(peopleSection()->call('remove', $this->admin->id), "You can't remove yourself. Another admin has to.");
        expect($this->admin->fresh())->not->toBeNull();
    });

    test('one already removed needs no message', function () {
        $page = peopleSection();
        $this->member->delete();

        $page->call('remove', $this->member->id)->assertNotDispatched('toast-show')->assertDontSee('max@example.com')
            ->assertJs("document.getElementById('add-person')?.focus()");
        app(RemovePerson::class)->handle($this->admin, $this->member);

        expect(User::query()->count())->toBe(1);
    });
});

describe('two admins at once', function () {
    test('the second of two who demote each other is refused, so one is always left', function () {
        $other = User::factory()->admin()->create();
        // Loaded by the second admin's request before the first one's was saved.
        $stale = $this->admin->fresh();

        app(UpdatePerson::class)->handle($other, $this->admin, 'Ada Admin', 'ada@example.com', Role::Member);

        expect($stale->role)->toBe(Role::Admin)
            ->and(fn () => app(UpdatePerson::class)->handle($stale, $other, 'Other', 'other@example.com', Role::Member))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemovePerson::class)->handle($stale, $other))->toThrow(AuthorizationException::class)
            ->and($other->fresh()->role)->toBe(Role::Admin);
    });

    test('one who has been removed is refused', function () {
        $other = User::factory()->admin()->create();
        $stale = $this->admin->fresh();
        app(RemovePerson::class)->handle($other, $this->admin);

        expect(fn () => app(UpdatePerson::class)->handle($stale, $other, 'Other', 'other@example.com', Role::Member))->toThrow(AuthorizationException::class)
            ->and(fn () => app(RemovePerson::class)->handle($stale, $other))->toThrow(AuthorizationException::class);
    });

    /**
     * The tests have one connection, so what the locks do can't be shown, only that they're asked for.
     */
    test('the admins and the person are locked together, in id order', function (Closure $change) {
        expect(peopleLockedBy(fn () => $change($this->admin, $this->member)))
            ->toBe(['select * from "users" where ("role" = ? or "id" = ?) order by "id" asc for update']);
    })->with([
        'changing' => [fn (User $by, User $person) => app(UpdatePerson::class)->handle($by, $person, 'Max', 'max@example.com', Role::Member)],
        'removing' => [fn (User $by, User $person) => app(RemovePerson::class)->handle($by, $person)],
    ]);

    test('the person is locked while a link is made for them', function () {
        Notification::fake();

        expect(peopleLockedBy(fn () => app(SendSignInLink::class)->handle('max@example.com')))
            ->toBe(['select * from "users" where "email" = ? limit 1 for share']);
    });
});

describe('what the browser can send', function () {
    test('a member, and an admin made one with the page open, are refused everything', function () {
        $page = peopleSection();
        $this->admin->forceFill(['role' => Role::Member])->save();
        $this->actingAs($this->admin->fresh());

        Livewire::test('admin-people')->assertForbidden();

        foreach ([['openAdd'], ['openEdit', $this->member->id], ['chooseRole', 'admin'], ['save'], ['remove', $this->member->id], ['$refresh']] as $call) {
            // Each from the page as it was, since a refusal leaves nothing to carry on from.
            (clone $page)->call(...$call)->assertForbidden();
        }

        expect($this->member->fresh())->not->toBeNull();
    });

    test('a member saving in a box that is already open is refused', function () {
        $page = peopleSection()->call('openAdd')->set('name', 'Rae')->set('email', 'rae@example.com');
        $this->admin->forceFill(['role' => Role::Member])->save();
        $this->actingAs($this->admin->fresh());

        $page->call('save')->assertForbidden();

        expect(User::query()->count())->toBe(2);
    });

    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        $before = User::query()->orderBy('id')->get()->toArray();

        peopleSection()->call('openEdit', $value)->assertOk()->assertSet('boxOpen', false)
            ->call('remove', $value)->assertOk()
            ->call('openAdd')->call('chooseRole', $value)->assertOk()->assertSet('role', Role::Member);

        expect(User::query()->orderBy('id')->get()->toArray())->toBe($before);
    })->with([
        'nothing' => [null],
        'an array' => [['id' => 1]],
        'text' => ["admin\0"],
        'a fraction' => [1.5],
        'true' => [true],
        'a person there is not' => [999_999],
        'more than the database holds' => ['99999999999999999999'],
    ]);

    test('nothing happens to a box that is not open', function () {
        peopleSection()->set('name', 'Rae')->set('email', 'rae@example.com')
            ->call('chooseRole', 'admin')->assertSet('role', Role::Member)
            ->call('save')->assertHasNoErrors()->assertNotDispatched('toast-show');

        expect(User::query()->count())->toBe(2);
    });

    test('wrong types and keys for what is typed are cleaned away', function (array $updates) {
        peopleSection()->call('openAdd')->update(updates: $updates)->assertOk()
            ->assertSet('name', '')->assertSet('email', '')->call('save')->assertHasErrors(['name', 'email']);

        expect(User::query()->count())->toBe(2);
    })->with([
        'arrays' => [['name' => ['a'], 'email' => [['b']]]],
        'null' => [['name' => null, 'email' => null]],
        'numbers' => [['name' => 5, 'email' => true]],
        'a key below each' => [['name.0' => 'a', 'email.x.y' => 'b']],
    ]);

    test('the rest of the state is locked', function (string $property, mixed $value) {
        expect(fn () => peopleSection()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([['boxOpen', true], ['personId', 1], ['role', 'admin']]);
});
