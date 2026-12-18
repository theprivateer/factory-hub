<?php

use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Initiatives\UpdateInitiative;
use App\Enums\InitiativeStatus;
use App\Models\Initiative;
use App\Models\Project;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
});

test('an initiative is made with any of its statuses', function (InitiativeStatus $status) {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.', $status, 'A **long** description.');

    $this->assertDatabaseHas('initiatives', [
        'project_id' => $this->project->id,
        'name' => 'Search',
        'summary' => 'Find anything.',
        'status' => $status->value,
        'description' => 'A **long** description.',
    ]);
    expect($initiative->fresh()->status)->toBe($status)
        ->and($initiative->project->is($this->project))->toBeTrue()
        ->and($this->project->initiatives()->pluck('id')->all())->toBe([$initiative->id]);
})->with(InitiativeStatus::cases());

test('an initiative starts in the backlog', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search');

    expect($initiative->fresh())
        ->status->toBe(InitiativeStatus::Backlog)
        ->summary->toBeNull()
        ->description->toBeNull();
});

test('a name is required, and trimmed', function () {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, '   ')))->toHaveKey('name')
        ->and(app(CreateInitiative::class)->handle($this->project, '  Search  ')->name)->toBe('Search');
});

test('a name is unique in its project, ignoring case, but can be used in another', function () {
    app(CreateInitiative::class)->handle($this->project, 'Search');

    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, 'SEARCH')))
        ->toBe(['name' => ['HUB already has an initiative called SEARCH.']]);

    app(CreateInitiative::class)->handle(Project::factory()->create(), 'Search');

    expect(Initiative::query()->count())->toBe(2);
});

test('the database refuses a name that differs only in case in the same project', function () {
    Initiative::factory()->inProject($this->project)->create(['name' => 'Search']);

    expect(fn () => Initiative::factory()->inProject($this->project)->create(['name' => 'search']))
        ->toThrow(QueryException::class);
});

test('a summary is trimmed, and an empty one is null', function () {
    expect(app(CreateInitiative::class)->handle($this->project, 'One', '  Find anything.  ')->summary)->toBe('Find anything.')
        ->and(app(CreateInitiative::class)->handle($this->project, 'Two', '   ')->summary)->toBeNull();
});

test('a summary is one line of up to 255 characters', function (string $summary) {
    expect(refusal(fn () => app(CreateInitiative::class)->handle($this->project, 'Search', $summary)))->toHaveKey('summary');
    expect(Initiative::query()->count())->toBe(0);
})->with([
    'too long' => str_repeat('a', 256),
    'a line break' => "First line\nsecond line",
    'a carriage return' => "First line\rsecond line",
]);

test('updating changes each field, and an initiative keeps its own name', function () {
    $initiative = app(CreateInitiative::class)->handle($this->project, 'Search', 'Find anything.');

    app(UpdateInitiative::class)->handle($initiative, 'search', 'Find everything.', InitiativeStatus::InProgress, 'Now with **filters**.');

    expect($initiative->fresh())
        ->name->toBe('search')
        ->summary->toBe('Find everything.')
        ->status->toBe(InitiativeStatus::InProgress)
        ->description->toBe('Now with **filters**.');

    app(UpdateInitiative::class)->handle($initiative, 'search', null, InitiativeStatus::Completed, '');

    expect($initiative->fresh())
        ->summary->toBeNull()
        ->description->toBeNull()
        ->status->toBe(InitiativeStatus::Completed);
});

test("updating can't take another initiative's name in the project, or a summary with a line break", function () {
    app(CreateInitiative::class)->handle($this->project, 'Search');
    $other = app(CreateInitiative::class)->handle($this->project, 'Labels');

    expect(refusal(fn () => app(UpdateInitiative::class)->handle($other, ' search ', null, InitiativeStatus::Planned, null)))
        ->toHaveKey('name')
        ->and(refusal(fn () => app(UpdateInitiative::class)->handle($other, 'Labels', "One\nTwo", InitiativeStatus::Planned, null)))
        ->toHaveKey('summary')
        ->and($other->fresh()->name)->toBe('Labels');
});
