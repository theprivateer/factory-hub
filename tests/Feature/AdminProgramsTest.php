<?php

use App\Actions\Programs\CreateProgram;
use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Enums\Role;
use App\Models\Program;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Token;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    Route::middleware('token-auth')->get('/test-api/whoami', fn (): array => []);
    $this->admin = User::factory()->admin()->create();
    $this->program = Program::factory()->create(['name' => 'Factory']);
    $this->actingAs($this->admin);
});

function programsSection(): Testable
{
    return Livewire::test('admin-programs');
}

/**
 * The status a call with a token gets, as a fresh request would.
 */
function statusWithToken(string $token): int
{
    Auth::forgetGuards();

    return test()->withToken($token)->getJson('/test-api/whoami')->status();
}

/**
 * The id of a program's live token with this name.
 */
function liveTokenId(Program $program, string $name): string
{
    return app(RevokeProgramToken::class)->live($program)->sole('name', $name)->getKey();
}

describe('programs', function () {
    test('one is added with a trimmed name, and listed by name with no tokens', function () {
        $page = programsSection()->call('openProgram')->assertDispatched('modal-show')
            ->set('name', "  Capture\0 processor ")->call('addProgram')
            ->assertHasNoErrors()->assertDispatched('modal-close')->assertSet('box', null);

        expectToast($page, 'Capture processor added.');
        expect(shownTexts($page, 'h3'))->toBe(['Capture processor', 'Factory']);
        $page->assertSee("No tokens, so it can't connect.");
    });

    test('a name is refused by its field, and stays', function (string $name, string $message) {
        programsSection()->call('openProgram')->set('name', $name)->call('addProgram')
            ->assertHasErrors('name')->assertSee($message)->assertSet('name', $name)
            ->assertJs("document.getElementById('program-name')?.focus()")->assertNotDispatched('modal-close');

        expect(Program::query()->count())->toBe(1);
    })->with([
        'none' => [" \0", 'The name field is required.'],
        'too long' => [str_repeat('a', 256), 'must not be greater than 255 characters'],
        'taken, in another case' => ['FACTORY', "There's already a program called FACTORY."],
    ]);

    test('a name taken since it was checked is refused by the database, with the same message', function () {
        $taken = false;
        DB::listen(function (QueryExecuted $query) use (&$taken): void {
            if (! $taken && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'programs')) {
                $taken = true;
                Program::factory()->create(['name' => 'Runner']);
            }
        });

        expect(refusal(fn () => app(CreateProgram::class)->handle('Runner')))
            ->toBe(['name' => ["There's already a program called Runner."]])
            ->and(Program::query()->where('name', 'Runner')->count())->toBe(1);
    });

    test('the second press of a double click adds nothing else', function () {
        programsSection()->call('openProgram')->set('name', 'Runner')->call('addProgram')->call('addProgram')
            ->assertHasNoErrors()->assertNotDispatched('toast-show');

        expect(Program::query()->count())->toBe(2);
    });

    test('there may be none', function () {
        $this->program->delete();

        programsSection()->assertSee('No programs yet.');
    });
});

describe('the list of tokens', function () {
    test('live ones are listed by name, with when each was last used and when it runs out', function () {
        $this->travelTo('2026-12-18 09:00:00');
        foreach (['Runner', 'Backup', 'Revoked', 'Run out'] as $name) {
            app(CreateProgramToken::class)->handle($this->program, $name);
        }
        app(RevokeProgramToken::class)->handle($this->program, 'Revoked');
        Token::query()->where('name', 'Run out')->update(['expires_at' => now()]);
        Token::query()->where('name', 'Runner')->update(['last_used_at' => now()->subHours(3)]);

        $rows = shownTexts(programsSection(), '[data-flux-row]');

        expect($rows)->toHaveCount(2)
            ->and($rows[0])->toContain('Backup', 'Never', '1 year from now')
            ->and($rows[1])->toContain('Runner', '3 hours ago', '1 year from now');
    });

    test("only the program's own are listed under it", function () {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
        $person = User::factory()->create(['id' => $this->program->id + 5000]);
        $other = Program::factory()->create(['id' => $person->id, 'name' => 'Zed']);
        $person->createToken("The person's");
        app(CreateProgramToken::class)->handle($other, 'The other');

        $page = programsSection()->assertDontSee("The person's");

        expect(shownTexts($page, "#program-{$this->program->id} [data-flux-row]"))->toBe([])
            ->and(shownTexts($page, "#program-{$other->id} [data-flux-row]"))->toHaveCount(1);
    });

    test('more programs take no more queries', function () {
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            programsSection();

            return count(DB::getQueryLog());
        };
        app(CreateProgramToken::class)->handle($this->program, 'Runner');
        $before = $count();
        Program::factory()->count(3)->create()->each(fn (Program $program) => app(CreateProgramToken::class)->handle($program, 'Runner'));

        expect($count())->toBe($before);
    });
});

