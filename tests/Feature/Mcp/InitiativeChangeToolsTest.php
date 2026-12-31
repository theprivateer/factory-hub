<?php

use App\Actions\Initiatives\CreateInitiative;
use App\Enums\InitiativeField;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->travelTo('2026-12-30 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->token = mcpToken();

    // At version 1.
    $this->create = fn (?string $description = 'Boil it.', string $name = 'Tea round'): Initiative => app(CreateInitiative::class)
        ->handle(Program::query()->sole(), $this->project, $name, 'Tea for everyone.', InitiativeStatus::Backlog, $description);

    // What a refused call says, after checking that it saved nothing.
    $this->refused = function (string $tool, array $arguments): string {
        $everything = fn (): array => [
            DB::table('initiatives')->orderBy('id')->get()->toJson(),
            DB::table('initiative_changes')->count(),
            DB::table('description_versions')->count(),
        ];
        $before = $everything();
        $this->travel(1)->hours();
        $said = toolError($this->token, $tool, $arguments);

        expect($everything())->toBe($before);

        return $said;
    };
});

test('create_initiative makes one with everything, under the name of whoever asked', function () {
    $result = askHubTool($this->token, 'create_initiative', [
        'project' => 'hub', 'name' => '  Tea round ', 'summary' => 'Tea for everyone.', 'status' => 'Planned', 'description' => "Boil it.\r\n",
    ])->json('result');
    $initiative = Initiative::query()->sole();

    expect($result['isError'])->toBeFalse()
        ->and($result['content'][0]['text'])->toBe("Created initiative {$initiative->id} in HUB: Tea round.")
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['structuredContent'])->toBe([
            'id' => $initiative->id,
            'name' => 'Tea round',
            'summary' => 'Tea for everyone.',
            'status' => 'Planned',
            'project' => ['key' => 'HUB', 'name' => 'Hub'],
            'done_percent' => null,
            'url' => url("/initiatives/{$initiative->id}"),
            'updated_at' => '2026-12-30T09:00:00Z',
            'description_version' => 1,
        ])
        ->and($initiative->actor->is(Program::query()->sole()))->toBeTrue()
        ->and($initiative->latestDescriptionVersion->actor->is(Program::query()->sole()))->toBeTrue();

    $read = toolData($this->token, 'get_initiative', ['id' => $initiative->id]);

    expect($read['description'])->toBe('Boil it.')
        ->and($read['description_version'])->toBe(1)
        ->and($read['status'])->toBe('Planned')
        ->and($read['created_by'])->toBe(['type' => 'program', 'name' => 'Factory']);
});

test('create_initiative needs only a project and a name', function () {
    $made = toolData($this->token, 'create_initiative', ['project' => 'HUB', 'name' => 'Tea round']);
    $read = toolData($this->token, 'get_initiative', ['id' => $made['id']]);

    expect([$made['summary'], $made['status'], $made['description_version']])->toBe([null, 'Backlog', 1])
        ->and([$read['description'], $read['description_version']])->toBe([null, 1]);
});

test('the same create sent again makes no second one, and says which has the name', function (string $name) {
    toolData($this->token, 'create_initiative', ['project' => 'HUB', 'name' => 'Tea round']);
    $id = Initiative::query()->sole()->id;

    expect(($this->refused)('create_initiative', ['project' => 'HUB', 'name' => $name]))
        ->toBe("HUB already has an initiative called Tea round. It's initiative {$id}: read it with get_initiative before you change it. Nothing was changed.");
})->with(['the same' => ['Tea round'], 'in other capitals' => [' TEA ROUND ']]);

test('a name that PHP and Postgres fold differently still says which has it', function () {
    // PHP makes the last capital sigma of a word a final one, and Postgres doesn't.
    toolData($this->token, 'create_initiative', ['project' => 'HUB', 'name' => 'ΟΔΟΣ']);
    $id = Initiative::query()->sole()->id;

    expect(($this->refused)('create_initiative', ['project' => 'HUB', 'name' => 'ΟΔΟΣ']))
        ->toBe("HUB already has an initiative called ΟΔΟΣ. It's initiative {$id}: read it with get_initiative before you change it. Nothing was changed.");
});

