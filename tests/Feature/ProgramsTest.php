<?php

use App\Actions\Programs\CreateProgram;
use App\Actions\Programs\CreateProgramToken;
use App\Actions\Programs\RevokeProgramToken;
use App\Models\Concerns\HasActor;
use App\Models\Program;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Token;

test('creating a program stores its trimmed name', function () {
    $program = app(CreateProgram::class)->handle('  Factory  ');

    expect($program->name)->toBe('Factory');
    $this->assertDatabaseHas('programs', ['name' => 'Factory']);
});

test('a program needs a name that is short enough and not taken, in any case', function (string $name) {
    Program::factory()->create(['name' => 'Factory']);

    expect(refusal(fn () => app(CreateProgram::class)->handle($name)))->toHaveKey('name');
    $this->assertDatabaseCount('programs', 1);
})->with([
    'empty' => '',
    'only spaces' => '   ',
    'too long' => str_repeat('a', 256),
    'taken' => 'Factory',
    'taken in another case' => ' factory ',
]);

test('a token needs a name of up to 60 characters', function (string $name) {
    $program = Program::factory()->create();

    expect(refusal(fn () => app(CreateProgramToken::class)->handle($program, $name)))->toHaveKey('name');
    expect(Token::count())->toBe(0);
})->with(['empty' => '', 'only spaces' => '  ', 'too long' => str_repeat('a', 61)]);

test("a token's name can't be one the program already has a live token under, but a revoked one's can", function () {
    $program = Program::factory()->create(['name' => 'Factory']);
    app(CreateProgramToken::class)->handle($program, 'Runner');

    expect(refusal(fn () => app(CreateProgramToken::class)->handle($program, ' Runner ')))
        ->toBe(['name' => ['Factory already has a token called Runner.']]);

    app(RevokeProgramToken::class)->handle($program, 'Runner');
    app(CreateProgramToken::class)->handle($program, 'Runner');

    expect($program->tokens()->where('name', 'Runner')->count())->toBe(2)
        ->and(app(RevokeProgramToken::class)->live($program)->pluck('name')->all())->toBe(['Runner']);
});

test('two programs can each have a token with the same name', function () {
    [$first, $second] = Program::factory()->count(2)->create();

    app(CreateProgramToken::class)->handle($first, 'Runner');
    app(CreateProgramToken::class)->handle($second, 'Runner');

    expect(Token::where('name', 'Runner')->count())->toBe(2);
});

test("a program's token is made by the programs' client, and carries every scope", function () {
    $program = Program::factory()->create();

    app(CreateProgramToken::class)->handle($program, 'Runner');
    app(CreateProgramToken::class)->handle($program, 'Second runner');

    $tokens = $program->tokens()->get();

    expect($tokens)->toHaveCount(2)
        ->and($tokens->pluck('client.provider')->unique()->all())->toBe(['programs'])
        ->and($tokens->first()?->scopes)->toBe(['*'])
        ->and(app(ClientRepository::class)->personalAccessClient('programs')->name)->toBe('Hub programs');
});

test('revoking needs a name the program has a live token under', function () {
    $program = Program::factory()->create(['name' => 'Factory']);

    expect(refusal(fn () => app(RevokeProgramToken::class)->handle($program, 'Runner')))
        ->toBe(['name' => ['Factory has no live token called Runner.']]);

    app(CreateProgramToken::class)->handle($program, 'Runner');
    app(RevokeProgramToken::class)->handle($program, 'Runner');

    expect(refusal(fn () => app(RevokeProgramToken::class)->handle($program, 'Runner')))->toHaveKey('name');
});

test("revoking never touches another program's token or a person's", function () {
    [$program, $other] = Program::factory()->count(2)->create();
    app(CreateProgramToken::class)->handle($program, 'Runner');
    app(CreateProgramToken::class)->handle($other, 'Runner');

    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $person = User::factory()->create(['id' => $program->id, 'email' => 'person@example.com']);
    $person->createToken('Runner');

    $revoked = app(RevokeProgramToken::class)->handle($program, 'Runner');

    expect($revoked->user_id)->toBe($program->id)
        ->and($revoked->fresh()?->revoked)->toBeTrue()
        ->and(Token::where('revoked', true)->count())->toBe(1)
        ->and(app(RevokeProgramToken::class)->live($other)->pluck('name')->all())->toBe(['Runner'])
        ->and($person->tokens()->where('revoked', false)->count())->toBe(1);
});

