<?php

use App\Actions\SignIn\SendSignInLink;
use App\Enums\Role;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueLink;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use App\Notifications\SignInLink;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Laravel\Passport\ClientRepository;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->shed = Project::factory()->create(['key' => 'SHED', 'name' => 'Shed']);
    $this->token = mcpToken();
    $this->program = Program::query()->sole();
    $this->person = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);
    config(['hub.admin.email' => 'ada@example.com']);

    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $this->tokenOf = fn (User $person): string => $person->createToken('Laptop', ['mcp:use'])->accessToken;

    $this->create = fn (array $arguments = [], ?string $token = null): array => toolData($token ?? $this->token, 'create_issue', ['project' => 'HUB', 'title' => 'The kettle leaks', ...$arguments]);
    $this->refused = fn (array $arguments = [], ?string $token = null): string => toolError($token ?? $this->token, 'create_issue', ['project' => 'HUB', 'title' => 'The kettle leaks', ...$arguments]);
    $this->issues = fn (int $count, ?Project $project = null) => Issue::factory()->inProject($project ?? $this->project)->count($count)
        ->create(['reporter_id' => $this->person->id, 'actor_id' => $this->person->id]);
    $this->rae = ['reporter_email' => 'rae@example.com', 'reporter_name' => 'Rae Reporter'];

    // Everything a call could have made.
    $this->everything = fn (): array => [
        User::query()->orderBy('id')->get()->map->getAttributes()->all(),
        Issue::query()->orderBy('id')->get()->map->getAttributes()->all(),
        Project::query()->orderBy('id')->pluck('last_issue_number', 'key')->all(),
        DB::table('issue_label')->count(),
        IssueLink::query()->count(),
        IssueChange::query()->count(),
        IssueStatusChange::query()->count(),
        DescriptionVersion::query()->count(),
    ];

    // Do something once, just after the first query that matches.
    $this->justAfter = function (string $pattern, Closure $do): void {
        $done = false;
        DB::listen(function (QueryExecuted $query) use (&$done, $pattern, $do): void {
            if (! $done && preg_match($pattern, $query->sql) === 1) {
                $done = true;
                $do($query);
            }
        });
    };
});

const LOOKS_FOR_ADDRESS = '/^select \* from "users" where "email" = \? limit 1 for share$/';
const CHECKS_ADDRESS = '/^select exists\(select \* from "users" where "email"/';