test('a name taken since it was checked is refused the same way', function () {
    $twin = null;
    DB::listen(function (QueryExecuted $query) use (&$twin): void {
        if ($twin === null && str_starts_with($query->sql, 'select exists(select * from "initiatives"')) {
            $twin = 0;
            $twin = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round'])->id;
        }
    });

    $said = toolError($this->token, 'create_initiative', ['project' => 'HUB', 'name' => 'Tea round']);

    expect($twin)->toBeGreaterThan(0)
        ->and($said)->toContain("It's initiative {$twin}:")
        ->and(Initiative::query()->count())->toBe(1);
});

test('create_initiative keeps the message of any other refusal', function (array $arguments, string $message) {
    ($this->create)();

    expect(($this->refused)('create_initiative', ['project' => 'HUB', 'name' => 'Paint', ...$arguments]))->toBe("{$message} Nothing was changed.");
})->with([
    'a blank name' => [['name' => '  '], 'The name field is required.'],
    'too long a name' => [['name' => str_repeat('a', 256)], 'The name field must not be greater than 255 characters.'],
    'a summary of two lines' => [['summary' => "a\nb"], 'A summary is one line.'],
]);

test('update_initiative changes the name, summary and status at once, and keeps each change', function () {
    $initiative = ($this->create)();
    $this->travelTo('2026-12-31 09:00:00');
    $arguments = ['id' => $initiative->id, 'name' => 'Coffee round', 'summary' => 'Coffee for everyone.', 'status' => 'Planned'];
    $changes = ['Name: "Tea round" to "Coffee round"', 'Summary: "Tea for everyone." to "Coffee for everyone."', 'Status: Backlog to Planned'];

    $result = askHubTool($this->token, 'update_initiative', $arguments)->json('result');

    expect($result['content'][0]['text'])->toBe("Initiative {$initiative->id}: ".implode('. ', $changes).'.')
        ->and($result['structuredContent'])->toBe([
            'id' => $initiative->id,
            'name' => 'Coffee round',
            'summary' => 'Coffee for everyone.',
            'status' => 'Planned',
            'project' => ['key' => 'HUB', 'name' => 'Hub'],
            'done_percent' => null,
            'url' => url("/initiatives/{$initiative->id}"),
            'updated_at' => '2026-12-31T09:00:00Z',
            'changes' => $changes,
        ]);

    $history = $initiative->fieldChanges()->get();
    expect($history->pluck('field')->all())->toBe([InitiativeField::Name, InitiativeField::Summary, InitiativeField::Status])
        ->and($history->every(fn ($change): bool => $change->actor->is(Program::query()->sole())))->toBeTrue()
        ->and($initiative->descriptionVersions()->count())->toBe(1);

    $again = askHubTool($this->token, 'update_initiative', $arguments)->json('result');

    expect($again['content'][0]['text'])->toBe("Initiative {$initiative->id}: nothing to change, as it was all so already.")
        ->and($again['structuredContent']['changes'])->toBe([])
        ->and($initiative->fieldChanges()->count())->toBe(3);
});

test('a taken name with a new status saves neither', function () {
    $initiative = ($this->create)();
    ($this->create)(null, 'Paint');

    expect(($this->refused)('update_initiative', ['id' => $initiative->id, 'name' => 'paint', 'status' => 'Planned']))
        ->toBe('HUB already has an initiative called paint. Nothing was changed.');
});

test('update_initiative undoes the texts it saved when the status then fails', function () {
    config(['app.debug' => false]);
    $initiative = ($this->create)();
    $failed = false;
    InitiativeChange::creating(function (InitiativeChange $change) use (&$failed): void {
        if ($change->field === InitiativeField::Status) {
            $failed = true;

            throw new RuntimeException('The status is not saved.');
        }
    });

    $said = ($this->refused)('update_initiative', ['id' => $initiative->id, 'name' => 'Coffee round', 'summary' => 'Coffee.', 'status' => 'Planned']);

    expect($failed)->toBeTrue()
        ->and($said)->toBe('An internal server error occurred.');
});

