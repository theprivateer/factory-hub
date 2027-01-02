<?php

use App\Actions\Initiatives\ChangeInitiative;
use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\UpdateInitiative;
use App\Actions\Labels\RetireLabel;
use App\Actions\Linear\ImportFromLinear;
use App\Actions\Linear\ImportInitiatives;
use App\Actions\Linear\ImportLabels;
use App\Actions\Linear\ImportReport;
use App\Actions\Linear\LinearApi;
use App\Enums\InitiativeStatus;
use App\Enums\LabelGroupType;
use App\Enums\Role;
use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\InitiativeChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\LinearRecord;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->travelTo('2026-01-15 10:00:00');
    Sleep::fake();
    config(['hub.admin.email' => 'ada@example.com']);
    $this->ada = User::factory()->create(['name' => 'Ada Admin', 'email' => 'ada@example.com']);
});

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
        Bringing Linear's teams, labels, projects and issues into the database factory_hub_testing.
        Read from Linear: 3 teams, 5 labels and groups, 0 projects, 0 issues.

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
        Initiatives: 0 made, 0 changed, 0 unchanged, 0 skipped.
        Issues: 0 made, 0 changed, 0 unchanged, 0 skipped.
        Links: 0 made, 0 removed, 0 unchanged.
        Reporters: 0 from a label, 0 from a footer, 0 by default.
        Made by: 0 by Caitlin, 0 by the capture processor, 0 by you.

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
            linearLabel('Sam', ['retiredBy' => ['id' => 'person-1']], 'GRDN', 'group-REPORTER-GRDN'),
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
            ->and($output)->toContain('Labels: 1 made, 0 changed, 0 unchanged, 4 skipped.')
            ->and($output)->toContain('skipped: a label in Reporter (the reporter is a person in Hub)')
            ->and($output)->toContain('skipped: a label in Reporter (retired in Linear)')
            ->and($output)->not->toContain('Robin')
            ->and($output)->not->toContain('Sam')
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

    test('is never named once it is in the Reporter group, on a second run too', function (array $before, array $after, string $line, int $exitCode = 0) {
        importThenChange($before, [linearGroup('Reporter'), ...$after]);

        $output = importFromLinear($exitCode);
        $rows = rowsFromLinear();
        $this->travel(1)->hour();
        $again = importFromLinear($exitCode);

        expect($output)->toContain($line)
            ->and(rowsFromLinear())->toBe($rows);

        foreach ([$output, $again] as $printed) {
            expect($printed)->not->toContain('Zanzibar')
                ->and($printed)->not->toContain('ZANZIBAR')
                ->and($printed)->not->toContain('Quagga');
        }

        if ($exitCode === 0) {
            expect($again)->toEndWith('Nothing changed: Hub already matches Linear.');
        }
    })->with([
        'left as it is' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', group: 'group-Reporter')],
            "Label (a name in Reporter): it's left out now, but not every copy is known to be retired. Left as it is.",
        ],
        'under another name there' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Quagga', ['id' => 'label-Zanzibar'], group: 'group-Reporter')],
            "Label (a name in Reporter): it's left out now, but not every copy is known to be retired. Left as it is.",
        ],
        'retired there' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', ['retiredBy' => ['id' => 'person-1']], group: 'group-Reporter')],
            'changed: (a name in Reporter) (retired)',
        ],
        'with a copy outside it that has changed' => [
            fn (): array => [linearLabel('Zanzibar', team: 'GRDN'), linearLabel('Zanzibar', team: 'SHED')],
            fn (): array => [linearLabel('ZANZIBAR', ['id' => 'label-Zanzibar-GRDN', 'color' => '#111111'], 'GRDN'), linearLabel('Zanzibar', [], 'SHED', 'group-Reporter')],
            'changed: (a name in Reporter) (name, colour)',
        ],
        'with copies outside it that differ' => [
            fn (): array => [],
            fn (): array => [linearLabel('Zanzibar'), linearLabel('Zanzibar', ['color' => '#111111'], 'GRDN'), linearLabel('Zanzibar', [], 'SHED', 'group-Reporter')],
            "Label (a name in Reporter): its copies differ (colour). Used the workspace's.",
        ],
        'with a copy that has another name now' => [
            fn (): array => [linearLabel('Zanzibar', team: 'GRDN'), linearLabel('Zanzibar', team: 'SHED'), linearLabel('prepared')],
            fn (): array => [linearLabel('prepared'), linearLabel('prepared', ['id' => 'label-Zanzibar-GRDN'], 'GRDN'), linearLabel('Zanzibar', [], 'SHED', 'group-Reporter')],
            'Label (a name in Reporter): some of its copies are prepared in Linear now.',
        ],
        'with another label that has its name now' => [
            fn (): array => [linearLabel('ready'), linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', ['id' => 'label-ready']), linearLabel('Quagga', ['id' => 'label-Zanzibar'], group: 'group-Reporter')],
            "Label ready: it's (a name in Reporter) in Linear now. Hub still has this one too.",
        ],
        'with a retired copy outside it' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', group: 'group-Reporter'), linearLabel('zanzibar', ['retiredBy' => ['id' => 'person-1'], 'name' => 'ZANZIBAR'])],
            'skipped: (a name in Reporter) (retired in Linear)',
        ],
        'when a group is refused its name' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', group: 'group-Reporter'), linearGroup('Zanzibar')],
            "Label group (a name in Reporter): There's already a label or group called (a name in Reporter).",
            1,
        ],
        'when it was a group' => [
            fn (): array => [linearGroup('Zanzibar')],
            fn (): array => [linearLabel('Quagga', ['id' => 'group-Zanzibar'], group: 'group-Reporter')],
            "Label group (a name in Reporter): it's left out now, but not every copy is known to be retired. Left as it is.",
        ],
        'when the group of its copy is not given' => [
            fn (): array => [linearLabel('Zanzibar')],
            fn (): array => [linearLabel('Zanzibar', group: 'group-Reporter'), linearLabel('Zanzibar', [], 'SHED', 'group-Nowhere')],
            "Label (a name in Reporter): Its group isn't among the groups Linear gave.",
            1,
        ],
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

    expect(importFromLinear())->toContain("Bringing Linear's teams, labels, projects and issues into the database hub??dry.");
});

