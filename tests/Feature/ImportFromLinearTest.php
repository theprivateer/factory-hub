<?php

use App\Actions\Labels\RetireLabel;
use App\Actions\Linear\ImportLabels;
use App\Actions\Linear\ImportReport;
use App\Actions\Linear\LinearApi;
use App\Enums\LabelGroupType;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\LinearRecord;
use App\Models\Project;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    Sleep::fake();
});

/**
 * Run the import, and give what it prints with its white space tidied, a line to each.
 */
function importFromLinear(int $exitCode = 0): string
{
    $code = Artisan::call('linear:import');
    $output = trim((string) preg_replace('/[^\S\n]+/', ' ', Artisan::output()));

    expect($code)->toBe($exitCode, $output);

    return $output;
}

/**
 * Every row an import can write, times included.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function rowsFromLinear(): array
{
    return collect(['projects', 'label_groups', 'labels', 'linear_records'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

/**
 * Import again, an hour later, and expect nothing at all to have changed.
 */
function expectASecondRunToChangeNothing(): void
{
    $rows = rowsFromLinear();
    test()->travel(1)->hour();

    expect(importFromLinear())->toEndWith('Nothing changed: Hub already matches Linear.')
        ->and(rowsFromLinear())->toBe($rows);
}

/**
 * Hub's labels, by name, each with its group's name.
 *
 * @return array<string, string|null>
 */
function labelsInHub(): array
{
    return Label::query()->with('group')->orderBy('name')->get()->mapWithKeys(fn (Label $label): array => [$label->name => $label->group?->name])->all();
}

function hubLabel(string $name): Label
{
    return Label::query()->where('name', $name)->sole();
}

test('an empty Hub gets the projects, the groups and the labels, and a second run changes nothing', function () {
    fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed'), linearTeam('POND', 'Pond')], [
        linearLabel('Leak', ['color' => '#eb5757', 'description' => ' Water where it should not be. '], 'GRDN', 'group-Kind'),
        linearGroup('Kind', ['color' => '#95a2b3', 'description' => 'What kind of job.'], null),
        linearGroup('Tool', ['groupType' => 'multiSelect']),
        linearGroup('Season', ['groupType' => null]),
        linearLabel('ready', ['description' => '']),
    ]);

    expect(importFromLinear())->toBe(<<<'TEXT'
        Bringing Linear's teams and labels into the database factory_hub_testing.
        Read from Linear: 3 teams, 5 labels and groups.

        Projects: 3 made, 0 changed, 0 unchanged, 0 skipped.
         made: Garden (GRDN)
         made: Shed (SHED)
         made: Pond (POND)
        Label groups: 3 made, 0 changed, 0 unchanged, 0 skipped.
         made: Kind
         made: Season
         made: Tool
        Labels: 2 made, 0 changed, 0 unchanged, 0 skipped.
         made: Leak
         made: ready

        Done.
        TEXT);

    expect(Project::query()->orderBy('key')->pluck('name', 'key')->all())->toBe(['GRDN' => 'Garden', 'POND' => 'Pond', 'SHED' => 'Shed'])
        ->and(LabelGroup::query()->orderBy('name')->get()->map->only('name', 'type', 'colour', 'description')->all())->toBe([
            ['name' => 'Kind', 'type' => LabelGroupType::PickOne, 'colour' => '#95A2B3', 'description' => 'What kind of job.'],
            ['name' => 'Season', 'type' => LabelGroupType::PickOne, 'colour' => '#26B5CE', 'description' => null],
            ['name' => 'Tool', 'type' => LabelGroupType::PickAny, 'colour' => '#26B5CE', 'description' => null],
        ])
        ->and(labelsInHub())->toBe(['Leak' => 'Kind', 'ready' => null])
        ->and(hubLabel('Leak')->only('colour', 'description'))->toBe(['colour' => '#EB5757', 'description' => 'Water where it should not be.'])
        ->and(hubLabel('ready')->description)->toBeNull()
        ->and(LinearRecord::query()->count())->toBe(8);

    expectASecondRunToChangeNothing();
});