test('a rename that only changes capitals is saved and listed', function () {
    $initiative = ($this->create)();

    $updated = toolData($this->token, 'update_initiative', ['id' => $initiative->id, 'name' => 'TEA Round']);

    expect($updated['name'])->toBe('TEA Round')
        ->and($updated['changes'])->toBe(['Name: "Tea round" to "TEA Round"'])
        ->and($initiative->fieldChanges()->count())->toBe(1);
});

test('an empty summary removes it, and null keeps it', function () {
    $initiative = ($this->create)();

    $kept = toolData($this->token, 'update_initiative', ['id' => (string) $initiative->id, 'summary' => null, 'status' => 'Planned']);
    $removed = toolData($this->token, 'update_initiative', ['id' => $initiative->id, 'summary' => '']);

    expect($kept['summary'])->toBe('Tea for everyone.')
        ->and($removed['summary'])->toBeNull()
        ->and($removed['changes'])->toBe(['Summary: "Tea for everyone." to none'])
        ->and($initiative->refresh()->description)->toBe('Boil it.');
});

test('update_initiative keeps what someone else wrote just before it locked the row', function () {
    $initiative = ($this->create)();
    $done = false;
    DB::listen(function (QueryExecuted $query) use (&$done, $initiative): void {
        // Just after the tool has looked the initiative up.
        if (! $done && str_starts_with($query->sql, 'select * from "initiatives"')) {
            $done = true;
            Initiative::query()->whereKey($initiative->id)->update(['summary' => 'Written meanwhile.']);
        }
    });

    $updated = toolData($this->token, 'update_initiative', ['id' => $initiative->id, 'name' => 'Coffee round']);

    expect($done)->toBeTrue()
        ->and($updated['summary'])->toBe('Written meanwhile.');
});

test('update_initiative refuses what it cannot save', function (array $arguments, string $message) {
    $initiative = ($this->create)();

    expect(($this->refused)('update_initiative', ['id' => $initiative->id, ...$arguments]))->toBe("{$message} Nothing was changed.");
})->with([
    'nothing but the id' => [[], 'Give something to change as well as the id: name, summary or status.'],
    'an empty name' => [['name' => ''], 'The name field is required.'],
    'a summary of two lines, with a status' => [['summary' => "a\nb", 'status' => 'Planned'], 'A summary is one line.'],
    'an unknown status' => [['status' => 'Todo'], '"Todo" isn\'t a status. The statuses are Backlog, Planned, In Progress, Completed, Canceled.'],
]);

test('edit_description changes an initiative\'s description, and nothing else of it', function (string $action, string $text, ?string $anchor, ?int $version, string $expected) {
    $initiative = ($this->create)("One.\n\nTwo.");
    $this->travelTo('2026-12-31 09:00:00');

    $result = askHubTool($this->token, 'edit_description', [
        'initiative' => $initiative->id, 'action' => $action, 'text' => $text, 'anchor' => $anchor, 'version' => $version,
    ])->json('result');

    expect($result['content'][0]['text'])->toBe("Initiative {$initiative->id}'s description is changed. It's now at version 2.")
        ->and($result['structuredContent'])->toBe([
            'id' => $initiative->id,
            'url' => url("/initiatives/{$initiative->id}"),
            'changed' => true,
            'description_version' => 2,
        ]);

    $initiative->refresh();
    expect($initiative->description)->toBe($expected)
        ->and([$initiative->name, $initiative->summary, $initiative->status])->toBe(['Tea round', 'Tea for everyone.', InitiativeStatus::Backlog])
        ->and($initiative->descriptionAt(2))->toBe($expected)
        ->and($initiative->latestDescriptionVersion->actor->is(Program::query()->sole()))->toBeTrue()
        ->and($initiative->fieldChanges()->count())->toBe(0);
})->with([
    'append' => ['append', 'New.', null, null, "One.\n\nTwo.\n\nNew."],
    'insert_before' => ['insert_before', 'New.', 'Two.', null, "One.\n\nNew.\n\nTwo."],
    'insert_after' => ['insert_after', 'New.', 'One.', 1, "One.\n\nNew.\n\nTwo."],
    'replace_text' => ['replace_text', 'Three.', 'Two.', null, "One.\n\nThree."],
    'replace_all' => ['replace_all', 'All new.', null, 1, 'All new.'],
]);