describe('making a token', function () {
    test('the token is in the answer, and nowhere else then or later', function () {
        $logged = [];
        Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
            $logged[] = json_encode([$message->message, $message->context]);
        });

        $page = programsSection()->call('openToken', $this->program->id)->set('tokenName', ' Mac mini runner ')->call('createToken');
        $effects = $page->effects;
        $token = $effects['returns'][0];

        expect($token)->toBeString()->and(statusWithToken($token))->toBe(200);
        $this->actingAs($this->admin);

        // With HTML in the answer, Livewire would write the token into the page's `wire:effects`.
        expect($effects)->not->toHaveKey('html')
            ->and(json_encode(array_diff_key($effects, ['returns' => true])))->not->toContain($token)
            ->and(json_encode($page->snapshot))->not->toContain($token)
            ->and(json_encode($page->instance()->all()))->not->toContain($token)
            ->and(json_encode(session()->all()))->not->toContain($token);
        $page->assertNotDispatched('toast-show')->assertSet('tokenName', '')->assertSet('tokenMade', true);

        $page->call('$refresh')->assertSee('Mac mini runner')->assertSee('The token has been made');
        expect(json_encode([$page->effects, $page->snapshot]))->not->toContain($token)
            ->and($page->html())->not->toContain($token)
            ->and($this->get('/admin')->assertOk()->getContent())->not->toContain($token)
            ->and(json_encode(session()->all()))->not->toContain($token)
            ->and(implode($logged))->not->toContain($token)
            ->and(json_encode(DB::table('oauth_access_tokens')->get()))->not->toContain($token);
    });

    test('the place the token is put in is empty, and left alone by updates', function () {
        $page = programsSection()->call('openToken', $this->program->id);

        expect(shownTexts($page, '[data-token] code'))->toBe([''])
            ->and(issueDocument($page)->querySelector('[data-token]')->hasAttribute('wire:ignore'))->toBeTrue()
            ->and(issueDocument($page)->querySelector('[data-token]')->hasAttribute('hidden'))->toBeTrue();
    });

    test('a refusal is shown by the field, with no token', function (string $name, string $message) {
        app(CreateProgramToken::class)->handle($this->program, 'Runner');

        $page = programsSection()->call('openToken', $this->program->id)->set('tokenName', $name)->call('createToken')
            ->assertHasErrors('tokenName')->assertSee($message)->assertSet('tokenName', $name)->assertSet('tokenMade', false)
            ->assertJs("document.getElementById('token-name')?.focus()");

        expect($page->effects['returns'])->toBe([null])
            ->and(Token::query()->count())->toBe(1);
    })->with([
        'no name' => [" \0", 'Give the token a name'],
        'a name taken' => ['Runner', 'Factory already has a token called Runner.'],
    ]);

    test('the second press of a double click makes nothing else', function () {
        $page = programsSection()->call('openToken', $this->program->id)->set('tokenName', 'Runner')->call('createToken')
            ->set('tokenName', 'Another')->call('createToken');

        expect($page->effects['returns'])->toBe([null])
            ->and(Token::query()->count())->toBe(1);
    });

    test('opening the box again starts afresh', function () {
        $page = programsSection()->call('openToken', $this->program->id)->set('tokenName', 'Runner')->call('createToken');
        $first = $page->get('opened');

        $page->call('openToken', $this->program->id)->assertSet('tokenMade', false)->assertSet('tokenName', '')
            ->assertSet('opened', $first + 1)->assertSee('Create a token for Factory')->assertDontSee('The token has been made');
    });

    test('a token that fails to be made leaves no row', function () {
        Event::listen(AccessTokenCreated::class, fn () => throw new RuntimeException('It failed.'));

        expect(fn () => app(CreateProgramToken::class)->handle($this->program, 'Runner'))->toThrow(RuntimeException::class, 'It failed.')
            ->and(Token::query()->count())->toBe(0);
    });

    /**
     * The tests have one connection, so what the lock does can't be shown, only that it's asked for.
     */
    test('the program is locked before its tokens are looked at', function () {
        DB::enableQueryLog();
        app(CreateProgramToken::class)->handle($this->program, 'Runner');

        expect(DB::getQueryLog()[0]['query'])->toStartWith('select * from "programs"')->toEndWith('for update');
    });
});