test('what Hub has already is found by key and by name in any case, and brought in line', function () {
    $project = Project::factory()->withIssues()->create(['name' => 'The garden', 'key' => 'GRDN']);
    $other = Project::factory()->create(['key' => 'SHED']);
    $group = LabelGroup::factory()->pickAny()->create(['name' => 'kind']);
    $label = Label::factory()->create(['name' => 'LEAK']);
    $own = Label::factory()->create(['name' => 'Made in Hub']);
    fakeLinear([linearTeam('GRDN', 'Garden')], [linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind')]);

    $output = importFromLinear();

    expect($output)->toContain('changed: Garden (GRDN) (name)')
        ->and($output)->toContain('changed: Kind (name, type, colour, description)')
        ->and($output)->toContain('changed: Leak (name, colour, description, group)')
        ->and($project->fresh()->name)->toBe('Garden')
        ->and($other->fresh()->only('name', 'updated_at'))->toEqual($other->only('name', 'updated_at'))
        ->and($group->fresh()->only('name', 'type'))->toBe(['name' => 'Kind', 'type' => LabelGroupType::PickOne])
        ->and($label->fresh()->only('name', 'label_group_id'))->toBe(['name' => 'Leak', 'label_group_id' => $group->id])
        ->and(labelsInHub())->toBe(['Leak' => 'Kind', $own->name => null]);
    expectASecondRunToChangeNothing();
});

test('something changed in Hub since is brought back in line', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')], [linearGroup('Kind'), linearLabel('Leak', ['description' => 'A drip.'], group: 'group-Kind')]);
    importFromLinear();
    $rows = rowsFromLinear();

    Project::query()->sole()->update(['name' => 'Yard']);
    LabelGroup::query()->sole()->update(['type' => LabelGroupType::PickAny]);
    hubLabel('Leak')->update(['name' => 'Flood', 'colour' => '#000000', 'description' => null, 'label_group_id' => null]);

    expect(importFromLinear())->toContain('changed: Leak (name, colour, description, group)')
        ->and(rowsFromLinear())->toBe($rows);
});

describe('copies of one label', function () {
    test('become one, with every id remembered', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearLabel('ready', team: 'GRDN'), linearLabel(' Ready ', team: 'SHED'), linearLabel('ready', team: 'POND'),
        ]);

        expect(importFromLinear())->not->toContain('Notes:')
            ->and(Label::query()->count())->toBe(1)
            ->and(array_values(LinearRecord::idsOf(Label::class)))->toBe(array_fill(0, 3, Label::query()->sole()->id));
        expectASecondRunToChangeNothing();
    });

    test('that differ use the workspace\'s, with a note', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearGroup('Kind'),
            linearLabel('ready', ['color' => '#111111', 'createdAt' => '2020-01-01T00:00:00.000Z'], 'GRDN', 'group-Kind'),
            linearLabel('ready', ['color' => '#222222', 'description' => 'Zanzibar'], null),
        ]);

        $output = importFromLinear();

        expect($output)->toContain("Label ready: its copies differ (colour, description, group). Used the workspace's.")
            ->and($output)->not->toContain('Zanzibar')
            ->and(hubLabel('ready')->only('colour', 'description', 'label_group_id'))->toBe(['colour' => '#222222', 'description' => 'Zanzibar', 'label_group_id' => null]);
        expectASecondRunToChangeNothing();
    });

    test('that differ with none in the workspace use the oldest, then the lowest id', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearLabel('ready', ['color' => '#111111', 'createdAt' => '2026-01-01T00:00:00.500Z'], 'GRDN'),
            linearLabel('ready', ['color' => '#222222', 'createdAt' => '2026-01-01T00:00:00Z'], 'SHED'),
            linearLabel('stuck', ['id' => 'b', 'color' => '#111111'], 'GRDN'),
            linearLabel('stuck', ['id' => 'a', 'color' => '#222222'], 'POND'),
        ]);

        $output = importFromLinear();

        expect($output)->toContain("Label ready: its copies differ (colour). Used SHED's.")
            ->and($output)->toContain("Label stuck: its copies differ (colour). Used POND's.")
            ->and(hubLabel('ready')->colour)->toBe('#222222')
            ->and(hubLabel('stuck')->colour)->toBe('#222222');
    });

    test('in two teams\' groups of one name are in the one group, and groups can differ in type', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearGroup('Kind', team: 'GRDN'),
            linearGroup('kind', ['groupType' => 'multiSelect', 'createdAt' => '2026-02-01T00:00:00.000Z'], 'SHED'),
            linearLabel('Leak', [], 'GRDN', 'group-Kind-GRDN'),
            linearLabel('Leak', [], 'SHED', 'group-kind-SHED'),
        ]);

        $output = importFromLinear();

        expect($output)->toContain("Label group Kind: its copies differ (type). Used GRDN's.")
            ->and($output)->not->toContain('Label Leak:')
            ->and(labelsInHub())->toBe(['Leak' => 'Kind'])
            ->and(LabelGroup::query()->sole()->type)->toBe(LabelGroupType::PickOne);
    });
});

