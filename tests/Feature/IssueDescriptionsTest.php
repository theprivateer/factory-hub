<?php

use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\PatchIssueDescription;
use App\Contracts\Actor;
use App\Models\DescriptionVersion;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.com']);
    $this->program = Program::factory()->create(['name' => 'Factory']);
    $this->project = Project::factory()->create();

    $this->create = fn (?string $description = 'The widget is broken.', ?Actor $actor = null): Issue => app(CreateIssue::class)
        ->handle($actor ?? $this->person, $this->project, $this->person, 'Fix the widget', $description);

    $this->rewrite = fn (Issue $issue, int $version, ?string $description, ?Actor $actor = null): Issue => app(ChangeIssueDescription::class)
        ->handle($actor ?? $this->person, $issue, $version, $description);

    $this->patch = fn (Issue $issue, string $old, string $new, ?Actor $actor = null): Issue => app(PatchIssueDescription::class)
        ->handle($actor ?? $this->person, $issue, $old, $new);

    // Each version of an issue's description, as stored.
    $this->history = fn (Issue $issue): array => $issue->descriptionVersions()->get()
        ->map(fn (DescriptionVersion $version): array => [
            $version->version,
            $version->body,
            $version->actor->actorName(),
        ])->all();

    // The errors an edit is refused with, after checking that it saved nothing.
    $this->refusal = function (Issue $issue, Closure $edit): array {
        $before = $issue->fresh();
        $history = ($this->history)($issue);

        $this->travel(1)->hours();

        try {
            $edit();
        } catch (ValidationException $exception) {
            expect($issue->fresh()->description)->toBe($before->description)
                ->and($issue->fresh()->updated_at->equalTo($before->updated_at))->toBeTrue()
                ->and(($this->history)($issue))->toBe($history);

            return $exception->errors();
        }

        $this->fail('The edit was accepted.');
    };
});

test("creating an issue keeps version 1 with its text, at the issue's creation time", function () {
    $issue = ($this->create)();

    $version = $issue->descriptionVersions()->sole();

    expect(($this->history)($issue))->toBe([[1, 'The widget is broken.', 'Test Person']])
        ->and($version->created_at->equalTo($issue->fresh()->created_at))->toBeTrue()
        ->and($version->issue->id)->toBe($issue->id);
});

test("version 1 of an issue a program made for a person is the program's", function () {
    $issue = ($this->create)(actor: $this->program);

    expect($issue->descriptionVersions()->sole())
        ->actor_type->toBe('program')
        ->actor_id->toBe($this->program->id)
        ->and($issue->reporter_id)->toBe($this->person->id);
});

test('an issue made with no description keeps an empty version 1, after one is added too', function () {
    $issue = ($this->create)(null);

    expect(($this->history)($issue))->toBe([[1, null, 'Test Person']]);

    ($this->rewrite)($issue, 1, 'Now there is one.', $this->program);

    expect(($this->history)($issue))->toBe([[1, null, 'Test Person'], [2, 'Now there is one.', 'Factory']]);
});

test('each edit keeps the version before it, with its own actor and time', function () {
    $this->freezeSecond();
    $issue = ($this->create)('First.');
    $created = now();

    $this->travel(1)->hours();
    ($this->rewrite)($issue, 1, 'Second.');
    $second = now();

    $this->travel(1)->hours();
    $issue = ($this->rewrite)($issue, 2, 'Third.', $this->program);
    $third = now();

    expect(($this->history)($issue))->toBe([
        [1, 'First.', 'Test Person'],
        [2, 'Second.', 'Test Person'],
        [3, 'Third.', 'Factory'],
    ])
        ->and($issue->descriptionVersions->map(fn (DescriptionVersion $version) => $version->created_at->toDateTimeString())->all())
        ->toBe([$created->toDateTimeString(), $second->toDateTimeString(), $third->toDateTimeString()])
        ->and($issue->description)->toBe('Third.')
        ->and($issue->updated_at->toDateTimeString())->toBe($third->toDateTimeString());
});

test('clearing a description keeps an empty version', function () {
    $issue = ($this->create)('Something.');

    $issue = ($this->rewrite)($issue, 1, '');

    expect($issue->description)->toBeNull()
        ->and(($this->history)($issue))->toBe([[1, 'Something.', 'Test Person'], [2, null, 'Test Person']]);
});