test('a block sent twice to an initiative goes in once', function () {
    $initiative = ($this->create)('One.');
    $arguments = ['initiative' => $initiative->id, 'action' => 'append', 'text' => 'Two.'];
    toolData($this->token, 'edit_description', $arguments);

    $again = askHubTool($this->token, 'edit_description', $arguments)->json('result');

    expect($again['content'][0]['text'])->toBe("Initiative {$initiative->id}'s description already says that, so nothing was changed. It's at version 2.")
        ->and($again['structuredContent']['changed'])->toBeFalse()
        ->and($initiative->refresh()->description)->toBe("One.\n\nTwo.")
        ->and($initiative->descriptionVersions()->count())->toBe(2);
});

test('an edit of an initiative that cannot be made changes nothing', function (array $arguments, string $message) {
    $initiative = ($this->create)('One.');
    toolData($this->token, 'edit_description', ['initiative' => $initiative->id, 'action' => 'append', 'text' => 'Two.']);

    expect(($this->refused)('edit_description', ['initiative' => $initiative->id, ...$arguments]))->toBe("{$message} Nothing was changed.");
})->with([
    'an old version' => [['action' => 'replace_all', 'text' => 'Three.', 'version' => 1], 'The description is at version 2, not 1. Read it again, and make the change to that.'],
    'a missing anchor' => [['action' => 'replace_text', 'text' => 'x', 'anchor' => 'Nine.'], "The anchor isn't in the description. It has to match exactly, spaces and line breaks included."],
    'too long' => [['action' => 'append', 'text' => str_repeat('a', 99_999)], 'A description can be 100,000 characters at most, and this would make it 100011. Shorten the text.'],
]);

test('edit_description takes an issue or an initiative, not both or neither', function (array $arguments, string $message) {
    ($this->create)();
    Issue::factory()->inProject($this->project)->create();

    expect(($this->refused)('edit_description', ['action' => 'append', 'text' => 'x', ...$arguments]))->toBe("{$message} Nothing was changed.");
})->with([
    'neither' => [[], 'Give issue or initiative: the id of what to edit, such as HUB-12 or 3.'],
    'both' => [['issue' => 'HUB-1', 'initiative' => 1], 'Give issue or initiative, not both.'],
    'an initiative that is not there' => [['initiative' => 999], "There's no initiative 999. Use list_initiatives to find it."],
]);

test('changing an initiative locks its row and no issue', function (string $tool, array $arguments) {
    $initiative = ($this->create)();
    Issue::factory()->inProject($this->project)->create(['initiative_id' => $initiative->id]);
    $locks = [];
    DB::listen(function (QueryExecuted $query) use (&$locks): void {
        if (str_ends_with($query->sql, 'for update')) {
            $locks[] = $query->sql;
        }
    });

    toolData($this->token, $tool, [$tool === 'update_initiative' ? 'id' : 'initiative' => $initiative->id, ...$arguments]);

    expect($locks)->not->toBeEmpty();

    foreach ($locks as $lock) {
        expect($lock)->toContain('from "initiatives"');
    }
})->with([
    'update_initiative' => ['update_initiative', ['name' => 'Coffee round', 'status' => 'Planned']],
    'edit_description' => ['edit_description', ['action' => 'append', 'text' => 'x']],
]);