describe('what is left out', function () {
    test('is the Reporter group with its labels, and retired labels with those in retired groups', function () {
        $labels = [
            linearGroup('REPORTER', team: 'GRDN'),
            linearLabel('Robin', [], 'GRDN', 'group-REPORTER-GRDN'),
            linearLabel('Old one', ['retiredBy' => ['id' => 'person-1']]),
            linearGroup('Old group', ['retiredBy' => ['id' => 'person-1']]),
            linearLabel('In the old group', group: 'group-Old group'),
            linearLabel('ready'),
        ];
        fakeLinear([linearTeam('GRDN', 'Garden')], $labels);

        $output = importFromLinear();

        expect($output)->toContain('Label groups: 0 made, 0 changed, 0 unchanged, 2 skipped.')
            ->and($output)->toContain('skipped: REPORTER (the reporter is a person in Hub)')
            ->and($output)->toContain('skipped: Old group (retired in Linear)')
            ->and($output)->toContain('Labels: 1 made, 0 changed, 0 unchanged, 3 skipped.')
            ->and($output)->toContain('skipped: Robin (the reporter is a person in Hub)')
            ->and($output)->toContain('skipped: Old one (retired in Linear)')
            ->and($output)->toContain('skipped: In the old group (its group is retired in Linear)')
            ->and(labelsInHub())->toBe(['ready' => null])
            ->and(LabelGroup::query()->count())->toBe(0);
        expectASecondRunToChangeNothing();
    });

    test('never stops a run when it is retired itself, whatever group it is in', function () {
        $retired = ['retiredBy' => ['id' => 'person-1']];
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearGroup('Kind'),
            linearLabel('Old one', $retired, group: 'group-Nowhere'),
            linearGroup('Old group', [...$retired, 'parent' => ['id' => 'group-Kind']]),
            linearLabel('ready'),
        ]);

        $output = importFromLinear();

        expect($output)->toContain('skipped: Old one (retired in Linear)')
            ->and($output)->toContain('skipped: Old group (retired in Linear)')
            ->and(labelsInHub())->toBe(['ready' => null]);
        expectASecondRunToChangeNothing();
    });

    test('is one of Hub\'s own only in name: it is left alone', function () {
        $label = Label::factory()->create(['name' => 'Old one']);
        LabelGroup::factory()->create(['name' => 'Reporter']);
        $rows = rowsFromLinear();
        fakeLinear([linearTeam('GRDN', 'Garden')], [linearGroup('Reporter'), linearLabel('Old one', ['retiredBy' => ['id' => 'person-1']])]);

        expect(importFromLinear())->not->toContain('Notes:')
            ->and($label->fresh()->isRetired())->toBeFalse()
            ->and(rowsFromLinear()['labels'])->toBe($rows['labels'])
            ->and(rowsFromLinear()['label_groups'])->toBe($rows['label_groups']);
    });

    test('does not hide another copy that is still in use', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearLabel('ready', ['retiredBy' => ['id' => 'person-1'], 'color' => '#111111']),
            linearLabel('ready', team: 'GRDN'),
        ]);

        expect(importFromLinear())->not->toContain('Notes:')
            ->and(hubLabel('ready')->colour)->toBe('#26B5CE');
    });

    test('is null by its id, and every other label\'s id gives its label', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], [
            linearGroup('Kind'), linearGroup('Reporter'),
            linearLabel('ready'), linearLabel('ready', team: 'GRDN'),
            linearLabel('Robin', group: 'group-Reporter'),
        ]);

        $labels = app(ImportLabels::class)->handle(app(LinearApi::class)->labels(), new ImportReport(1, 5));

        expect(array_map(fn (?Label $label): ?string => $label?->name, $labels))->toBe([
            'label-ready' => 'ready', 'label-ready-GRDN' => 'ready', 'label-Robin' => null,
        ]);
    });
});

