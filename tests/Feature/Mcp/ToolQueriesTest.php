<?php

use App\Enums\IssueLinkType;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueLink;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Upload;
use Illuminate\Support\Facades\DB;

/**
 * The queries a call makes.
 *
 * @param  array<string, mixed>  $arguments
 * @return list<string>
 */
function queriesFor(string $token, string $tool, array $arguments = []): array
{
    // The first call of a test can do more, such as recording the token's use.
    toolData($token, $tool, $arguments);

    DB::flushQueryLog();
    DB::enableQueryLog();
    toolData($token, $tool, $arguments);
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

beforeEach(function () {
    $this->freezeTime();
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->token = mcpToken();
});

function linkTo(Issue $issue, IssueLinkType $type, Issue $other): void
{
    [$from, $to, $stored] = $type->asStored($issue->id, $other->id);
    $link = new IssueLink(['issue_id' => $from, 'related_issue_id' => $to, 'type' => $stored]);
    $link->setActor(Program::query()->sole())->save();
}

test('get_issue makes no more queries for twenty of everything than for one, and reads no other description', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create();
    $parent = Issue::factory()->inProject($this->project)->create();
    $issue = Issue::factory()->inProject($this->project)->create(['parent_id' => $parent->id, 'initiative_id' => $initiative->id, 'description' => '']);
    $original = Issue::factory()->inProject($this->project)->create();
    linkTo($issue, IssueLinkType::DuplicateOf, $original);

    $add = function () use ($issue): void {
        foreach ([IssueLinkType::Related, IssueLinkType::Blocks, IssueLinkType::BlockedBy, IssueLinkType::DuplicatedBy] as $type) {
            linkTo($issue, $type, Issue::factory()->create());
        }

        Issue::factory()->create(['parent_id' => $issue->id]);
        $issue->labels()->attach(Label::factory()->inGroup(LabelGroup::factory()->create())->create());
        Comment::factory()->for($issue)->by(Program::query()->sole())->create();
        $issue->pullRequests()->attach(PullRequest::factory()->create());
        $issue->forceFill(['description' => $issue->description.' /uploads/'.Upload::factory()->create()->id])->save();
    };

    $add();
    $one = queriesFor($this->token, 'get_issue', ['id' => 'HUB-2']);

    foreach (range(2, 20) as $i) {
        $add();
    }

    $twenty = queriesFor($this->token, 'get_issue', ['id' => 'HUB-2']);

    expect($twenty)->toHaveCount(count($one));

    // Only the issue asked for is read whole.
    $wholeIssues = array_filter($twenty, fn (string $query): bool => preg_match('/^select (\*|"issues"\.\*) from "issues"/', $query) === 1);
    expect($wholeIssues)->toHaveCount(1);
});

test('list_issues makes no more queries for twenty issues or ids than for one, and reads no description', function () {
    $add = function (): Issue {
        $issue = Issue::factory()->create();
        $issue->labels()->attach(Label::factory()->inGroup(LabelGroup::factory()->create())->create());

        return $issue;
    };
    $ids = [$add()->identifier()];
    $one = queriesFor($this->token, 'list_issues');
    $oneId = queriesFor($this->token, 'list_issues', ['ids' => $ids]);

    foreach (range(2, 20) as $i) {
        $ids[] = $add()->identifier();
    }

    $twenty = queriesFor($this->token, 'list_issues');
    $twentyIds = queriesFor($this->token, 'list_issues', ['ids' => $ids]);

    expect(toolData($this->token, 'list_issues', ['ids' => $ids])['total'])->toBe(20)
        ->and($twenty)->toHaveCount(count($one))
        ->and($twentyIds)->toHaveCount(count($oneId));

    $reading = array_filter([...$twenty, ...$twentyIds], fn (string $query): bool => str_contains($query, 'description')
        && str_contains($query, 'from "issues"') || preg_match('/^select (\*|"issues"\.\*) from "issues"/', $query) === 1);
    expect($reading)->toBe([]);
});