describe('what it makes', function () {
    test('an issue with everything, as whoever connected', function () {
        [$kitchen, $blocked, $blocker] = ($this->issues)(3)->all();
        $related = ($this->issues)(1, $this->shed)->sole();
        $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round', 'status' => 'planned']);
        Label::factory()->inGroup(LabelGroup::factory()->pickOne()->create(['name' => 'Type']))->create(['name' => 'Bug']);
        Label::factory()->create(['name' => 'agent-ready']);
        $summary = fn (Issue $issue): array => [
            'id' => $issue->identifier(),
            'title' => $issue->title,
            'status' => 'Triage',
            'status_type' => 'triage',
            'url' => url("/issues/{$issue->identifier()}"),
        ];

        $result = askHubTool($this->token, 'create_issue', [
            'project' => ' hub ',
            'title' => '  The kettle leaks ',
            'description' => "It drips.\r\n",
            'status' => 'Todo',
            'priority' => 'High',
            'labels' => ['bug', 'agent-ready', 'Bug'],
            'initiative' => $initiative->id,
            'parent' => 'hub-1',
            'links' => ['blocks' => ['HUB-2'], 'blocked_by' => ['HUB-3'], 'related' => ['shed-01']],
            'reporter_email' => 'rae@example.com',
            'reporter_name' => 'Rae Reporter',
            'key' => 'report-7',
        ])->assertOk()->json('result');

        expect($result['isError'])->toBeFalse()
            ->and($result['content'][0]['text'])->toBe('Created HUB-4: The kettle leaks. Reporter: Rae Reporter, who was added to Hub.')
            ->and($result['structuredContent'])->toBe([
                'id' => 'HUB-4',
                'title' => 'The kettle leaks',
                'url' => url('/issues/HUB-4'),
                'status' => 'Todo',
                'status_type' => 'unstarted',
                'priority' => 'High',
                'labels' => [['name' => 'agent-ready', 'group' => null], ['name' => 'Bug', 'group' => 'Type']],
                'initiative' => ['id' => $initiative->id, 'name' => 'Tea round', 'status' => 'Planned', 'url' => url("/initiatives/{$initiative->id}")],
                'parent' => $summary($kitchen),
                'links' => [
                    'related' => [$summary($related)],
                    'blocks' => [$summary($blocked)],
                    'blocked_by' => [$summary($blocker)],
                    'duplicate_of' => [],
                    'duplicated_by' => [],
                ],
                'branch' => 'feature/hub-4-the-kettle-leaks',
                'reporter' => ['name' => 'Rae Reporter'],
                'created' => true,
                'person_added' => true,
            ]);

        $shown = toolData($this->token, 'get_issue', ['id' => 'HUB-4']);
        $same = array_diff_key($result['structuredContent'], ['created' => true, 'person_added' => true]);
        expect(array_intersect_key($shown, $same))->toEqual($same)
            ->and($shown['description'])->toBe('It drips.')
            ->and($shown['created_by'])->toBe(['type' => 'program', 'name' => 'Factory']);

        $issue = Issue::query()->where(['project_id' => $this->project->id, 'number' => 4])->sole();
        $links = IssueLink::query()->get();
        $made = [$issue, $issue->statusChanges()->sole(), $issue->descriptionVersions()->sole(), ...$links, ...IssueChange::query()->get()];
        expect($links)->toHaveCount(3)
            ->and($made)->toHaveCount(12);

        foreach ($made as $record) {
            expect($record->actor->is($this->program))->toBeTrue();
        }
    });

    test('a project and a title are enough, for an issue in Triage', function () {
        $result = askHubTool($this->token, 'create_issue', ['project' => 'HUB', 'title' => 'The kettle leaks'])->assertOk()->json('result');

        expect($result['content'][0]['text'])->toBe('Created HUB-1: The kettle leaks. Reporter: Ada Member.')
            ->and($result['structuredContent'])->toMatchArray([
                'status' => 'Triage',
                'priority' => 'No priority',
                'labels' => [],
                'initiative' => null,
                'parent' => null,
                'created' => true,
                'person_added' => false,
            ])
            ->and(Issue::query()->sole()->creation_key)->toBeNull();
    });

    test('each kind of link lands the right way round, seen from both issues', function (string $kind, string $fromOther) {
        ($this->issues)(1);
        $links = fn (array $issue): array => array_map(fn (array $issues): array => array_column($issues, 'id'), array_filter($issue['links']));

        $made = ($this->create)(['links' => [$kind => ['HUB-1']]]);

        expect($links($made))->toBe([$kind => ['HUB-1']])
            ->and($links(toolData($this->token, 'get_issue', ['id' => 'HUB-2'])))->toBe([$kind => ['HUB-1']])
            ->and($links(toolData($this->token, 'get_issue', ['id' => 'HUB-1'])))->toBe([$fromOther => ['HUB-2']]);
    })->with([['blocks', 'blocked_by'], ['blocked_by', 'blocks'], ['related', 'related']]);
});