test("a token from an older programs' client still blocks its name, and can still be revoked by it", function () {
    $program = Program::factory()->create(['name' => 'Factory']);
    app(ClientRepository::class)->createPersonalAccessGrantClient('Old Hub programs', 'programs');
    $older = $program->createToken('Runner', ['*'])->getToken();
    $this->travel(1)->minute();
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub programs', 'programs');

    expect($older)->toBeInstanceOf(Token::class)
        ->and(app(ClientRepository::class)->personalAccessClient('programs')->getKey())->not->toBe($older?->client_id)
        ->and(app(RevokeProgramToken::class)->live($program)->pluck('name')->all())->toBe(['Runner'])
        ->and(refusal(fn () => app(CreateProgramToken::class)->handle($program, 'Runner')))
        ->toBe(['name' => ['Factory already has a token called Runner.']]);

    $revoked = app(RevokeProgramToken::class)->handle($program, 'Runner');

    expect($revoked->id)->toBe($older?->id)
        ->and($revoked->fresh()?->revoked)->toBeTrue()
        ->and(app(RevokeProgramToken::class)->live($program))->toBeEmpty();
});

test('program:create makes a program, and fails with the reason', function () {
    $this->artisan('program:create', ['name' => 'Factory'])
        ->expectsOutputToContain('Created Factory')
        ->assertSuccessful();

    $this->artisan('program:create', ['name' => 'factory'])
        ->expectsOutputToContain("There's already a program called factory.")
        ->assertFailed();

    expect(Program::pluck('name')->all())->toBe(['Factory']);
});

test('program:token prints a token for a program found by name in any case, and fails with the reason', function () {
    $program = Program::factory()->create(['name' => 'Factory']);

    $this->artisan('program:token', ['program' => 'factory', 'name' => 'Mac mini runner'])
        ->expectsOutputToContain("It won't be shown again")
        ->assertSuccessful();

    $this->artisan('program:token', ['program' => 'Nobody', 'name' => 'Runner'])
        ->expectsOutputToContain("There's no program called Nobody.")
        ->assertFailed();

    $this->artisan('program:token', ['program' => 'Factory', 'name' => 'Mac mini runner'])
        ->expectsOutputToContain('Factory already has a token called Mac mini runner.')
        ->assertFailed();

    $this->artisan('program:token', ['program' => 'Factory', 'name' => str_repeat('a', 61)])
        ->expectsOutputToContain('up to 60 characters')
        ->assertFailed();

    expect($program->tokens()->count())->toBe(1);
});

test('program:revoke revokes a token by name, and fails with the reason', function () {
    $program = Program::factory()->create(['name' => 'Factory']);
    app(CreateProgramToken::class)->handle($program, 'Runner');

    $this->artisan('program:revoke', ['program' => 'Nobody', 'name' => 'Runner'])
        ->expectsOutputToContain("There's no program called Nobody.")
        ->assertFailed();

    $this->artisan('program:revoke', ['program' => 'Factory', 'name' => 'Other'])
        ->expectsOutputToContain('Factory has no live token called Other.')
        ->assertFailed();

    $this->artisan('program:revoke', ['program' => 'Factory', 'name' => 'Runner'])
        ->expectsOutputToContain("Revoked Factory's token Runner.")
        ->assertSuccessful();

    expect(app(RevokeProgramToken::class)->live($program))->toBeEmpty();
});

test('an actor is stored as a user or a program', function () {
    expect((new User)->getMorphClass())->toBe('user')
        ->and((new Program)->getMorphClass())->toBe('program')
        ->and(User::factory()->make(['name' => 'Test User'])->actorName())->toBe('Test User')
        ->and(Program::factory()->make(['name' => 'Factory'])->actorName())->toBe('Factory');
});

test('a model using HasActor stores and loads a person or a program as its actor', function () {
    Schema::create('changes', function (Blueprint $table) {
        $table->id();
        $table->morphs('actor');
        $table->timestamps();
    });

    $change = new class extends Model
    {
        use HasActor;

        protected $table = 'changes';
    };

    $person = User::factory()->create(['email' => 'actor@example.com']);
    $program = Program::factory()->create(['id' => $person->id]);

    $byPerson = $change->newInstance()->setActor($person);
    $byPerson->save();
    $byProgram = $change->newInstance()->setActor($program);
    $byProgram->save();

    $rows = DB::table('changes')->orderBy('id')->get(['actor_type', 'actor_id']);

    expect($rows->pluck('actor_type')->all())->toBe(['user', 'program'])
        ->and($rows->pluck('actor_id')->all())->toBe([$person->id, $program->id])
        ->and($change->newQuery()->find($byPerson->id)?->actor)->toBeInstanceOf(User::class)
        ->and($change->newQuery()->find($byPerson->id)?->actor?->is($person))->toBeTrue()
        ->and($change->newQuery()->find($byProgram->id)?->actor)->toBeInstanceOf(Program::class)
        ->and($change->newQuery()->find($byProgram->id)?->actor?->is($program))->toBeTrue();
});

test('the seeder makes the three programs, with no tokens, and running it twice adds none', function () {
    $this->seed(DatabaseSeeder::class);
    $this->seed(DatabaseSeeder::class);

    expect(Program::orderBy('name')->pluck('name')->all())->toBe(['Caitlin', 'Capture processor', 'Factory'])
        ->and(Token::count())->toBe(0);
});