describe('revoking a token', function () {
    test('it stops working at once, and the others keep working', function () {
        $revoked = app(CreateProgramToken::class)->handle($this->program, 'Old');
        $kept = app(CreateProgramToken::class)->handle($this->program, 'New');
        expect(statusWithToken($revoked))->toBe(200);
        $this->actingAs($this->admin);

        $page = programsSection()->call('revokeToken', $this->program->id, liveTokenId($this->program, 'Old'))
            ->assertJs("document.getElementById('add-token-{$this->program->id}')?.focus()");

        expectToast($page, 'Token Old revoked.');
        expect(shownTexts($page, '[data-flux-row]'))->toHaveCount(1)
            ->and(statusWithToken($revoked))->toBe(401)
            ->and(statusWithToken($kept))->toBe(200);
    });

    test('a page that is out of date leaves a newer token with the same name alone', function () {
        app(CreateProgramToken::class)->handle($this->program, 'Runner');
        $old = liveTokenId($this->program, 'Runner');
        $page = programsSection();
        app(RevokeProgramToken::class)->handle($this->program, 'Runner');
        $newer = app(CreateProgramToken::class)->handle($this->program, 'Runner');

        expectToast($page->call('revokeToken', $this->program->id, $old), 'That token has already been revoked or has run out.');

        expect(statusWithToken($newer))->toBe(200);
    });

    test("another program's token and a person's are left alone", function () {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
        $other = Program::factory()->create();
        app(CreateProgramToken::class)->handle($other, 'Runner');
        $person = User::query()->find($this->program->id) ?? User::factory()->create(['id' => $this->program->id]);
        $person->createToken('Laptop');

        foreach (Token::query()->pluck('id') as $id) {
            programsSection()->call('revokeToken', $this->program->id, $id)->assertOk();
        }

        expect(Token::query()->count())->toBe(2)
            ->and(Token::query()->where('revoked', true)->count())->toBe(0);
    });

    test("each button names the program as well as the token, since two programs' tokens can share a name", function () {
        $other = Program::factory()->create(['name' => 'Backup']);
        app(CreateProgramToken::class)->handle($this->program, 'Runner');
        app(CreateProgramToken::class)->handle($other, 'Runner');

        $labels = array_map(
            fn ($button): string => $button->getAttribute('aria-label'),
            iterator_to_array(issueDocument(programsSection())->querySelectorAll('[wire\:click^="revokeToken"]'), false),
        );

        expect($labels)->toBe(["Revoke Backup's token Runner", "Revoke Factory's token Runner"]);
    });

    test('a name in the question is escaped', function () {
        app(CreateProgramToken::class)->handle($this->program, '"><script>alert(1)</script>');

        programsSection()->assertDontSee('<script>alert(1)</script>', escape: false);
    });
});

describe('what the browser can send', function () {
    test('a member, and an admin made one with the page open, are refused everything', function () {
        app(CreateProgramToken::class)->handle($this->program, 'Runner');
        $id = liveTokenId($this->program, 'Runner');
        $page = programsSection();
        $box = programsSection()->call('openToken', $this->program->id)->set('tokenName', 'Another');
        $adding = programsSection()->call('openProgram')->set('name', 'Another');
        $this->admin->forceFill(['role' => Role::Member])->save();
        $this->actingAs($this->admin->fresh());

        Livewire::test('admin-programs')->assertForbidden();

        foreach ([['openProgram'], ['openToken', $this->program->id], ['revokeToken', $this->program->id, $id], ['$refresh']] as $call) {
            (clone $page)->call(...$call)->assertForbidden();
        }

        $box->call('createToken')->assertForbidden();
        $adding->call('addProgram')->assertForbidden();

        expect(Program::query()->count())->toBe(1)
            ->and(Token::query()->where('revoked', false)->count())->toBe(1);
    });

    test('arguments that are not one of the choices change nothing', function (mixed $value) {
        app(CreateProgramToken::class)->handle($this->program, 'Runner');

        programsSection()->call('openToken', $value)->assertOk()->assertSet('box', null)
            ->call('revokeToken', $value, liveTokenId($this->program, 'Runner'))->assertOk()
            ->call('revokeToken', $this->program->id, $value)->assertOk()
            ->set('tokenName', 'Another')->call('createToken')->assertOk()
            ->set('name', 'Another')->call('addProgram')->assertOk();

        expect(Program::query()->count())->toBe(1)
            ->and(Token::query()->where('revoked', false)->count())->toBe(1);
    })->with([
        'nothing' => [null],
        'an array' => [['id' => 1]],
        'text' => ["runner\0"],
        'a fraction' => [1.5],
        'true' => [true],
        'one there is not' => [999_999],
        'more than the database holds' => ['99999999999999999999'],
    ]);

    test('wrong types and keys for what is typed are cleaned away', function (array $updates) {
        programsSection()->call('openProgram')->update(updates: $updates)->assertOk()
            ->assertSet('name', '')->assertSet('tokenName', '')->call('addProgram')->assertHasErrors('name');
    })->with([
        'arrays' => [['name' => ['a'], 'tokenName' => [['b']]]],
        'null' => [['name' => null, 'tokenName' => null]],
        'a key below each' => [['name.0' => 'a', 'tokenName.x.y' => 'b']],
    ]);

    test('the rest of the state is locked', function (string $property, mixed $value) {
        expect(fn () => programsSection()->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
    })->with([['box', 'token'], ['opened', 1], ['programId', 1], ['tokenMade', true]]);
});
