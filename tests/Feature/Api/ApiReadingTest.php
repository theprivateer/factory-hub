<?php

use App\Models\Issue;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->shed = Project::factory()->create(['key' => 'SHED', 'name' => 'Shed']);
    $this->token = mcpToken();
    $this->person = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);
    $this->issues = fn (int $count, array $attributes = [], ?Project $project = null) => Issue::factory()
        ->inProject($project ?? $this->project)->count($count)
        ->create(['reporter_id' => $this->person->id, 'actor_id' => $this->person->id, ...$attributes]);
    $this->find = fn (array $arguments) => askApi($this->token, 'GET', 'issues?'.http_build_query($arguments));
});

test('the projects are what list_projects gives', function () {
    $given = askApi($this->token, 'GET', 'projects')->assertOk()->json();

    expect($given)->toBe(toolData($this->token, 'list_projects'))
        ->and(array_column($given['projects'], 'key'))->toBe(['HUB', 'SHED'])
        ->and($given['statuses'])->toHaveCount(8);
});

test('the labels are what list_labels gives', function () {
    Label::factory()->inGroup(LabelGroup::factory()->pickOne()->create(['name' => 'Type']))->create(['name' => 'Bug']);
    Label::factory()->create(['name' => 'agent-ready']);
    Label::factory()->retired()->create(['name' => 'old']);

    $given = askApi($this->token, 'GET', 'labels')->assertOk()->json();

    expect($given)->toBe(toolData($this->token, 'list_labels'))
        ->and(array_column($given['groups'][0]['labels'], 'name'))->toBe(['Bug'])
        ->and(array_column($given['ungrouped'], 'name'))->toBe(['agent-ready']);
});

test('issues by their ids, with those there are none of', function () {
    ($this->issues)(3);
    ($this->issues)(1, project: $this->shed);
    toolData($this->token, 'update_issue', ['id' => 'HUB-3', 'duplicate_of' => 'HUB-1']);

    $given = ($this->find)(['ids' => ['hub-03', ' Shed-1 ', 'HUB-2', 'HUB-2', 'hub-99', 'NOPE-1', 'HUB-99999999999999999999']])->assertOk()->json();

    expect(array_keys($given))->toBe(['total', 'issues', 'missing_ids'])
        ->and($given['total'])->toBe(3)
        ->and(array_column($given['issues'], 'id'))->toBe(['HUB-2', 'HUB-3', 'SHED-1'])
        ->and(array_keys($given['issues'][0]))->toBe(['id', 'title', 'status', 'status_type', 'url', 'priority', 'labels', 'created_at'])
        ->and([$given['issues'][1]['status'], $given['issues'][1]['status_type']])->toBe(['Duplicate', 'duplicate'])
        ->and($given['missing_ids'])->toBe(['HUB-99', 'NOPE-1', 'HUB-99999999999999999999']);
});

test('50 ids can be asked for at once, and not 51', function () {
    ($this->issues)(50);
    $ids = array_map(fn (int $number): string => "HUB-{$number}", range(1, 51));

    ($this->find)(['ids' => array_slice($ids, 0, 50)])->assertOk()->assertJsonCount(50, 'issues')->assertJsonPath('total', 50);
    // One given twice counts once.
    ($this->find)(['ids' => [...array_slice($ids, 0, 50), 'hub-1']])->assertOk();
    ($this->find)(['ids' => $ids])->assertUnprocessable()->assertJsonValidationErrors('ids');
});

test('issues by their exact title, in a project and since a time', function () {
    $this->travelTo('2026-12-17 23:00:00');
    ($this->issues)(1, ['title' => 'The kettle leaks']);
    $this->travelTo('2026-12-18 01:00:00');
    ($this->issues)(1, ['title' => 'The kettle leaks']);
    ($this->issues)(1, ['title' => 'The kettle leaks'], $this->shed);
    ($this->issues)(1, ['title' => 'the kettle leaks']);
    $found = fn (array $arguments): array => array_column(($this->find)(['title' => ' The kettle leaks ', ...$arguments])->assertOk()->json('issues'), 'id');

    expect($found([]))->toBe(['HUB-1', 'HUB-2', 'SHED-1'])
        ->and($found(['project' => ' hub ']))->toBe(['HUB-1', 'HUB-2'])
        ->and($found(['created_since' => '2026-12-18']))->toBe(['HUB-2', 'SHED-1'])
        // http_build_query() encodes the + as %2B.
        ->and($found(['created_since' => '2026-12-18T12:00:00+11:00']))->toBe(['HUB-2', 'SHED-1'])
        ->and($found(['created_since' => '2026-12-18T09:59:00+11:00']))->toBe(['HUB-1', 'HUB-2', 'SHED-1'])
        ->and($found(['created_since' => '2026-12-18T01:00:01Z']))->toBe([])
        ->and($found(['ids' => ['HUB-1', 'HUB-3']]))->toBe(['HUB-1']);

    // Unencoded, a + is read as a space.
    askApi($this->token, 'GET', 'issues?title=x&created_since=2026-12-18T12:00:00+11:00')
        ->assertUnprocessable()
        ->assertJsonPath('errors.created_since.0', 'created_since is a date, such as 2026-12-18, or a time with its zone, such as 2026-12-18T09:30:00Z. In a URL, write a + as %2B, or use Z.');
});