test("an edit that doesn't change the text keeps nothing", function (?string $original, ?string $edited) {
    $issue = ($this->create)($original);
    $before = $issue->fresh()->updated_at;

    $this->travel(1)->hours();
    $issue = ($this->rewrite)($issue, 1, $edited, $this->program);

    expect($issue->descriptionVersions()->count())->toBe(1)
        ->and($issue->updated_at->equalTo($before))->toBeTrue();
})->with([
    'the same text' => ["One.\nTwo.", "One.\nTwo."],
    'whitespace at the ends' => ['One.', "\n  One.  \n\n"],
    'Windows line endings' => ["One.\nTwo.", "One.\r\nTwo."],
    'old Mac line endings' => ["One.\nTwo.", "One.\rTwo."],
    'created with Windows line endings' => ["One.\r\nTwo.", "One.\nTwo."],
    'still no description, as null' => [null, null],
    'still no description, as nothing' => [null, ''],
    'still no description, as spaces' => [null, '   '],
]);

test('null bytes are removed on creating and changing, since Postgres refuses them', function () {
    $issue = ($this->create)("\0One.\0 Two.");
    ($this->rewrite)($issue, 1, "One. Two.\0");
    ($this->rewrite)($issue, 1, "One.\0 Three. \0");

    expect(($this->history)($issue))->toBe([[1, 'One. Two.', 'Test Person'], [2, 'One. Three.', 'Test Person']]);
});

test('a change only to spaces inside the text is kept', function () {
    $issue = ($this->create)("One.\nTwo.");

    $issue = ($this->rewrite)($issue, 1, "One.  \nTwo.");

    expect($issue->description)->toBe("One.  \nTwo.")
        ->and($issue->descriptionVersions()->count())->toBe(2);
});

test('a patch is kept as one version holding the whole new text', function () {
    $issue = ($this->create)("## Steps\n\nPress the button.\n\n## Notes\n\nNone.");

    $issue = ($this->patch)($issue, "Press the button.\r\n", "Press the button twice.\r\n", $this->program);

    $new = "## Steps\n\nPress the button twice.\n\n## Notes\n\nNone.";

    expect($issue->description)->toBe($new)
        ->and($issue->descriptionVersions()->count())->toBe(2)
        ->and(($this->history)($issue)[1])->toBe([2, $new, 'Factory']);

    $issue = ($this->patch)($issue, 'twice', 'twice');

    expect($issue->descriptionVersions()->count())->toBe(2);
});

test("a patch that doesn't fit is refused", function (?string $description, string $old, string $message) {
    $issue = ($this->create)($description);

    $errors = ($this->refusal)($issue, fn () => ($this->patch)($issue, $old, 'New.'));

    expect(array_keys($errors))->toBe(['description'])
        ->and($errors['description'][0])->toContain($message);
})->with([
    'empty old text' => ['One.', '', "can't be empty"],
    'text not found' => ['One.', 'Two.', "isn't in the description"],
    'text found twice' => ['One. One.', 'One.', 'appears 2 times'],
    'no description' => [null, 'One.', "isn't in the description"],
    'dashes that overlap' => ['One --- two.', '--', 'appears 2 times'],
    'blank lines that overlap' => ["One.\n\n\nTwo.", "\n\n", 'appears 2 times'],
    'three overlapping matches' => ['aaaa', 'aa', 'appears 3 times'],
    'multibyte text that overlaps' => ['Wait ——— here.', '——', 'appears 2 times'],
]);

test('a patch that matches once goes through beside similar text', function (string $description, string $old, string $patched) {
    $issue = ($this->create)($description);

    expect(($this->patch)($issue, $old, 'New')->description)->toBe($patched);
})->with([
    'a longer run of dashes beside a shorter one' => ['A -- B --- C', '---', 'A -- B New C'],
    'multibyte text beside part of itself' => ['é — éé — é 🎉', 'éé', 'é — New — é 🎉'],
]);

test('a patch from an out-of-date copy applies to the current text, keeping the other edit', function () {
    $issue = ($this->create)("Alpha.\n\nBravo.");
    $stale = Issue::query()->findOrFail($issue->id);

    ($this->rewrite)($issue, 1, "Alpha, changed.\n\nBravo.");
    $patched = ($this->patch)($stale, 'Bravo.', 'Bravo, patched.', $this->program);

    expect($patched->description)->toBe("Alpha, changed.\n\nBravo, patched.")
        ->and($patched->descriptionVersions()->count())->toBe(3);
});

test("filling an issue doesn't change its description", function () {
    $issue = ($this->create)('Original.');

    $issue->update(['description' => 'Slipped past the history.']);

    expect($issue->fresh()->description)->toBe('Original.')
        ->and($issue->descriptionVersions()->count())->toBe(1);
});