describe('a label that has changed in Linear since an earlier run', function () {
    /**
     * Import these labels, then have Linear give the others.
     */
    function importThenChange(array $before, array $after): void
    {
        fakeLinear([linearTeam('GRDN', 'Garden')], $before);
        importFromLinear();
        fakeLinear([linearTeam('GRDN', 'Garden')], $after);
    }

    test('keeps its record when it is renamed', function () {
        importThenChange([linearLabel('ready'), linearLabel('ready', team: 'GRDN')], [
            linearLabel('prepared', ['id' => 'label-ready']), linearLabel('prepared', ['id' => 'label-ready-GRDN'], 'GRDN'),
        ]);
        $id = hubLabel('ready')->id;

        expect(importFromLinear())->toContain('changed: prepared (name)')
            ->and(labelsInHub())->toBe(['prepared' => null])
            ->and(hubLabel('prepared')->id)->toBe($id);
        expectASecondRunToChangeNothing();
    });

    test('becomes a new one when it is renamed in one team only', function () {
        importThenChange([linearLabel('ready', team: 'GRDN'), linearLabel('ready', team: 'SHED')], [
            linearLabel('ready', team: 'GRDN'), linearLabel('prepared', ['id' => 'label-ready-SHED'], 'SHED'),
        ]);
        $id = hubLabel('ready')->id;

        expect(importFromLinear())->toContain('made: prepared')
            ->and(labelsInHub())->toBe(['prepared' => null, 'ready' => null])
            ->and(LinearRecord::idsOf(Label::class))->toEqual(['label-ready-GRDN' => $id, 'label-ready-SHED' => hubLabel('prepared')->id]);
        expectASecondRunToChangeNothing();
    });

    test('becomes another of Hub\'s when it is renamed to its name, and the old one stays', function () {
        $prepared = Label::factory()->create(['name' => 'prepared']);
        importThenChange([linearLabel('ready')], [linearLabel('prepared', ['id' => 'label-ready'])]);

        expect(importFromLinear())->toContain("Label ready: it's prepared in Linear now. Hub still has this one too.")
            ->and(labelsInHub())->toBe(['prepared' => null, 'ready' => null])
            ->and(LinearRecord::idsOf(Label::class))->toEqual(['label-ready' => $prepared->id]);
        expectASecondRunToChangeNothing();
    });

    test('takes the other\'s place when two swap names, and nothing collides', function () {
        $one = linearLabel('one', ['color' => '#111111']);
        $two = linearLabel('two', ['color' => '#222222']);
        importThenChange([$one, $two], [[...$one, 'name' => 'TWO'], [...$two, 'name' => 'one']]);
        [$oneId, $twoId] = [hubLabel('one')->id, hubLabel('two')->id];

        importFromLinear();

        expect(hubLabel('TWO')->only('id', 'colour'))->toBe(['id' => $twoId, 'colour' => '#111111'])
            ->and(hubLabel('one')->only('id', 'colour'))->toBe(['id' => $oneId, 'colour' => '#222222'])
            ->and(LinearRecord::idsOf(Label::class))->toEqual(['label-one' => $twoId, 'label-two' => $oneId]);
        expectASecondRunToChangeNothing();
    });

    test('can take a name that another is giving up in the same run', function () {
        importThenChange([linearLabel('one'), linearLabel('two')], [
            linearLabel('two', ['id' => 'label-one']), linearLabel('three', ['id' => 'label-two']),
        ]);

        importFromLinear();

        expect(labelsInHub())->toBe(['one' => null, 'three' => null, 'two' => null]);
        expectASecondRunToChangeNothing();
    });

    test('can take a name that a group is giving up in the same run', function () {
        importThenChange([linearGroup('Kind')], [linearGroup('Sort', ['id' => 'group-Kind']), linearLabel('Kind')]);

        importFromLinear();

        expect(labelsInHub())->toBe(['Kind' => null])
            ->and(LabelGroup::query()->sole()->name)->toBe('Sort');
        expectASecondRunToChangeNothing();
    });

    test('is refused cleanly when a group takes the name it is giving up', function () {
        importThenChange([linearLabel('Kind')], [linearLabel('Sort', ['id' => 'label-Kind']), linearGroup('Kind')]);
        $rows = rowsFromLinear();

        expect(importFromLinear(1))->toContain("Label group Kind: There's already a label or group called Kind.")
            ->and(rowsFromLinear())->toBe($rows);
    });

    test('moves to another group, one made in the same run too', function () {
        importThenChange([linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind')], [
            linearGroup('Kind'), linearLabel('Leak', group: 'group-Sort'), linearGroup('Sort'),
        ]);

        expect(importFromLinear())->toContain('changed: Leak (group)')
            ->and(labelsInHub())->toBe(['Leak' => 'Sort']);
        expectASecondRunToChangeNothing();
    });

    test('is left alone with a note when it has gone, and so is a group', function () {
        importThenChange([linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind')], []);
        $rows = rowsFromLinear();

        $output = importFromLinear();

        expect($output)->toContain("Label Leak: it isn't in Linear any more, or the key can't see it. Left as it is.")
            ->and($output)->toContain("Label group Kind: it isn't in Linear any more, or the key can't see it. Left as it is.")
            ->and(rowsFromLinear())->toBe($rows);
    });

    test('is retired when every copy has been, and listed as changed', function () {
        $retired = ['retiredBy' => ['id' => 'person-1']];
        importThenChange([linearLabel('ready', team: 'GRDN'), linearLabel('ready', team: 'SHED')], [
            linearLabel('ready', $retired, 'GRDN'), linearLabel('ready', $retired, 'SHED'),
        ]);

        expect(importFromLinear())->toContain('changed: ready (retired)')
            ->and(hubLabel('ready')->retired_at?->toDateTimeString())->toBe('2026-01-15 10:00:00');
        expectASecondRunToChangeNothing();
    });

    test('is retired with its group, which stays with a note', function () {
        importThenChange([linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind')], [
            linearGroup('Kind', ['retiredBy' => ['id' => 'person-1']]), linearLabel('Leak', group: 'group-Kind'),
        ]);

        $output = importFromLinear();

        expect($output)->toContain('changed: Leak (retired)')
            ->and($output)->toContain("Label group Kind: it's retired in Linear, but Hub can't retire a group. Left as it is.")
            ->and(hubLabel('Leak')->isRetired())->toBeTrue();
    });

    test('is not retired while a copy is in use, gone, or left out for another reason', function (array $after) {
        importThenChange([linearLabel('ready', team: 'GRDN'), linearLabel('ready', team: 'SHED')], [
            linearLabel('ready', ['retiredBy' => ['id' => 'person-1']], 'GRDN'), ...$after,
        ]);

        importFromLinear();

        expect(hubLabel('ready')->isRetired())->toBeFalse();
    })->with([
        'in use' => [fn (): array => [linearLabel('ready', team: 'SHED')]],
        'in use by another name' => [fn (): array => [linearLabel('prepared', ['id' => 'label-ready-SHED'], 'SHED'), linearLabel('ready', team: 'POND')]],
        'gone' => [[]],
        'in the Reporter group' => [fn (): array => [linearGroup('Reporter'), linearLabel('ready', [], 'SHED', 'group-Reporter')]],
    ]);

    test('is retired when the copies that are still it have been, and the rest have become something else', function (array $became) {
        Label::factory()->create(['name' => 'prepared']);
        importThenChange([linearLabel('ready', team: 'GRDN'), linearLabel('ready', team: 'SHED')], [
            linearLabel('ready', ['retiredBy' => ['id' => 'person-1']], 'GRDN'), $became,
        ]);

        $output = importFromLinear();

        expect($output)->toContain('changed: ready (retired)')
            ->and($output)->toContain("Label ready: some of its copies are {$became['name']} in Linear now.")
            ->and(hubLabel('ready')->isRetired())->toBeTrue()
            ->and(hubLabel('prepared')->isRetired())->toBeFalse();
        expectASecondRunToChangeNothing();
    })->with([
        'another of Hub\'s labels' => [fn (): array => linearLabel('prepared', ['id' => 'label-ready-SHED'], 'SHED')],
        'a group' => [fn (): array => linearGroup('Sort', ['id' => 'label-ready-SHED'], 'SHED')],
    ]);

    test('is not retired when one copy has gone and the rest have become something else', function () {
        Label::factory()->create(['name' => 'prepared']);
        importThenChange([linearLabel('ready', team: 'GRDN'), linearLabel('ready', team: 'SHED')], [
            linearLabel('prepared', ['id' => 'label-ready-SHED'], 'SHED'),
        ]);

        $output = importFromLinear();

        expect($output)->toContain('Label ready: some of its copies are prepared in Linear now.')
            ->and($output)->toContain("Label ready: it isn't in Linear any more, or the key can't see it. Left as it is.");
        expectASecondRunToChangeNothing();
        expect(hubLabel('ready')->isRetired())->toBeFalse();
    });

    test('leaves the old label with a note when it is now a group under another name', function () {
        importThenChange([linearLabel('Kind')], [linearGroup('Sort', ['id' => 'label-Kind']), linearLabel('Leak', group: 'label-Kind')]);

        expect(importFromLinear())->toContain("Label Kind: it's Sort in Linear now. Hub still has this one too.")
            ->and(labelsInHub())->toBe(['Kind' => null, 'Leak' => 'Sort'])
            ->and(LinearRecord::idsOf(Label::class))->toEqual(['label-Leak' => hubLabel('Leak')->id])
            ->and(LinearRecord::idsOf(LabelGroup::class))->toEqual(['label-Kind' => LabelGroup::query()->sole()->id]);
        expectASecondRunToChangeNothing();
    });

    test('stays in its group when the group is renamed', function () {
        importThenChange([linearGroup('Kind'), linearLabel('Leak', group: 'group-Kind')], [
            linearGroup('Sort', ['id' => 'group-Kind']), linearLabel('Leak', group: 'group-Kind'),
        ]);
        $id = LabelGroup::query()->sole()->id;

        $output = importFromLinear();

        expect($output)->toContain('changed: Sort (name)')
            ->and($output)->toContain('Labels: 0 made, 0 changed, 1 unchanged, 0 skipped.')
            ->and(LabelGroup::query()->sole()->id)->toBe($id)
            ->and(labelsInHub())->toBe(['Leak' => 'Sort']);
        expectASecondRunToChangeNothing();
    });

    test('goes with its group when two groups swap names', function () {
        $labels = [linearLabel('Leak', group: 'group-Kind'), linearLabel('Spade', group: 'group-Tool')];
        importThenChange([linearGroup('Kind'), linearGroup('Tool', ['groupType' => 'multiSelect']), ...$labels], [
            linearGroup('Tool', ['id' => 'group-Kind']), linearGroup('Kind', ['id' => 'group-Tool', 'groupType' => 'multiSelect']), ...$labels,
        ]);

        importFromLinear();

        expect(labelsInHub())->toBe(['Leak' => 'Tool', 'Spade' => 'Kind'])
            ->and(LabelGroup::query()->where('name', 'Tool')->sole()->type)->toBe(LabelGroupType::PickOne)
            ->and(LabelGroup::query()->where('name', 'Kind')->sole()->type)->toBe(LabelGroupType::PickAny);
        expectASecondRunToChangeNothing();
    });

    test('can have a name of digits only, and so can a group', function () {
        importThenChange([linearGroup('7'), linearLabel('2026', group: 'group-7'), linearLabel('2025')], [
            linearGroup('8', ['id' => 'group-7']),
            linearLabel('2027', ['id' => 'label-2026'], group: 'group-7'),
            linearLabel('2025', ['retiredBy' => ['id' => 'person-1']]),
        ]);

        $output = importFromLinear();

        expect($output)->toContain('changed: 8 (name)')
            ->and($output)->toContain('changed: 2027 (name)')
            ->and($output)->toContain('changed: 2025 (retired)')
            ->and(Label::query()->with('group')->orderBy('name')->get()->map(fn (Label $label): array => [$label->name, $label->group?->name])->all())
            ->toBe([['2025', null], ['2027', '8']]);
        expectASecondRunToChangeNothing();
    });

    test('that was retired in Hub is brought in line but stays retired', function () {
        importThenChange([linearLabel('ready')], [linearLabel('ready', ['color' => '#111111'])]);
        app(RetireLabel::class)->handle(hubLabel('ready'));

        $output = importFromLinear();

        expect($output)->toContain('changed: ready (colour)')
            ->and($output)->toContain("Label ready: it's retired in Hub but not in Linear. It stays retired.")
            ->and(hubLabel('ready')->only('colour', 'retired_at'))->toEqual(['colour' => '#111111', 'retired_at' => now()]);
        expectASecondRunToChangeNothing();
    });

    test('is made again when its record has gone from Hub', function () {
        importThenChange([linearLabel('ready')], [linearLabel('prepared', ['id' => 'label-ready'])]);
        hubLabel('ready')->delete();

        expect(importFromLinear())->toContain('made: prepared')
            ->and(LinearRecord::idsOf(Label::class))->toEqual(['label-ready' => hubLabel('prepared')->id]);
        expectASecondRunToChangeNothing();
    });

    test('takes the record of the copy it uses when its copies were several', function () {
        importThenChange([linearLabel('one', team: 'GRDN'), linearLabel('two')], [
            linearLabel('both', ['id' => 'label-one-GRDN'], 'GRDN'), linearLabel('both', ['id' => 'label-two']),
        ]);
        $twoId = hubLabel('two')->id;

        expect(importFromLinear())->toContain("Label one: it's both in Linear now. Hub still has this one too.")
            ->and(hubLabel('both')->id)->toBe($twoId);
        expectASecondRunToChangeNothing();
    });
});

describe('a team whose key has changed', function () {
    beforeEach(function () {
        fakeLinear([linearTeam('GRDN', 'Garden', 'team-1')]);
        importFromLinear();
        fakeLinear([linearTeam('YARD', 'Garden', 'team-1')]);
    });

    test('changes its project\'s key while that has no issues', function () {
        $id = Project::query()->sole()->id;

        expect(importFromLinear())->toContain('changed: Garden (YARD) (key)')
            ->and(Project::query()->sole()->only('id', 'key'))->toBe(['id' => $id, 'key' => 'YARD']);
        expectASecondRunToChangeNothing();
    });

    test('is refused once its project has issues', function () {
        Project::query()->sole()->allocateIssueNumber();
        $rows = rowsFromLinear();

        expect(importFromLinear(1))->toContain("Project Garden (YARD): A project's key can't change once it has issues.")
            ->and(rowsFromLinear())->toBe($rows);
    });

    test('leaves its old project to a team that has that key now', function () {
        $old = Project::query()->sole();
        fakeLinear([linearTeam('YARD', 'Garden', 'team-1'), linearTeam('GRDN', 'Greens', 'team-2')]);

        expect(importFromLinear())->toContain('made: Garden (YARD)')
            ->and($old->fresh()->only('name', 'key'))->toBe(['name' => 'Greens', 'key' => 'GRDN']);
        expectASecondRunToChangeNothing();
    });
});

test('everything Hub refuses is printed, and nothing is saved', function () {
    fakeLinear([linearTeam('GARDEN', 'Garden'), linearTeam('SHED', 'Shed'), linearTeam('shed', 'Other shed', 'team-2')], [
        linearLabel('ready', ['color' => 'red', 'description' => 'Zanzibar']),
        linearLabel('long', ['description' => str_repeat('Zanzibar ', 600)]),
        linearLabel('lost', group: 'group-Nowhere'),
        linearLabel('misplaced', group: 'label-ready'),
        linearGroup('Kind'),
        linearLabel('kind'),
        linearGroup('Inner', ['parent' => ['id' => 'group-Kind']]),
    ]);

    $output = importFromLinear(1);

    foreach ([
        'Project Garden (GARDEN): A key is 2 to 5 capital letters or digits, starting with a letter.',
        'Project Other shed (SHED): Another team has the same key.',
        'Label ready: A colour is # followed by six hex digits, such as #5E6AD2.',
        'Label long: The description field must not be greater than 5000 characters.',
        "Label lost: Its group isn't among the groups Linear gave.",
        "Label misplaced: Its group isn't among the groups Linear gave.",
        "Label kind: There's already a label or group called kind.",
        "Label group Inner: It's inside another group, which Hub doesn't have.",
    ] as $problem) {
        expect($output)->toContain($problem);
    }

    expect($output)->toContain('Nothing was saved')
        ->and($output)->not->toContain('made:')
        ->and($output)->not->toContain('Zanzibar')
        ->and(array_filter(rowsFromLinear()))->toBe([]);
});

test('a failure on the second page of labels saves nothing, projects included', function () {
    fakeLinear(
        [linearTeam('GRDN', 'Garden')],
        [linearLabel('one'), linearLabel('two'), linearLabel('three')],
        fn (string $list, int $page) => $list === 'issueLabels' && $page === 2 ? Http::response(['errors' => [['message' => 'Zanzibar']]]) : null,
    );

    $output = importFromLinear(1);

    expect($output)->toContain("Linear didn't give what Hub asked for (200).")
        ->and($output)->toContain('Nothing was saved.')
        ->and($output)->not->toContain('Zanzibar')
        ->and(array_filter(rowsFromLinear()))->toBe([]);
    Http::assertSentCount(3);
});

test('without a key it refuses before anything else', function () {
    Http::fake();

    $output = importFromLinear(1);

    expect($output)->toContain('Set LINEAR_API_KEY first (docs/linear-import.md).')
        ->and($output)->not->toContain('into the database');
    Http::assertNothingSent();
});

/**
 * Be in production from when the command's own code starts. Before that, Laravel looks for `testing` to let a test answer
 * its questions.
 */
function importInProduction(): void
{
    app()->resolving(LinearApi::class, fn () => app()->detectEnvironment(fn (): string => 'production'));
}

test('in production it asks first, and no means no', function () {
    importInProduction();
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    $this->artisan('linear:import')
        ->expectsOutputToContain('into the database factory_hub_testing')
        ->expectsConfirmation('Are you sure you want to run this command?', 'no')
        ->assertExitCode(1);

    Http::assertNothingSent();
    expect(Project::query()->count())->toBe(0);
});

test('in production it does nothing with nobody to ask', function () {
    app()->detectEnvironment(fn (): string => 'production');
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    expect(Artisan::call('linear:import', ['--no-interaction' => true]))->toBe(1);
    Http::assertNothingSent();
    expect(Project::query()->count())->toBe(0);
});

test('in production it runs once confirmed', function () {
    importInProduction();
    fakeLinear([linearTeam('GRDN', 'Garden')]);

    $this->artisan('linear:import')
        ->expectsConfirmation('Are you sure you want to run this command?', 'yes')
        ->assertExitCode(0);

    expect(Project::query()->sole()->key)->toBe('GRDN');
});

test('neither the output nor the log has the key or a description, even when the database refuses one', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')], [linearLabel('ready', ['description' => 'Zanzibar'])]);
    $output = '';

    // As if another had taken the name since it was checked.
    Event::listen('eloquent.creating: '.Label::class, function (): void {
        DB::table('labels')->insert(['name' => 'READY', 'colour' => '#000000']);
    });
    $logged = loggedWithArguments(function () use (&$output): void {
        $output = importFromLinear(1);
    });

    expect($output)->toContain('The database refused it (UniqueConstraintViolationException).')
        ->and($output)->not->toContain('SQL')
        ->and($output)->not->toContain('Zanzibar')
        ->and($output)->not->toContain(LINEAR_TEST_KEY)
        ->and($logged)->toBe([])
        ->and(array_filter(rowsFromLinear()))->toBe([]);

    Event::forget('eloquent.creating: '.Label::class);
    $logged = loggedWithArguments(function () use (&$output): void {
        $output = importFromLinear();
    });

    expect($output)->toContain('made: ready')
        ->and($output)->not->toContain('Zanzibar')
        ->and($output)->not->toContain(LINEAR_TEST_KEY)
        ->and($logged)->toBe([]);
});

test('the guide\'s command retires a label, which stays retired', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')], [linearLabel('Old one')]);
    importFromLinear();
    expect(preg_match("/tinker --execute '([^']*RetireLabel[^']*)'/", (string) file_get_contents(base_path('docs/linear-import.md')), $matches))->toBe(1);

    expect(Artisan::call('tinker', ['--execute' => str_replace('<name>', 'Old one', $matches[1])]))->toBe(0);
    importFromLinear();

    expect(hubLabel('Old one')->isRetired())->toBeTrue();
});

