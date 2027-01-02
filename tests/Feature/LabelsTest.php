<?php

use App\Actions\Labels\CreateLabel;
use App\Actions\Labels\CreateLabelGroup;
use App\Actions\Labels\EnsureLabelsCanBeAdded;
use App\Actions\Labels\RetireLabel;
use App\Actions\Labels\UpdateLabel;
use App\Actions\Labels\UpdateLabelGroup;
use App\Enums\LabelGroupType;
use App\Models\Label;
use App\Models\LabelGroup;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LabelSeeder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

test('creating a group and labels in and outside it stores their details', function () {
    $group = app(CreateLabelGroup::class)->handle('Type', LabelGroupType::PickOne, '#95A2B3', 'What kind of issue.');
    $inGroup = app(CreateLabel::class)->handle('Bug', '#EB5757', 'It is broken.', $group);
    $outside = app(CreateLabel::class)->handle('agent-ready', '#000000');

    $this->assertDatabaseHas('label_groups', [
        'name' => 'Type', 'type' => 'pick_one', 'colour' => '#95A2B3', 'description' => 'What kind of issue.',
    ]);
    $this->assertDatabaseHas('labels', [
        'name' => 'Bug', 'colour' => '#EB5757', 'description' => 'It is broken.', 'label_group_id' => $group->id,
    ]);
    $this->assertDatabaseHas('labels', ['name' => 'agent-ready', 'label_group_id' => null]);
    expect($inGroup->group->is($group))->toBeTrue()
        ->and($outside->group)->toBeNull()
        ->and($group->isPickOne())->toBeTrue();
});

test('a colour is upper-cased', function () {
    app(CreateLabelGroup::class)->handle('Type', LabelGroupType::PickAny, '#bb87fc');
    app(CreateLabel::class)->handle('Bug', '#bb87fc');

    $this->assertDatabaseHas('label_groups', ['name' => 'Type', 'colour' => '#BB87FC']);
    $this->assertDatabaseHas('labels', ['name' => 'Bug', 'colour' => '#BB87FC']);
});

test('a bad colour is refused', function (string $colour) {
    $label = refusal(fn () => app(CreateLabel::class)->handle('Bug', $colour));
    $group = refusal(fn () => app(CreateLabelGroup::class)->handle('Type', LabelGroupType::PickOne, $colour));

    expect($label)->toHaveKey('colour')
        ->and($group)->toHaveKey('colour');
    $this->assertDatabaseCount('labels', 0);
    $this->assertDatabaseCount('label_groups', 0);
})->with(['5E6AD2', '#5E6AD', '#GGGGGG', 'red', '']);

test('a bad colour gets a friendly message', function () {
    $errors = refusal(fn () => app(CreateLabel::class)->handle('Bug', 'red'));

    expect($errors['colour'])->toBe(['A colour is # followed by six hex digits, such as #5E6AD2.']);
});

test('a name is required and trimmed, and an empty description is stored as null', function () {
    $errors = refusal(fn () => app(CreateLabel::class)->handle('   ', '#000000'));
    expect($errors)->toHaveKey('name');

    app(CreateLabel::class)->handle('  Bug  ', '#000000', '   ');
    app(CreateLabelGroup::class)->handle(' Type ', LabelGroupType::PickOne, '#000000', '');

    $this->assertDatabaseHas('labels', ['name' => 'Bug', 'description' => null]);
    $this->assertDatabaseHas('label_groups', ['name' => 'Type', 'description' => null]);
});

test('names are unique across labels and groups, ignoring case', function () {
    app(CreateLabelGroup::class)->handle('Type', LabelGroupType::PickOne, '#000000');
    app(CreateLabel::class)->handle('Bug', '#000000');

    $attempts = [
        fn () => app(CreateLabel::class)->handle('bug', '#000000'),
        fn () => app(CreateLabel::class)->handle('Type', '#000000'),
        fn () => app(CreateLabelGroup::class)->handle('BUG', LabelGroupType::PickAny, '#000000'),
        fn () => app(CreateLabelGroup::class)->handle('type', LabelGroupType::PickAny, '#000000'),
    ];

    foreach ($attempts as $attempt) {
        expect(refusal($attempt))->toHaveKey('name');
    }

    $this->assertDatabaseCount('labels', 1);
    $this->assertDatabaseCount('label_groups', 1);
});

test('the name clash message names the taken name', function () {
    app(CreateLabel::class)->handle('Bug', '#000000');

    $errors = refusal(fn () => app(CreateLabel::class)->handle('bug', '#000000'));

    expect($errors['name'])->toBe(["There's already a label or group called bug."]);
});