test('versions are numbered separately for each issue, with no number twice on one', function () {
    $first = ($this->create)('One.');
    $second = ($this->create)('Two.');
    ($this->rewrite)($first, 1, 'One, again.');
    ($this->rewrite)($second, 1, 'Two, again.');

    expect($first->descriptionVersions()->pluck('version')->all())->toBe([1, 2])
        ->and($second->descriptionVersions()->pluck('version')->all())->toBe([1, 2]);

    expect(fn () => DB::table('description_versions')->insert([
        'issue_id' => $first->id,
        'version' => 2,
        'actor_type' => 'user',
        'actor_id' => $this->person->id,
    ]))->toThrow(UniqueConstraintViolationException::class);
});

test('the migration gives issues that already exist their version 1', function () {
    $this->travel(-3)->days();
    $empty = Issue::factory()->create(['description' => null]);
    $byProgram = Issue::factory()->by($this->program)->create(['description' => 'Already here.']);
    $this->travelBack();

    $migration = require database_path('migrations/2026_12_27_062321_create_description_versions_table.php');
    $migration->down();
    $migration->up();

    foreach ([$empty, $byProgram] as $issue) {
        $version = $issue->descriptionVersions()->sole();

        expect($version->version)->toBe(1)
            ->and($version->body)->toBe($issue->description)
            ->and($version->actor_type)->toBe($issue->actor_type)
            ->and($version->actor_id)->toBe($issue->actor_id)
            ->and($version->created_at->equalTo($issue->fresh()->created_at))->toBeTrue();
    }
});

test('a rewrite from an out-of-date copy is refused', function () {
    $issue = ($this->create)('Original.');
    ($this->rewrite)($issue, 1, 'Their edit.', $this->program);

    $errors = ($this->refusal)($issue, fn () => ($this->rewrite)($issue, 1, 'My edit.'));

    expect($errors)->toBe(['version' => ['The description has changed since you opened it.']]);

    expect(($this->rewrite)($issue, 2, 'My edit.')->description)->toBe('My edit.');
});

test('an out-of-date number is refused whatever the text', function () {
    $issue = ($this->create)('Original.');
    ($this->rewrite)($issue, 1, 'Changed.');

    $sameAsCurrent = ($this->refusal)($issue, fn () => ($this->rewrite)($issue, 1, 'Changed.'));

    ($this->rewrite)($issue, 2, 'Original.');

    $changedAndBack = ($this->refusal)($issue, fn () => ($this->rewrite)($issue, 1, 'My edit.'));

    expect($sameAsCurrent)->toBe(['version' => ['The description has changed since you opened it.']])
        ->and($changedAndBack)->toBe($sameAsCurrent);
});

test("a number that doesn't exist yet is refused", function () {
    $issue = ($this->create)('Original.');
    ($this->rewrite)($issue, 1, 'Second.');
    ($this->rewrite)($issue, 2, 'Third.');

    $errors = ($this->refusal)($issue, fn () => ($this->rewrite)($issue, 7, 'My edit.'));

    expect($errors)->toBe(['version' => ["The description has no version 7: it's at version 3."]]);
});

test('an issue with no versions is at version 0', function () {
    $issue = Issue::factory()->create(['description' => 'From the factory.']);

    expect($issue->currentDescriptionVersion())->toBe(0)
        ->and($issue->latestDescriptionVersion)->toBeNull();

    $errors = ($this->refusal)($issue, fn () => ($this->rewrite)($issue, 1, 'My edit.'));

    expect($errors)->toBe(['version' => ["The description has no version 1: it's at version 0."]]);

    ($this->rewrite)($issue, 0, 'My edit.');

    expect(($this->history)($issue))->toBe([[1, 'My edit.', 'Test Person']]);

    $patched = ($this->patch)(Issue::factory()->create(['description' => 'From the factory.']), 'factory', 'patch');

    expect(($this->history)($patched))->toBe([[1, 'From the patch.', 'Test Person']]);
});

test('the latest version gives the text and number to edit from, after each change', function () {
    $issue = ($this->create)('One.');

    expect($issue->latestDescriptionVersion)
        ->version->toBe(1)
        ->body->toBe('One.');

    $issue = ($this->rewrite)($issue, 1, 'Two.');

    expect($issue->latestDescriptionVersion)
        ->version->toBe(2)
        ->body->toBe('Two.');

    $issue = ($this->patch)($issue, 'Two', 'Three');

    expect($issue->latestDescriptionVersion)
        ->version->toBe(3)
        ->body->toBe('Three.');

    $issue = ($this->rewrite)($issue, $issue->latestDescriptionVersion->version, 'Four.');

    expect($issue->latestDescriptionVersion->version)->toBe(4);
});