/**
 * Import these projects of Linear's, with the teams Garden (GRDN) and Shed (SHED).
 *
 * @param  list<array<string, mixed>>  $projects
 */
function importInitiatives(array $projects, int $exitCode = 0): string
{
    fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed')], projects: $projects);

    return importFromLinear($exitCode);
}

/**
 * Hub's initiatives, as their names by id.
 *
 * @return array<int, string>
 */
function initiativesInHub(string $project = 'GRDN'): array
{
    return Initiative::query()->whereRelation('project', 'key', $project)->orderBy('id')->pluck('name', 'id')->all();
}

function hubInitiative(string $name, string $project = 'GRDN'): Initiative
{
    return Initiative::query()->whereRelation('project', 'key', $project)->where('name', $name)->sole();
}

/**
 * An initiative's history, as the field, the old value and the new one.
 *
 * @return list<array{string, string|null, string|null}>
 */
function initiativeHistory(Initiative $initiative): array
{
    return $initiative->fieldChanges()->get()
        ->map(fn (InitiativeChange $change): array => [$change->field->value, $change->old_value, $change->new_value])
        ->all();
}

describe('Linear\'s projects', function () {
    test('become initiatives in their teams\' projects, with everything printed but their texts', function () {
        $output = importInitiatives([
            linearProject('Pond liner', ['description' => ' Stop the leak. ', 'content' => "# Plan\r\n\r\nDig.\n"], ['GRDN', 'SHED'], 'started'),
            linearProject('New roof', [], ['SHED'], 'completed'),
            linearProject('Old fence', ['trashed' => true]),
        ]);

        expect($output)->toBe(<<<'TEXT'
            Bringing Linear's teams, labels, projects and issues into the database factory_hub_testing.
            Read from Linear: 2 teams, 0 labels and groups, 3 projects, 0 issues.

            Projects: 2 made, 0 changed, 0 unchanged, 0 skipped.
             made: Garden (GRDN)
             made: Shed (SHED)
            Label groups: 0 made, 0 changed, 0 unchanged, 0 skipped.
            Labels: 0 made, 0 changed, 0 unchanged, 0 skipped.
            Initiatives: 3 made, 0 changed, 0 unchanged, 1 skipped.
             made: Pond liner (GRDN)
             made: Pond liner (SHED)
             made: New roof (SHED)
             skipped: Old fence (it's in Linear's trash)
            Issues: 0 made, 0 changed, 0 unchanged, 0 skipped.
            Links: 0 made, 0 removed, 0 unchanged.
            Reporters: 0 from a label, 0 from a footer, 0 by default.
            Made by: 0 by Caitlin, 0 by the capture processor, 0 by you.
            Notes:
             Initiative Pond liner: it's in several teams in Linear (GRDN, SHED), so each of their projects has one.

            Done.
            TEXT);

        $liner = hubInitiative('Pond liner');
        $version = $liner->descriptionVersions()->sole();

        expect($liner->only('summary', 'status', 'description'))->toBe(['summary' => 'Stop the leak.', 'status' => InitiativeStatus::InProgress, 'description' => "# Plan\n\nDig."])
            ->and($liner->actor->is($this->ada))->toBeTrue()
            ->and($liner->created_at->toDateTimeString())->toBe('2025-03-04 05:06:07')
            ->and($liner->updated_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
            ->and($version->only('version', 'body'))->toBe(['version' => 1, 'body' => "# Plan\n\nDig."])
            ->and($version->actor->is($this->ada))->toBeTrue()
            ->and($version->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
            ->and(hubInitiative('New roof', 'SHED')->only('summary', 'description'))->toBe(['summary' => null, 'description' => null])
            ->and(initiativesInHub('SHED'))->toHaveCount(2)
            ->and(InitiativeChange::query()->count())->toBe(0);
        expectASecondRunToChangeNothing();
    });

    test('have the status that their type in Linear stands for', function (string $type, InitiativeStatus $status) {
        importInitiatives([linearProject('Pond liner', status: $type)]);

        expect(hubInitiative('Pond liner')->status)->toBe($status);
        expectASecondRunToChangeNothing();
    })->with([
        ['backlog', InitiativeStatus::Backlog],
        ['planned', InitiativeStatus::Planned],
        ['paused', InitiativeStatus::Planned],
        ['started', InitiativeStatus::InProgress],
        ['completed', InitiativeStatus::Completed],
        ['canceled', InitiativeStatus::Canceled],
    ]);

    test('keep the whole of a long description, and its issue tags show as text', function () {
        $tag = '<issue id="made-up" label="GRDN-1" href="https://example.com/GRDN-1" />';
        $content = "{$tag} 👩\u{200D}🌾\n\n| Job | Link |\n|---|---|\n| Dig | [here](<https://example.com/dig>) |\n\n".str_repeat("- Dig \u{00E9} deeper.  \n", 3000).'The end.';
        importInitiatives([linearProject('Pond liner', ['content' => $content])]);

        $initiative = hubInitiative('Pond liner');
        expect(strlen($content))->toBeGreaterThan(50 * 1024)
            ->and($initiative->description)->toBe($content)
            ->and($initiative->descriptionVersions()->sole()->body)->toBe($content);

        $this->actingAs($this->ada)->get("/initiatives/{$initiative->id}")->assertOk()
            ->assertSee('<issue id=', escape: true)
            ->assertDontSee('<issue', escape: false);
        expectASecondRunToChangeNothing();
    });

    test('are given by their id in Linear and Hub\'s project, without those left out', function () {
        $garden = Project::factory()->create(['key' => 'GRDN']);
        $shed = Project::factory()->create(['key' => 'SHED']);

        $initiatives = app(ImportInitiatives::class)->handle($this->ada, [
            linearProject('Pond liner', teams: ['GRDN', 'SHED', 'ROAD']),
            linearProject('Old fence', ['trashed' => true]),
            linearProject('Kerb', teams: ['ROAD']),
        ], ['team-GRDN' => $garden, 'team-SHED' => $shed], new ImportReport(2, 0, 3));

        expect(array_map(fn (array $each): array => array_map(fn (Initiative $initiative): array => [$initiative->name, $initiative->project_id], $each), $initiatives))->toBe([
            'project-Pond liner' => [$garden->id => ['Pond liner', $garden->id], $shed->id => ['Pond liner', $shed->id]],
        ]);
    });

    test('in a team that Linear did not give are skipped for that team', function () {
        $output = importInitiatives([linearProject('Pond liner', teams: ['GRDN', 'ROAD'])]);

        expect($output)->toContain("skipped: Pond liner (ROAD) (its team isn't among those Linear gave)")
            ->and($output)->toContain('made: Pond liner (GRDN)')
            ->and($output)->not->toContain('Notes:')
            ->and(Initiative::query()->count())->toBe(1);
        expectASecondRunToChangeNothing();
    });

    test('with no team are skipped, and the rest still come', function () {
        $output = importInitiatives([
            linearProject('Pond liner', teams: []),
            linearProject('Old fence', ['trashed' => true], []),
            linearProject('New roof'),
        ]);

        expect($output)->toContain('Initiatives: 1 made, 0 changed, 0 unchanged, 2 skipped.')
            ->and($output)->toContain('skipped: Pond liner (Linear gave no team for it)')
            ->and($output)->toContain("skipped: Old fence (it's in Linear's trash)")
            ->and(array_values(initiativesInHub()))->toBe(['New roof']);
        expectASecondRunToChangeNothing();
    });

    test('gain an initiative with a team, and leave one behind with a note when they lose it', function () {
        importInitiatives([linearProject('Pond liner')]);
        $garden = hubInitiative('Pond liner');

        expect(importInitiatives([linearProject('Pond liner', teams: ['GRDN', 'SHED'])]))->toContain('Initiatives: 1 made, 0 changed, 1 unchanged, 0 skipped.');
        expectASecondRunToChangeNothing();

        $output = importInitiatives([linearProject('Liner', ['id' => 'project-Pond liner'], ['SHED'])]);

        expect($output)->toContain("Initiative Pond liner (GRDN): it isn't in this project's team in Linear any more, or the key can't see it. Left as it is.")
            ->and($garden->fresh()->name)->toBe('Pond liner')
            ->and(initiativesInHub('SHED'))->toHaveCount(1)
            ->and(hubInitiative('Liner', 'SHED')->name)->toBe('Liner');
        expectASecondRunToChangeNothing();
    });

    test('are left alone with a note once they have gone, are in the trash or have no team', function (array $after) {
        importInitiatives([linearProject('Pond liner')]);
        $rows = rowsFromLinear();

        expect(importInitiatives($after))->toContain("Initiative Pond liner (GRDN): it isn't in this project's team in Linear any more, or the key can't see it. Left as it is.")
            ->and(rowsFromLinear())->toBe($rows);
        expectASecondRunToChangeNothing();
    })->with([
        'gone' => [[]],
        'in the trash' => [fn (): array => [linearProject('Pond liner', ['trashed' => true])]],
        'with no team' => [fn (): array => [linearProject('Pond liner', teams: [])]],
    ]);

    test('that Hub has already by name are taken over, in that project only, and Hub\'s others are not mentioned', function () {
        $garden = Project::factory()->create(['key' => 'GRDN']);
        $shed = Project::factory()->create(['key' => 'SHED']);
        $create = app(CreateInitiative::class);
        $same = $create->handle($this->ada, $garden, 'POND liner', 'Mine.', description: 'Old text.');
        $elsewhere = $create->handle($this->ada, $shed, 'Pond liner', 'Mine.');
        $own = $create->handle($this->ada, $garden, 'Made in Hub');
        $this->travel(1)->hour();

        $output = importInitiatives([linearProject('Pond liner', ['description' => 'Stop the leak.', 'content' => 'New text.'], status: 'started')]);

        expect($output)->toContain('changed: Pond liner (GRDN) (name, summary, status, description)')
            ->and($output)->not->toContain('Notes:')
            ->and(hubInitiative('Pond liner')->id)->toBe($same->id)
            ->and(hubInitiative('Pond liner')->created_at->toDateTimeString())->toBe('2026-01-15 10:00:00')
            ->and($same->descriptionVersions()->pluck('body')->all())->toBe(['Old text.', 'New text.'])
            ->and($elsewhere->fresh()->only('name', 'summary', 'updated_at'))->toEqual($elsewhere->only('name', 'summary', 'updated_at'))
            ->and($own->fresh()->only('name', 'updated_at'))->toEqual($own->only('name', 'updated_at'));
        expectASecondRunToChangeNothing();
    });

    test('keep their initiative when they change, and its history shows who changed what', function () {
        importInitiatives([linearProject('Pond liner', ['description' => 'Old.', 'content' => 'Old text.'])]);
        $id = hubInitiative('Pond liner')->id;
        $this->travel(1)->hour();

        $output = importInitiatives([linearProject('Liner', [
            'id' => 'project-Pond liner', 'description' => 'New.', 'content' => 'New text.', 'createdAt' => '2024-01-01T00:00:00.000Z',
        ], status: 'completed')]);

        $liner = hubInitiative('Liner');
        expect($output)->toContain('changed: Liner (GRDN) (name, summary, status, description)')
            ->and($liner->id)->toBe($id)
            ->and($liner->created_at->toDateTimeString())->toBe('2025-03-04 05:06:07')
            ->and(initiativeHistory($liner))->toBe([['name', 'Pond liner', 'Liner'], ['summary', 'Old.', 'New.'], ['status', 'Backlog', 'Completed']])
            ->and($liner->fieldChanges()->get()->every(fn (InitiativeChange $change): bool => $change->actor->is($this->ada)))->toBeTrue()
            ->and($liner->descriptionVersions()->pluck('body')->all())->toBe(['Old text.', 'New text.']);
        expectASecondRunToChangeNothing();
    });

    test('keep their initiative when only the case of their name changes', function () {
        importInitiatives([linearProject('Pond liner')]);
        $id = hubInitiative('Pond liner')->id;

        expect(importInitiatives([linearProject('POND Liner', ['id' => 'project-Pond liner'])]))->toContain('changed: POND Liner (GRDN) (name)')
            ->and(initiativesInHub())->toBe([$id => 'POND Liner']);
        expectASecondRunToChangeNothing();
    });

    test('follow their own ids when they take names from each other', function (array $names, array $renamed, int $extraChanges) {
        $projects = fn (array $names): array => array_map(
            fn (string $name, int $number): array => linearProject($name, ['id' => "project-{$number}", 'description' => "Number {$number}.", 'content' => "Text {$number}."]),
            $names,
            array_keys($names),
        );
        importInitiatives($projects($names));
        $ids = array_keys(initiativesInHub());

        $output = importInitiatives($projects($renamed));

        expect($output)->not->toContain('Being renamed')
            ->and($output)->not->toContain('description')
            ->and(array_slice(initiativesInHub(), 0, count($ids), true))->toBe(array_combine($ids, array_slice($renamed, 0, count($ids))))
            ->and(array_values(initiativesInHub()))->toBe($renamed)
            ->and(Initiative::query()->orderBy('id')->pluck('summary')->all())->toBe(array_map(fn (int $number): string => "Number {$number}.", array_keys($renamed)))
            ->and(DescriptionVersion::query()->count())->toBe(count($renamed))
            // One for each new name, and one more for each circle.
            ->and(InitiativeChange::query()->count())->toBe(count(array_diff_assoc($names, $renamed)) + $extraChanges);
        expectASecondRunToChangeNothing();
    })->with([
        'a swap' => [['one', 'two'], ['TWO', 'one'], 1],
        'a chain' => [['one', 'two', 'three'], ['two', 'three', 'four'], 0],
        'a circle of three' => [['one', 'two', 'three'], ['two', 'three', 'one'], 1],
        'two circles' => [['one', 'two', '3', '4'], ['two', 'one', '4', '3'], 2],
        'a new one taking a name given up' => [['one'], ['two', 'one'], 0],
        'a swap beside a new one taking a name given up' => [['one', 'two', 'three'], ['two', 'one', 'four', 'three'], 1],
    ]);

    test('are refused when a new one wants a name that two others are swapping', function () {
        importInitiatives([linearProject('one', ['id' => 'a']), linearProject('two', ['id' => 'b'])]);

        // The new one comes first, so it waits for the other two, and isn't in their circle.
        $output = importInitiatives([linearProject('one', ['id' => 'c']), linearProject('two', ['id' => 'a']), linearProject('one', ['id' => 'b'])], 1);

        expect($output)->toContain('GRDN already has an initiative called one.')
            ->and($output)->not->toContain('Being renamed')
            ->and(array_values(initiativesInHub()))->toBe(['one', 'two']);
    });

    test('are not refused for a name that a refused one is giving up', function (array $projects) {
        importInitiatives([linearProject('one'), linearProject('two')]);
        $rows = rowsFromLinear();

        $output = importInitiatives($projects, 1);

        expect($output)->toContain('The summary field must not be greater than 255 characters.')
            ->and($output)->not->toContain('already has an initiative')
            ->and($output)->not->toContain('Being renamed')
            ->and(rowsFromLinear())->toBe($rows);
    })->with([
        'to a new one' => [fn (): array => [linearProject('three', ['id' => 'project-one', 'description' => str_repeat('a', 256)]), linearProject('one', ['id' => 'new'])]],
        'to another' => [fn (): array => [linearProject('three', ['id' => 'project-one', 'description' => str_repeat('a', 256)]), linearProject('one', ['id' => 'project-two'])]],
        'in a swap' => [fn (): array => [linearProject('two', ['id' => 'project-one']), linearProject('one', ['id' => 'project-two', 'description' => str_repeat('a', 256)])]],
    ]);

    test('are still refused for a name that a refused one keeps', function () {
        importInitiatives([linearProject('one')]);

        expect(importInitiatives([linearProject('one', ['description' => str_repeat('a', 256)]), linearProject('ONE', ['id' => 'new'])], 1))
            ->toContain('Initiative ONE (GRDN): GRDN already has an initiative called ONE.');
    });

    test('never collide with a name that is only for the time being', function () {
        importInitiatives([linearProject('one', ['id' => 'a']), linearProject('two', ['id' => 'b'])]);
        $id = hubInitiative('one')->id;
        app(CreateInitiative::class)->handle($this->ada, Project::query()->where('key', 'GRDN')->sole(), "being RENAMED {$id}");

        $output = importInitiatives([
            linearProject('two', ['id' => 'a']), linearProject('one', ['id' => 'b']), linearProject("Being renamed {$id}.", ['id' => 'c']),
        ]);

        expect($output)->not->toContain('..')
            ->and(array_values(initiativesInHub()))->toBe(['two', 'one', "being RENAMED {$id}", "Being renamed {$id}."])
            ->and(initiativeHistory(hubInitiative('two')))->toBe([['name', 'one', "Being renamed {$id}.."], ['name', "Being renamed {$id}..", 'two']]);
        expectASecondRunToChangeNothing();
    });

    test('are refused with nothing saved when Hub cannot take one', function (array $before, array $after, string $problem) {
        importInitiatives($before);
        app(CreateInitiative::class)->handle($this->ada, Project::query()->where('key', 'GRDN')->sole(), 'Made in Hub');
        $rows = rowsFromLinear();

        $output = importInitiatives($after, 1);

        expect($output)->toContain($problem)
            ->and($output)->toContain('Nothing was saved')
            ->and($output)->not->toContain('Done.')
            ->and($output)->not->toContain('Zanzibar')
            ->and(rowsFromLinear())->toBe($rows);

        // On the same answers it's refused again, in the same words.
        $this->travel(1)->hour();
        expect(importFromLinear(1))->toBe($output)
            ->and(rowsFromLinear())->toBe($rows);
    })->with([
        'a name that one made in Hub has' => [
            fn (): array => [linearProject('one')],
            fn (): array => [linearProject('made in hub', ['id' => 'project-one'])],
            'Initiative made in hub (GRDN): GRDN already has an initiative called made in hub.',
        ],
        'a name that one left behind has' => [
            fn (): array => [linearProject('one'), linearProject('two')],
            fn (): array => [linearProject('two', ['id' => 'project-one'])],
            'Initiative two (GRDN): GRDN already has an initiative called two.',
        ],
        'two of one name in a team' => [
            [],
            fn (): array => [linearProject('one'), linearProject('ONE')],
            'Initiative ONE (GRDN): GRDN already has an initiative called ONE.',
        ],
        'a long name' => [
            [],
            fn (): array => [linearProject(str_repeat('a', 256), ['id' => 'long', 'description' => 'Zanzibar'])],
            'The name field must not be greater than 255 characters.',
        ],
        'a long summary' => [
            [],
            fn (): array => [linearProject('one', ['description' => str_repeat('Zanzibar ', 40)])],
            'Initiative one (GRDN): The summary field must not be greater than 255 characters.',
        ],
        'a summary of two lines, in a circle' => [
            fn (): array => [linearProject('one'), linearProject('two')],
            fn (): array => [linearProject('two', ['id' => 'project-one', 'description' => "Zanzibar\nZanzibar"]), linearProject('one', ['id' => 'project-two'])],
            'Initiative two (GRDN): A summary is one line.',
        ],
    ]);

    test('are made again when their initiative has gone from Hub', function () {
        importInitiatives([linearProject('Pond liner')]);
        hubInitiative('Pond liner')->delete();

        expect(importInitiatives([linearProject('Liner', ['id' => 'project-Pond liner'])]))->toContain('made: Liner (GRDN)')
            ->and(LinearRecord::idsOf(Initiative::class))->toBe(['project-Pond liner/team-GRDN' => hubInitiative('Liner')->id]);
        expectASecondRunToChangeNothing();
    });

    test('that come back do not take the initiative that another has become', function () {
        importInitiatives([linearProject('Pond liner', ['id' => 'a'])]);
        $id = hubInitiative('Pond liner')->id;

        importInitiatives([linearProject('Pond liner', ['id' => 'b'])]);
        expect(LinearRecord::idsOf(Initiative::class))->toBe(['b/team-GRDN' => $id]);
        expectASecondRunToChangeNothing();

        importInitiatives([linearProject('Old liner', ['id' => 'a']), linearProject('Pond liner', ['id' => 'b'])]);
        expect(hubInitiative('Pond liner')->id)->toBe($id)
            ->and(hubInitiative('Old liner')->id)->not->toBe($id);
        expectASecondRunToChangeNothing();
    });

    test('follow their team when it becomes another of Hub\'s projects', function () {
        fakeLinear([linearTeam('GRDN', 'Garden')], projects: [linearProject('Pond liner'), linearProject('New roof')]);
        importFromLinear();
        $old = hubInitiative('Pond liner');
        $roof = hubInitiative('New roof');

        // Another team has the key now, and with it the project, and has a project of its own called New roof.
        fakeLinear([linearTeam('YARD', 'Garden', 'team-GRDN'), linearTeam('GRDN', 'Greens', 'team-2')], projects: [
            linearProject('Pond liner'),
            linearProject('New roof'),
            linearProject('New roof', ['id' => 'other', 'teams' => ['nodes' => [['id' => 'team-2', 'key' => 'GRDN']], 'pageInfo' => ['hasNextPage' => false]]]),
        ]);

        expect(importFromLinear())->toContain("Initiative Pond liner (GRDN): it's Pond liner (YARD) now. Hub still has this one too.")
            ->and(array_values(initiativesInHub('YARD')))->toBe(['Pond liner', 'New roof'])
            ->and(initiativesInHub())->toBe([$old->id => 'Pond liner', $roof->id => 'New roof'])
            ->and(LinearRecord::idsOf(Initiative::class))->toEqual([
                'project-Pond liner/team-GRDN' => hubInitiative('Pond liner', 'YARD')->id,
                'project-New roof/team-GRDN' => hubInitiative('New roof', 'YARD')->id,
                'other/team-2' => $roof->id,
            ]);
        expectASecondRunToChangeNothing();
    });

    test('win over edits made in Hub since, which stay in the history', function () {
        importInitiatives([linearProject('Pond liner', ['description' => 'Stop the leak.', 'content' => 'Dig.'], status: 'started')]);
        $initiative = hubInitiative('Pond liner');
        app(ChangeInitiative::class)->handle($this->ada, $initiative, 'Lining', 'Mine.', InitiativeStatus::Canceled);
        $initiative->refresh();
        app(UpdateInitiative::class)->handle($this->ada, $initiative, $initiative->textFingerprint(), 'Lining', 'Mine.', 'My text.');

        expect(importFromLinear())->toContain('changed: Pond liner (GRDN) (name, summary, status, description)')
            ->and($initiative->fresh()->only('name', 'summary', 'status', 'description'))
            ->toBe(['name' => 'Pond liner', 'summary' => 'Stop the leak.', 'status' => InitiativeStatus::InProgress, 'description' => 'Dig.'])
            ->and($initiative->descriptionVersions()->pluck('body')->all())->toBe(['Dig.', 'My text.', 'Dig.']);
        expectASecondRunToChangeNothing();
    });

    test('need the person in HUB_ADMIN_EMAIL, and other problems are still listed', function (?string $address) {
        config(['hub.admin.email' => $address]);
        fakeLinear([linearTeam('GRDN', 'Garden')], [linearLabel('ready', ['color' => 'red'])], projects: [linearProject('Pond liner')]);

        $output = importFromLinear(1);

        expect($output)->toContain("Nobody in Hub has the address in HUB_ADMIN_EMAIL, and what's brought in needs someone who made it (docs/linear-import.md).")
            ->and($output)->toContain('Label ready: A colour is # followed by six hex digits')
            ->and($output)->not->toContain('example.com')
            ->and(array_filter(rowsFromLinear()))->toBe([]);
    })->with(['not set' => null, 'empty' => '', 'nobody\'s' => 'nobody@example.com']);

    test('are all read before anything is saved, and a failure on their second page saves nothing', function () {
        $saved = [];
        fakeLinear(
            [linearTeam('GRDN', 'Garden')],
            [linearLabel('ready')],
            function (string $list, int $page) use (&$saved) {
                $saved[] = Project::query()->count();

                return $list === 'projects' && $page === 2 ? Http::response(['errors' => [['message' => 'Zanzibar']]]) : null;
            },
            [linearProject('one'), linearProject('two'), linearProject('three')],
        );

        $output = importFromLinear(1);

        expect($output)->toContain("Linear didn't give what Hub asked for (200).")
            ->and($output)->not->toContain('Zanzibar')
            ->and($saved)->toBe([0, 0, 0, 0])
            ->and(array_filter(rowsFromLinear()))->toBe([]);
    });

    test('keep their texts out of the output and the log, even when the database quotes them', function () {
        $quoted = false;
        // As if a rule had let it through: the database refuses it and quotes the whole row.
        Event::listen('eloquent.creating: '.Initiative::class, function (Initiative $initiative): void {
            $initiative->name = str_repeat('a', 300);
        });
        DB::connection()->beforeExecuting(function (string $query, array $bindings) use (&$quoted): void {
            $quoted = $quoted || (str_starts_with($query, 'insert into "initiatives"') && in_array('Zanzibar', $bindings, true));
        });
        $output = '';
        $logged = loggedWithArguments(function () use (&$output): void {
            $output = importInitiatives([linearProject('Pond liner', ['description' => 'Zanzibar', 'content' => 'Zanzibar'])], 1);
        });

        expect($quoted)->toBeTrue()
            ->and($output)->toContain('The database refused it (QueryException).')
            ->and($output)->not->toContain('Zanzibar')
            ->and($logged)->toBe([])
            ->and(array_filter(rowsFromLinear()))->toBe([]);
    });

    test('keep their texts out of the trace of an error nobody expected', function (string $model, string $action) {
        importInitiatives([linearProject('Pond liner', ['description' => 'Old.', 'content' => 'Old.'])]);
        $rows = rowsFromLinear();
        fakeLinear([linearTeam('GRDN', 'Garden'), linearTeam('SHED', 'Shed')], projects: [
            linearProject('Pond liner', ['description' => 'Zanzibar', 'content' => 'Zanzibar'], ['GRDN', 'SHED']),
        ]);
        Event::listen("eloquent.creating: {$model}", fn () => throw new RuntimeException('Broken.'));

        // Only the initiative in the shed is new.
        if ($action === CreateInitiative::class) {
            Initiative::query()->sole()->delete();
        }

        $logged = loggedWithArguments(fn () => rescue(fn () => app(ImportFromLinear::class)->handle()));

        expect($logged)->toHaveCount(1)
            ->and($logged[0])->toContain("{$action}->handle(")
            ->and($logged[0])->not->toContain('Zanzibar');

        if ($action !== CreateInitiative::class) {
            expect(rowsFromLinear())->toBe($rows);
        }
    })->with([
        'a new one' => [DescriptionVersion::class, CreateInitiative::class],
        'a new version' => [DescriptionVersion::class, UpdateInitiative::class],
        'a change' => [InitiativeChange::class, UpdateInitiative::class],
    ]);

    test('a refusal that nothing caught is still a problem', function () {
        Event::listen('eloquent.creating: '.LinearRecord::class, fn () => throw ValidationException::withMessages(['record' => 'Not today.']));

        $output = importInitiatives([linearProject('Pond liner')], 1);

        expect($output)->toContain('Not today.')
            ->and($output)->not->toContain('Done.')
            ->and(array_filter(rowsFromLinear()))->toBe([]);
    });
});

test('the guide\'s command adds the person an import needs', function () {
    $this->ada->delete();
    expect(preg_match("/tinker --execute '([^']*AddPerson[^']*)'/", (string) file_get_contents(base_path('docs/linear-import.md')), $matches))->toBe(1);

    expect(Artisan::call('tinker', ['--execute' => $matches[1]]))->toBe(0)
        ->and(User::query()->sole()->only('email', 'role'))->toBe(['email' => 'ada@example.com', 'role' => Role::Admin])
        ->and(importInitiatives([linearProject('Pond liner')]))->toContain('made: Pond liner (GRDN)');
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