test('changing a label or a group stores its new details, tidied', function () {
    $group = app(CreateLabelGroup::class)->handle('Type', LabelGroupType::PickOne, '#000000', 'What kind of issue.');
    $label = app(CreateLabel::class)->handle('Bug', '#000000', 'It is broken.');

    app(UpdateLabelGroup::class)->handle($group, ' Kind ', LabelGroupType::PickAny, '#bb87fc', ' ');
    app(UpdateLabel::class)->handle($label, ' Fault ', '#bb87fc', ' It broke. ', $group);

    expect($group->fresh()->only('name', 'type', 'colour', 'description'))
        ->toBe(['name' => 'Kind', 'type' => LabelGroupType::PickAny, 'colour' => '#BB87FC', 'description' => null])
        ->and($label->fresh()->only('name', 'colour', 'description', 'label_group_id'))
        ->toBe(['name' => 'Fault', 'colour' => '#BB87FC', 'description' => 'It broke.', 'label_group_id' => $group->id]);

    app(UpdateLabel::class)->handle($label, 'Fault', '#BB87FC', null, null);

    expect($label->fresh()->only('description', 'label_group_id'))->toBe(['description' => null, 'label_group_id' => null]);
});

test('changing a label or a group follows the rules for making one', function () {
    // The same id in each table, so that leaving one out of the check can't leave out the other.
    $group = LabelGroup::factory()->create(['id' => 900, 'name' => 'Type']);
    $label = Label::factory()->create(['id' => 900, 'name' => 'Bug']);
    Label::factory()->create(['name' => 'Feature']);
    LabelGroup::factory()->create(['name' => 'Area']);
    $changeLabel = fn (string $name, string $colour = '#000000', ?string $description = null): array => refusal(
        fn () => app(UpdateLabel::class)->handle($label, $name, $colour, $description, null),
    );
    $changeGroup = fn (string $name, string $colour = '#000000', ?string $description = null): array => refusal(
        fn () => app(UpdateLabelGroup::class)->handle($group, $name, LabelGroupType::PickOne, $colour, $description),
    );

    foreach ([$changeLabel, $changeGroup] as $change) {
        expect($change('feature'))->toBe(['name' => ["There's already a label or group called feature."]])
            ->and($change('AREA'))->toBe(['name' => ["There's already a label or group called AREA."]])
            ->and($change(' '))->toHaveKey('name')
            ->and($change('Other', 'red'))->toBe(['colour' => ['A colour is # followed by six hex digits, such as #5E6AD2.']])
            ->and($change('Other', '#000000', str_repeat('a', 5001)))->toHaveKey('description');
    }

    expect($changeLabel('type'))->toHaveKey('name')
        ->and($changeGroup('bug'))->toHaveKey('name')
        ->and($label->fresh()->name)->toBe('Bug')
        ->and($group->fresh()->name)->toBe('Type');
});

test('a label or a group can be given its own name in another case', function () {
    $group = LabelGroup::factory()->create(['name' => 'Type']);
    $label = Label::factory()->create(['name' => 'Bug']);

    app(UpdateLabelGroup::class)->handle($group, 'TYPE', $group->type, $group->colour, null);
    app(UpdateLabel::class)->handle($label, 'BUG', $label->colour, null, null);

    expect($group->fresh()->name)->toBe('TYPE')
        ->and($label->fresh()->name)->toBe('BUG');
});

test('the database refuses names that differ only in case', function () {
    Label::factory()->create(['name' => 'Bug']);
    LabelGroup::factory()->create(['name' => 'Type']);

    // Each in a transaction of its own: a statement that fails on Postgres ends the whole one it's in, so the second
    // would be refused whatever its name.
    expect(fn () => DB::transaction(fn () => Label::factory()->create(['name' => 'bug'])))
        ->toThrow(UniqueConstraintViolationException::class)
        ->and(fn () => DB::transaction(fn () => LabelGroup::factory()->create(['name' => 'TYPE'])))
        ->toThrow(UniqueConstraintViolationException::class);
});

test('retiring a label keeps it, hides it from active labels, and keeps its name taken', function () {
    $label = Label::factory()->create(['name' => 'Live provider']);
    $other = Label::factory()->create();

    app(RetireLabel::class)->handle($label);
    $firstRetiredAt = $label->fresh()->retired_at;

    expect($label->fresh()->isRetired())->toBeTrue()
        ->and(Label::query()->active()->pluck('id')->all())->toBe([$other->id])
        ->and(Label::query()->count())->toBe(2);

    $this->travel(1)->hour();
    app(RetireLabel::class)->handle($label->fresh());

    expect($label->fresh()->retired_at->equalTo($firstRetiredAt))->toBeTrue()
        ->and(refusal(fn () => app(CreateLabel::class)->handle('live provider', '#000000')))->toHaveKey('name');
});