test('a name is printed as it is, on one line, without what a terminal would act on', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')], [
        linearLabel("<error>two\nlines\e[2J</error>"),
        linearLabel("one\u{9B}2Jcharacter"),
        linearLabel("turned\u{202E}round"),
        linearLabel("👩\u{200D}🌾 é"),
    ]);

    $output = importFromLinear();

    expect($output)->toContain('made: <error>two lines [2J</error>')
        ->and($output)->toContain('made: one 2Jcharacter')
        ->and($output)->toContain('made: turned round')
        ->and($output)->toContain("made: 👩\u{200D}🌾 é");
});

test('a line that is not valid UTF-8 is still printed', function () {
    fakeLinear([linearTeam('GRDN', 'Garden')]);
    DB::connection()->setDatabaseName("hub\xFF\x9Bdry");

    expect(importFromLinear())->toContain("Bringing Linear's teams and labels into the database hub??dry.");
});

test('every command in the guide\'s dry run names its database, whatever .env has', function () {
    $guide = (string) file_get_contents(base_path('docs/linear-import.md'));
    $dryRun = Str::before(Str::after($guide, "\n## A dry run\n"), "\n## ");
    preg_match_all('/^.*php artisan .*$/m', $dryRun, $matches);
    $commands = array_map(trim(...), $matches[0]);

    expect($commands)->toContain('php artisan config:clear')
        ->and(count($commands))->toBeGreaterThan(6);

    foreach (array_diff($commands, ['php artisan config:clear']) as $command) {
        expect($command)->toMatch('/\ADB_URL= DB_DATABASE=hub_dry_run(_empty)? php artisan /');
    }
});