test('update_issue makes no more queries on an issue with twenty links, labels and comments than with one', function () {
    $issue = Issue::factory()->inProject($this->project)->create();
    $add = function () use ($issue): void {
        foreach ([IssueLinkType::Related, IssueLinkType::Blocks, IssueLinkType::BlockedBy, IssueLinkType::DuplicatedBy] as $type) {
            linkTo($issue, $type, Issue::factory()->create());
        }

        $issue->labels()->attach(Label::factory()->inGroup(LabelGroup::factory()->create())->create());
        Comment::factory()->for($issue)->by(Program::query()->sole())->create();
    };
    // Each call is a change, which queriesFor()'s second call wouldn't be.
    $queries = function (string $status): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        expect(toolData($this->token, 'update_issue', ['id' => 'HUB-1', 'status' => $status, 'comment' => "Now {$status}."])['changes'])->toHaveCount(2);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $add();
    $queries('Todo');
    $one = $queries('In Progress');

    foreach (range(2, 20) as $i) {
        $add();
    }

    expect($queries('In Review'))->toBe($one);
});

test('a status named more than once is bound once', function (string $tool, array $once, array $repeated) {
    expect(queriesFor($this->token, $tool, $repeated))->toBe(queriesFor($this->token, $tool, $once));
})->with([
    'search_issues' => ['search_issues', ['query' => 'kettle', 'statuses' => ['Todo']], ['query' => 'kettle', 'statuses' => ['Todo', 'Todo', 'Todo']]],
    'list_issues' => ['list_issues', ['statuses' => ['Todo']], ['statuses' => ['Todo', 'Todo']]],
    'a status type' => ['list_issues', ['status_types' => ['unstarted']], ['status_types' => ['unstarted', 'unstarted']]],
    'a status and its type' => ['list_issues', ['statuses' => ['Todo']], ['statuses' => ['Todo'], 'status_types' => ['unstarted']]],
]);

test('initiative lists read no description', function (string $tool, array $arguments, string $table) {
    $initiative = Initiative::factory()->inProject($this->project)->create(['id' => 1]);
    Issue::factory()->inProject($this->project)->create(['initiative_id' => $initiative->id]);

    $whole = array_values(array_filter(
        queriesFor($this->token, $tool, $arguments),
        fn (string $query): bool => preg_match("/^select (\\* from \"{$table}\"|\"{$table}\"\\.\\*)/", $query) === 1,
    ));

    expect($whole)->toBe([]);
})->with([
    "get_initiative's issues" => ['get_initiative', ['id' => 1], 'issues'],
    'list_initiatives' => ['list_initiatives', [], 'initiatives'],
]);

test('lists make no more queries for twenty than for one', function (string $tool, array $arguments, string $listed, Closure $add) {
    // For the tools that read one thing's list.
    Issue::factory()->inProject($this->project)->create(['title' => 'Plain']);
    Initiative::factory()->inProject($this->project)->create(['id' => 1, 'description' => '']);

    // How many the reply has, so that both counts are known to be of something.
    $given = fn (): int => count(data_get(toolData($this->token, $tool, $arguments), $listed));
    $before = $given();

    $add($this->project);
    $one = queriesFor($this->token, $tool, $arguments);
    expect($given())->toBe($before + 1);

    foreach (range(2, 20) as $i) {
        $add($this->project);
    }

    expect(queriesFor($this->token, $tool, $arguments))->toHaveCount(count($one))
        ->and($given())->toBe($before + 20);
})->with([
    'comments, each with its own author and file' => ['list_comments', ['issue' => 'HUB-1'], 'comments', function (Project $project): void {
        $issue = Issue::query()->firstOrFail();
        Comment::factory()->for($issue)->by(Program::factory()->create())->create(['body' => '/uploads/'.Upload::factory()->create()->id]);
    }],
    'search results, each in its own project' => ['search_issues', ['query' => 'kettle'], 'results', fn (Project $project) => Issue::factory()->create(['title' => 'Kettle'])],
    'projects' => ['list_projects', [], 'projects', fn (Project $project) => Project::factory()->create()],
    'labels, each in its own group' => ['list_labels', [], 'groups', fn (Project $project) => Label::factory()->inGroup(LabelGroup::factory()->create())->create()],
    'initiatives, each in its own project' => ['list_initiatives', [], 'initiatives', function (Project $project): void {
        $initiative = Initiative::factory()->create();
        Issue::factory()->create(['project_id' => $initiative->project_id, 'initiative_id' => $initiative->id]);
    }],
    "an initiative's issues and files" => ['get_initiative', ['id' => 1], 'issues', function (Project $project): void {
        $initiative = Initiative::query()->findOrFail(1);
        Issue::factory()->inProject($project)->create(['initiative_id' => $initiative->id]);
        $initiative->forceFill(['description' => $initiative->description.' /uploads/'.Upload::factory()->create()->id])->save();
    }],
]);