describe('the reporter', function () {
    test('a new address makes a member who can sign in, and is found again in any case', function () {
        $first = ($this->create)(['reporter_email' => ' Rae@Example.com ', 'reporter_name' => " Rae\0 Reporter "]);
        $again = ($this->create)(['reporter_email' => "\tRAE@example.COM", 'reporter_name' => 'Someone Else']);
        $rae = User::query()->where('email', 'rae@example.com')->sole();

        expect($first['person_added'])->toBeTrue()
            ->and($again['person_added'])->toBeFalse()
            ->and($again['reporter'])->toBe(['name' => 'Rae Reporter'])
            ->and($rae->only(['name', 'role']))->toBe(['name' => 'Rae Reporter', 'role' => Role::Member])
            ->and(Issue::query()->pluck('reporter_id')->all())->toBe([$rae->id, $rae->id])
            ->and(User::query()->count())->toBe(2);

        Notification::fake();
        app(SendSignInLink::class)->handle('rae@example.com');
        Notification::assertSentTo($rae, SignInLink::class);
    });

    test("an admin's app can add a person", function () {
        $admin = User::factory()->admin()->create(['email' => 'max@example.com']);

        expect(($this->create)($this->rae, ($this->tokenOf)($admin))['person_added'])->toBeTrue()
            ->and(User::query()->where('email', 'rae@example.com')->sole()->role)->toBe(Role::Member)
            ->and(Issue::query()->sole()->actor->is($admin))->toBeTrue();
    });

    test("a member's app can't, but can name anyone already in Hub", function () {
        $token = ($this->tokenOf)($this->person);
        $before = ($this->everything)();

        expect(($this->refused)($this->rae, $token))
            ->toBe('Nobody in Hub has that address, and only an admin can add people. Ask an admin to add them first. Nothing was changed.')
            ->and(($this->everything)())->toBe($before);

        User::factory()->create(['name' => 'Rae Reporter', 'email' => 'rae@example.com']);
        expect(($this->create)(['reporter_email' => 'rae@example.com'], $token)['reporter'])->toBe(['name' => 'Rae Reporter']);
    });

    test('an admin made a member after connecting, or during the call, can add nobody', function (bool $during) {
        $admin = User::factory()->admin()->create();
        $token = ($this->tokenOf)($admin);
        $demote = fn () => DB::table('users')->where('id', $admin->id)->update(['role' => 'member']);
        $during ? ($this->justAfter)(LOOKS_FOR_ADDRESS, $demote) : $demote();

        expect(($this->refused)($this->rae, $token))->toStartWith('Nobody in Hub has that address, and only an admin can add people.')
            ->and(User::query()->where('email', 'rae@example.com')->exists())->toBeFalse()
            ->and(Issue::query()->count())->toBe(0);
    })->with(['after connecting' => [false], 'during the call' => [true]]);

    test('an address taken during the call is found, and nobody is added twice', function (string $when) {
        ($this->justAfter)($when, fn () => User::factory()->create(['name' => 'Rae First', 'email' => 'rae@example.com']));

        $made = ($this->create)($this->rae);

        expect($made['reporter'])->toBe(['name' => 'Rae First'])
            ->and($made['person_added'])->toBeFalse()
            ->and(User::query()->where('email', 'rae@example.com')->count())->toBe(1)
            ->and(Issue::query()->sole()->reporter->name)->toBe('Rae First');
    })->with([
        'before it is checked' => [LOOKS_FOR_ADDRESS],
        'between the check and the insert' => [CHECKS_ADDRESS],
    ]);

    test('an address taken and given up again during the call is refused', function () {
        ($this->justAfter)(CHECKS_ADDRESS, function (): void {
            $other = User::factory()->create(['email' => 'rae@example.com']);
            Event::listen(TransactionRolledBack::class, fn () => $other->newQuery()->whereKey($other->id)->delete());
        });

        expect(($this->refused)($this->rae))->toBe('That address has just changed in Hub. Send the same call again. Nothing was changed.')
            ->and(Issue::query()->count())->toBe(0);
    });

    test("without one it's the person connected, even with another in the settings", function () {
        $max = User::factory()->create(['name' => 'Max Member']);

        expect(($this->create)([], ($this->tokenOf)($max))['reporter'])->toBe(['name' => 'Max Member']);
    });

    test("for a program it's whoever has the configured address, admin or not", function (string $role) {
        User::factory()->create(['name' => 'Max', 'email' => 'max@example.com', 'role' => $role]);
        config(['hub.admin.email' => ' MAX@Example.com ']);

        expect(($this->create)()['reporter'])->toBe(['name' => 'Max']);
    })->with(['admin', 'member']);

    test('a program with no default reporter is told to give one, and nobody is added', function (?string $setting) {
        config(['hub.admin.name' => 'Someone', 'hub.admin.email' => $setting]);
        $before = ($this->everything)();

        expect(($this->refused)())->toBe('Hub has no default reporter for programs. Give reporter_email. Nothing was changed.')
            ->and(($this->everything)())->toBe($before);
    })->with(['not set' => [null], 'empty' => [''], 'matching nobody' => ['nobody@example.com']]);

    test('someone new needs a name that is a name, and an address that is one', function (array $reporter, string $message) {
        $before = ($this->everything)();

        expect(($this->refused)($reporter))->toBe("{$message} Nothing was changed.")
            ->and(($this->everything)())->toBe($before);
    })->with([
        'no name' => [['reporter_email' => 'rae@example.com'], 'Nobody in Hub has that address. Give a name too, to add them.'],
        'a blank name' => [['reporter_email' => 'rae@example.com', 'reporter_name' => " \0"], 'Nobody in Hub has that address. Give a name too, to add them.'],
        'an address as the name' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'rae@example.com'], "Give the person's name, not an address."],
        'not an address' => [['reporter_email' => 'rae', 'reporter_name' => 'Rae'], "reporter_email isn't a whole email address. Check it and send the call again."],
    ]);
});