test('when more than 50 match, the oldest 50 are given and total says how many', function () {
    ($this->issues)(51, ['title' => 'The kettle leaks']);

    $given = ($this->find)(['title' => 'The kettle leaks'])->assertOk()->json();

    expect($given['total'])->toBe(51)
        ->and($given['issues'])->toHaveCount(50)
        ->and($given['issues'][0]['id'])->toBe('HUB-1')
        ->and($given['issues'][49]['id'])->toBe('HUB-50')
        ->and($given['missing_ids'])->toBe([]);
});

test('arguments that are wrong are refused', function (string $query, string $argument) {
    askApi($this->token, 'GET', "issues?{$query}", headers: ['Accept' => 'text/html'])
        ->assertUnprocessable()
        ->assertHeader('Content-Type', 'application/json')
        ->assertJsonValidationErrors($argument);
})->with([
    'neither ids nor a title' => ['', 'ids'],
    'only a project' => ['project=HUB', 'ids'],
    'a blank id' => ['ids[]=', 'ids'],
    'ids that are blank' => ['ids=', 'ids'],
    'ids that are not a list' => ['ids=HUB-1', 'ids'],
    'ids with names' => ['ids[a]=HUB-1', 'ids'],
    'ids in lists' => ['ids[0][]=HUB-1', 'ids'],
    'text that is not an id' => ['ids[]=HUB-1&ids[]=kettle', 'ids'],
    'a blank title' => ['title=', 'title'],
    'a title of spaces' => ['title=%20%20', 'title'],
    'a title of a null byte' => ['title=%00', 'title'],
    'a title in a list' => ['title[]=a', 'title'],
    'an unknown project' => ['title=a&project=NOPE', 'project'],
    'a blank project' => ['title=a&project=', 'project'],
    'a bad date' => ['title=a&created_since=2026-02-30', 'created_since'],
    'a time with no zone' => ['title=a&created_since=2026-12-18T09:30:00', 'created_since'],
    'a blank date' => ['title=a&created_since=', 'created_since'],
    'an argument not taken' => ['title=a&status=Done', 'status'],
    'one only the tool takes' => ['title=a&sort=newest', 'sort'],
    'a title that is not UTF-8' => ['title=%FF', 'argument'],
    'a project that is not UTF-8' => ['title=a&project=%FF', 'argument'],
    'an id that is not UTF-8' => ['ids[]=%FF', 'argument'],
    'a name that is not UTF-8' => ['%FF=1', 'argument'],
    'a name in a list that is not UTF-8' => ['ids[%FF]=HUB-1', 'argument'],
]);

test('the other reading routes take no arguments', function (string $address) {
    askApi($this->token, 'GET', "{$address}?project=HUB")
        ->assertUnprocessable()
        ->assertJsonPath('errors.project.0', 'There\'s no "project" here. This takes no arguments.');
    askApi($this->token, 'GET', "{$address}?q=%FF")->assertUnprocessable();
})->with(['projects', 'labels']);

test('as many queries are made for 50 issues as for one', function () {
    $label = Label::factory()->inGroup(LabelGroup::factory()->create())->create();
    ($this->issues)(50)->each(fn (Issue $issue) => $issue->labels()->attach($label));

    $count = function (int $issues): int {
        $queries = 0;
        DB::listen(function () use (&$queries): void {
            $queries++;
        });
        DB::flushQueryLog();
        ($this->find)(['ids' => array_map(fn (int $number): string => "HUB-{$number}", range(1, $issues))])->assertJsonCount($issues, 'issues');

        return $queries;
    };

    // Each listener stays, so the first count is taken before the second is added.
    $forOne = $count(1);
    $forFifty = $count(50);

    expect($forFifty)->toBe($forOne);
});
