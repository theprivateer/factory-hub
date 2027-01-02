<?php

use App\Actions\Issues\CreateIssue;
use App\Actions\Projects\CreateProject;
use App\Actions\Projects\UpdateProject;
use App\Enums\IssueStatus;
use App\Models\Project;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;

test('creating a project stores its name and key and starts the issue counter at 0', function () {
    $project = app(CreateProject::class)->handle('Caitlin', 'CTLN');

    $this->assertDatabaseHas('projects', ['name' => 'Caitlin', 'key' => 'CTLN', 'last_issue_number' => 0]);
    expect($project->fresh()->hasIssues())->toBeFalse();
});

test('a key is upper-cased and trimmed', function () {
    app(CreateProject::class)->handle('Caitlin', ' ctln ');

    $this->assertDatabaseHas('projects', ['key' => 'CTLN']);
});

test('a name is trimmed when a project is created or updated', function () {
    $project = app(CreateProject::class)->handle(' Caitlin ', 'CTLN');

    expect($project->name)->toBe('Caitlin');

    app(UpdateProject::class)->handle($project, '  Hub  ', 'CTLN');

    expect($project->fresh()->name)->toBe('Hub');
    expect(refusal(fn () => app(CreateProject::class)->handle('   ', 'HUB')))->toHaveKey('name');
});

test('valid keys are accepted', function (string $key) {
    expect(app(CreateProject::class)->handle('Project', $key)->key)->toBe($key);
})->with(['HUB', 'CTLN', 'AB', 'A1B2C']);

test('invalid keys are refused with an error on the key', function (string $key) {
    $errors = refusal(fn () => app(CreateProject::class)->handle('Project', $key));

    expect($errors)->toHaveKey('key');
    $this->assertDatabaseCount('projects', 0);
})->with(['too short' => 'A', 'too long' => 'ABCDEF', 'starts with a digit' => '1AB', 'hyphen' => 'AB-C', 'space' => 'A B', 'empty' => '']);

test('a duplicate key is refused, even when it differs only in case', function () {
    Project::factory()->create(['key' => 'CTLN']);

    expect(refusal(fn () => app(CreateProject::class)->handle('Other', 'CTLN')))->toHaveKey('key')
        ->and(refusal(fn () => app(CreateProject::class)->handle('Other', 'ctln')))->toHaveKey('key');
    $this->assertDatabaseCount('projects', 1);
});

test('a name is required', function () {
    expect(refusal(fn () => app(CreateProject::class)->handle('', 'HUB')))->toHaveKey('name');
});

test('a project without issues can change its key and its name', function () {
    $project = Project::factory()->create(['key' => 'OLD']);

    app(UpdateProject::class)->handle($project, 'New name', 'new');

    expect($project->fresh())->name->toBe('New name')->key->toBe('NEW');
});

test('a project with issues can be renamed but its key cannot change', function () {
    $project = Project::factory()->withIssues()->create(['name' => 'Old', 'key' => 'OLD']);

    app(UpdateProject::class)->handle($project, 'Renamed', 'OLD');
    $errors = refusal(fn () => app(UpdateProject::class)->handle($project, 'Renamed again', 'NEW'));

    expect($errors)->toHaveKey('key')
        ->and($project->fresh())->name->toBe('Renamed')->key->toBe('OLD');
});

test('changing the key of a project with issues directly on the model throws', function () {
    $project = Project::factory()->withIssues()->create(['key' => 'OLD']);

    $project->key = 'NEW';

    expect(fn () => $project->save())->toThrow(LogicException::class);
    expect($project->fresh()->key)->toBe('OLD');
});

test("a project loaded before its first issue was made still can't change its key", function () {
    $project = Project::factory()->create(['key' => 'OLD']);
    $stale = Project::query()->find($project->id);

    $person = User::factory()->create(['email' => 'person@example.com']);

    app(CreateIssue::class)->handle($person, $project, $person, 'The first issue');

    expect($stale->hasIssues())->toBeFalse()
        ->and(refusal(fn () => app(UpdateProject::class)->handle($stale, 'Renamed', 'NEW')))
        ->toBe(['key' => ["A project's key can't change once it has issues."]])
        ->and($project->fresh()->key)->toBe('OLD');
});

test('updating a project to its own unchanged key passes the unique rule', function () {
    $project = Project::factory()->create(['key' => 'SAME']);

    app(UpdateProject::class)->handle($project, 'Renamed', 'same');

    expect($project->fresh())->name->toBe('Renamed')->key->toBe('SAME');
});

test('the last issue number can be raised, from what the database has, and never goes down', function () {
    $project = Project::factory()->create();
    $stale = Project::query()->findOrFail($project->id);
    $this->travel(1)->hour();

    expect($project->raiseLastIssueNumber(40))->toBeTrue()
        ->and($project->last_issue_number)->toBe(40)
        ->and($project->isDirty())->toBeFalse();
    $raised = $project->fresh();
    $this->travel(1)->hour();

    foreach ([40, 12] as $number) {
        expect($stale->raiseLastIssueNumber($number))->toBeFalse()
            ->and($stale->last_issue_number)->toBe(40)
            ->and($project->fresh()->getAttributes())->toBe($raised->getAttributes());
    }

    expect($stale->allocateIssueNumber())->toBe(41);
});

test('every project has the same statuses, in order', function () {
    [$first, $second] = Project::factory()->count(2)->create();

    expect($first->statuses())->toBe(IssueStatus::cases())
        ->and($second->statuses())->toBe(IssueStatus::cases())
        ->and($first->statuses()[0])->toBe(IssueStatus::Triage)
        ->and(last($first->statuses()))->toBe(IssueStatus::Duplicate);
});

test('the seeder makes the six projects and running it twice adds nothing', function () {
    $this->seed(DatabaseSeeder::class);
    $users = User::count();
    $this->seed(DatabaseSeeder::class);

    expect(Project::count())->toBe(6)
        ->and(User::count())->toBe($users)
        ->and(Project::orderBy('key')->pluck('name', 'key')->all())->toBe([
            'CTLN' => 'Caitlin',
            'FAC' => 'Software Factory',
            'HUB' => 'Hub',
            'SEC' => 'Second Brain',
            'SUB' => 'Subworthy',
            'WEB' => 'Website',
        ]);
});