test('a refused call leaves nothing behind, and the next issue takes the number', function (array $refused, string $message) {
    ($this->issues)(2);
    toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'add_links' => ['blocks' => ['HUB-2']]]);
    $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
    Label::factory()->inGroup($type)->create(['name' => 'Bug']);
    Label::factory()->inGroup($type)->create(['name' => 'Feature']);
    Label::factory()->retired()->create(['name' => 'old']);
    Initiative::factory()->inProject($this->shed)->create(['id' => 7, 'name' => 'Elsewhere']);
    $before = ($this->everything)();

    expect(($this->refused)([...$this->rae, 'labels' => ['Bug'], 'links' => ['related' => ['HUB-1']], ...$refused]))->toBe("{$message} Nothing was changed.")
        ->and(($this->everything)())->toBe($before)
        ->and(($this->create)($this->rae))->toMatchArray(['id' => 'HUB-3', 'person_added' => true]);
})->with([
    'a retired label' => [['labels' => ['Bug', 'old']], "old is retired and can't be added."],
    'two pick-one labels' => [['labels' => ['Feature', 'Bug']], 'An issue can have only one Type label: Bug and Feature.'],
    "another project's initiative" => [['initiative' => 7], 'Elsewhere is in another project.'],
    'a blank title' => [['title' => ' '], 'The title field is required.'],
    'a title too long' => [['title' => str_repeat('a', 256)], 'The title field must not be greater than 255 characters.'],
    'links that go straight back' => [['links' => ['blocks' => ['HUB-1'], 'blocked_by' => ['HUB-1']]], "These links go round in a loop: this issue can't both block HUB-1 and be blocked by it, directly or through other issues."],
    'links to both ends of a chain' => [['links' => ['blocks' => ['HUB-1'], 'blocked_by' => ['HUB-2']]], "These links go round in a loop: this issue can't both block HUB-2 and be blocked by it, directly or through other issues."],
]);