describe('adding labels to an issue', function () {
    beforeEach(function () {
        $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
        $platform = LabelGroup::factory()->pickAny()->create(['name' => 'Platform']);

        $this->bug = Label::factory()->inGroup($type)->create(['name' => 'Bug']);
        $this->feature = Label::factory()->inGroup($type)->create(['name' => 'Feature']);
        $this->web = Label::factory()->inGroup($platform)->create(['name' => 'Web']);
        $this->ios = Label::factory()->inGroup($platform)->create(['name' => 'iOS']);
        $this->agentReady = Label::factory()->create(['name' => 'agent-ready']);
    });

    test('a label from a pick-one group the issue has none of passes', function () {
        $current = new Collection([$this->web, $this->agentReady]);

        expect(refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle($current, new Collection([$this->bug]))))
            ->toBe([]);
    });

    test('a second label from a pick-one group is refused, naming the group', function () {
        $errors = refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection([$this->bug]),
            new Collection([$this->feature]),
        ));

        expect($errors['labels'])->toBe(['An issue can have only one Type label: Bug and Feature.']);
    });

    test('two labels from a pick-one group added together are refused', function () {
        $errors = refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection,
            new Collection([$this->bug, $this->feature]),
        ));

        expect($errors)->toHaveKey('labels');
    });

    test('any number from a pick-any group passes', function () {
        expect(refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection,
            new Collection([$this->web, $this->ios]),
        )))->toBe([]);
    });

    test('adding a label the issue already has passes', function () {
        expect(refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection([$this->bug]),
            new Collection([$this->bug]),
        )))->toBe([]);
    });

    test('a retired label is refused', function () {
        $retired = Label::factory()->retired()->create(['name' => 'Live provider']);

        $errors = refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection,
            new Collection([$retired]),
        ));

        expect($errors['labels'])->toBe(["Live provider is retired and can't be added."]);
    });

    test('a retired label already on the issue passes, and still blocks a second from its group', function () {
        app(RetireLabel::class)->handle($this->bug);
        $bug = $this->bug->fresh();

        expect(refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
            new Collection([$bug]),
            new Collection([$bug]),
        )))->toBe([])
            ->and(refusal(fn () => app(EnsureLabelsCanBeAdded::class)->handle(
                new Collection([$bug]),
                new Collection([$this->feature]),
            )))->toHaveKey('labels');
    });
});

test('the seeder makes the groups and labels', function () {
    $this->seed(LabelSeeder::class);

    expect(LabelGroup::query()->count())->toBe(3)
        ->and(Label::query()->count())->toBe(25)
        ->and(LabelGroup::query()->where('name', 'Type')->first()->type)->toBe(LabelGroupType::PickOne)
        ->and(LabelGroup::query()->where('name', 'Platform')->first()->type)->toBe(LabelGroupType::PickAny)
        ->and(LabelGroup::query()->where('name', 'Area')->first()->type)->toBe(LabelGroupType::PickAny);

    $bug = Label::query()->where('name', 'Bug')->first();
    expect($bug->group->name)->toBe('Type')
        ->and($bug->colour)->toBe('#EB5757')
        ->and($bug->description)->toBe("Something that used to work, or should work, doesn't.");

    $calendar = Label::query()->where('name', 'Calendar')->first();
    expect($calendar->group->name)->toBe('Area')
        ->and($calendar->colour)->toBe('#4CB782')
        ->and($calendar->description)->toBeNull();

    $agentReady = Label::query()->where('name', 'agent-ready')->first();
    expect($agentReady->label_group_id)->toBeNull()
        ->and($agentReady->colour)->toBe('#000000');

    expect(Label::query()->whereNull('label_group_id')->count())->toBe(7)
        ->and(LabelGroup::query()->where('name', 'Reporter')->exists())->toBeFalse()
        ->and(Label::query()->whereIn('name', ['Emily', 'Tamsyn', 'Phil', 'Live provider', 'Slice candidate'])->exists())->toBeFalse();
});

test('running the seeder twice changes nothing', function () {
    $this->seed(LabelSeeder::class);
    $this->seed(LabelSeeder::class);

    expect(LabelGroup::query()->count())->toBe(3)
        ->and(Label::query()->count())->toBe(25);
});

test('the database seeder includes the labels', function () {
    $this->seed(DatabaseSeeder::class);

    expect(LabelGroup::query()->count())->toBe(3)
        ->and(Label::query()->count())->toBe(25);
});

test('a retired seeded label stays retired when the seeder runs again', function () {
    $this->seed(LabelSeeder::class);
    $label = Label::query()->where('name', 'Bug')->first();
    app(RetireLabel::class)->handle($label);

    $this->seed(LabelSeeder::class);

    expect($label->fresh()->isRetired())->toBeTrue();
});