describe('the key', function () {
    test('the same call again gives the issue back as it is now, and makes or adds nothing', function () {
        ($this->create)(['key' => 'report-7', 'priority' => 'High', ...$this->rae]);
        toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'status' => 'Done']);
        $before = ($this->everything)();

        $result = askHubTool($this->token, 'create_issue', [
            'project' => 'HUB', 'title' => ' The kettle leaks ', 'key' => 'report-7', 'priority' => 'Low',
            'reporter_email' => 'new@example.com', 'reporter_name' => 'New',
        ])->assertOk()->json('result');

        expect($result['content'][0]['text'])->toBe('HUB-1 was already made with this key, so nothing was made or changed.')
            ->and($result['structuredContent'])->toMatchArray([
                'id' => 'HUB-1', 'status' => 'Done', 'priority' => 'High', 'reporter' => ['name' => 'Rae Reporter'], 'created' => false, 'person_added' => false,
            ])
            ->and(($this->everything)())->toBe($before);
    });

    test('the first title and the current one both count, and one in between does not', function () {
        ($this->create)(['key' => 'report-7']);
        toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'title' => 'The kettle drips']);
        toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'title' => 'Fix the kettle']);

        expect(($this->create)(['key' => 'report-7'])['id'])->toBe('HUB-1')
            ->and(($this->create)(['key' => 'report-7', 'title' => 'Fix the kettle'])['created'])->toBeFalse()
            ->and(($this->refused)(['key' => 'report-7', 'title' => 'The kettle drips']))->toStartWith('That key has already made HUB-1.')
            ->and(Issue::query()->count())->toBe(1);
    });

    test('for another title or project it is refused', function (array $other) {
        ($this->create)(['key' => 'report-7']);
        $before = ($this->everything)();

        expect(($this->refused)(['key' => 'report-7', ...$this->rae, ...$other]))
            ->toBe("That key has already made HUB-1. If this is the same issue, it's there already. If not, give another key. Nothing was changed.")
            ->and(($this->everything)())->toBe($before);
    })->with([
        'another title' => [['title' => 'The tap drips']],
        'another project' => [['project' => 'SHED']],
    ]);

    test('keys are exact, and no key makes an issue each time', function () {
        foreach (['report-7', 'Report-7', 'report-7 ', null, null] as $key) {
            expect(($this->create)(['key' => $key])['created'])->toBeTrue();
        }

        expect(Issue::query()->count())->toBe(5);
    });

    test('a person and a program with the same id never share one', function () {
        $sameId = User::factory()->create(['id' => $this->program->id + 1000]);
        $program = Program::factory()->create(['id' => $sameId->id]);

        expect(($this->create)(['key' => 'report-7'], ($this->tokenOf)($sameId))['created'])->toBeTrue()
            ->and(($this->create)(['key' => 'report-7'], mcpToken($program))['created'])->toBeTrue()
            ->and(($this->create)(['key' => 'report-7'])['created'])->toBeTrue();
    });

    /**
     * Tests have one connection, so the other call's issue goes when this one is rolled back. It's put in again then, as if
     * it had been there all along.
     */
    test('one used in another project during the call is refused, and a person just added is gone', function (int $look) {
        ($this->issues)(1);
        $looks = 0;
        $key = null;
        $makeOther = function () use (&$key): void {
            if ($key !== null) {
                ($this->issues)(1, $this->shed)->sole()->forceFill(['creation_key' => $key])->save();
            }
        };
        DB::listen(function (QueryExecuted $query) use (&$looks, &$key, $look, $makeOther): void {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, '"creation_key" = ?') && ++$looks === $look) {
                $key = $query->bindings[0];
                $makeOther();
            }
        });
        Event::listen(TransactionRolledBack::class, $makeOther);

        expect(($this->refused)(['key' => 'report-7', 'links' => ['blocks' => ['HUB-1']], ...$this->rae]))->toStartWith('That key has already made SHED-1.')
            ->and($looks)->toBeGreaterThanOrEqual($look)
            ->and(User::query()->where('email', 'rae@example.com')->exists())->toBeFalse()
            ->and(IssueLink::query()->count())->toBe(0)
            ->and(Issue::query()->count())->toBe(2)
            ->and($this->project->refresh()->last_issue_number)->toBe(1);
    })->with(['after the first look' => [1], 'before the lock' => [2], 'just before it is saved' => [3]]);
});

describe('addresses', function () {
    test('no reply or refusal holds one', function (array $arguments, bool $takenMeanwhile = false) {
        if ($takenMeanwhile) {
            ($this->justAfter)(CHECKS_ADDRESS, fn () => User::factory()->create(['name' => 'Rae First', 'email' => 'rae@example.com']));
        }

        foreach ([$this->token, ($this->tokenOf)($this->person)] as $token) {
            expect(askHubTool($token, 'create_issue', ['project' => 'HUB', 'title' => 'The kettle leaks', ...$arguments])->assertOk()->getContent())
                ->not->toContain('@')->not->toContain('example.com');
        }
    })->with([
        'new' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'Rae']],
        'existing' => [['reporter_email' => 'ada@example.com']],
        'taken during the call' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'Rae'], true],
        'malformed' => [['reporter_email' => 'rae@@example.com', 'reporter_name' => 'Rae']],
        'too long' => [['reporter_email' => str_repeat('a', 250).'@example.com', 'reporter_name' => 'Rae']],
        'in a list' => [['reporter_email' => ['rae@example.com'], 'reporter_name' => 'Rae']],
        'as the name' => [['reporter_email' => 'rae@example.com', 'reporter_name' => 'rae@example.com']],
        'as the name, with no address' => [['reporter_name' => 'rae@example.com']],
        'none given' => [[]],
    ]);

    test('a database error logs none, nor the name, even in its trace, and the reply says nothing of itself', function (string $failing, array $email) {
        config(['app.debug' => false]);
        $logged = [];
        Event::listen(function (MessageLogged $message) use (&$logged): void {
            $logged[] = $message->message.' '.($message->context['exception'] ?? '');
        });
        $rename = fn (string $column) => Schema::table('users', fn (Blueprint $table) => $table->renameColumn($column, 'renamed'));
        $failing === 'select * from "users"' ? $rename('email') : ($this->justAfter)(CHECKS_ADDRESS, fn () => $rename('role'));

        // With this off, a trace shows the first 15 characters of each argument. PHP's production settings turn it on.
        $ignoresArguments = ini_set('zend.exception_ignore_args', '0');

        try {
            $said = ($this->refused)(['reporter_email' => $email[0], 'reporter_name' => 'Rae Reporter']);
        } finally {
            ini_set('zend.exception_ignore_args', (string) $ignoresArguments);
        }

        expect($said)->toBe('An internal server error occurred.')
            ->and($logged)->toHaveCount(1)
            ->and($logged[0])->toContain("SQL: {$failing}", 'FindOrAddPerson->handle(Object(App\\Models\\Program), ')
            ->and(str_contains($logged[0], mb_substr($email[0], 0, 15)))->toBeFalse('The log has the address.')
            ->and(str_contains($logged[0], 'Rae Reporter'))->toBeFalse('The log has the name.');
    })->with([
        'looking for the address' => ['select * from "users"'],
        'adding the person' => ['insert into "users"'],
    ])->with([
        // In lists, as this test is in the trace too.
        'an address a trace would show whole' => [['rae@example.com']],
        'a longer one' => [['rae.the.reporter@example.com']],
    ]);
});

/**
 * The tests have one connection, so what the locks do can't be shown, only that they're asked for, and in what order.
 */
test('the project is locked first, then every issue together, then people', function () {
    [$parent, $blocked, $blocker] = ($this->issues)(3)->all();
    $token = ($this->tokenOf)(User::factory()->admin()->create());
    $asked = [];
    $issueLocks = [];
    DB::listen(function (QueryExecuted $query) use (&$asked, &$issueLocks): void {
        if (preg_match('/from "(projects|issues|users)".* for (?:update|share)$/', $query->sql, $lock) === 1) {
            $asked[] = $lock[1];
            $lock[1] === 'issues' && $issueLocks[] = $query->sql;
        } elseif (str_starts_with($query->sql, 'insert into "issues"')) {
            $asked[] = 'insert';
        }
    });

    ($this->create)(['parent' => 'HUB-1', 'links' => ['blocks' => ['HUB-2'], 'blocked_by' => ['HUB-3']], 'key' => 'report-7', ...$this->rae], $token);

    expect(array_values(array_unique($asked)))->toBe(['projects', 'issues', 'users', 'insert'])
        ->and($issueLocks[0])->toContain("in ({$parent->id}, {$blocked->id}, {$blocker->id})", 'order by "id" asc for update');
});
