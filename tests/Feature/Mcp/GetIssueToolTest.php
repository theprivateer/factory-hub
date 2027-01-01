<?php

use App\Actions\Issues\AddComment;
use App\Actions\Issues\ChangeIssueDescription;
use App\Actions\Issues\CreateIssue;
use App\Actions\Issues\LinkIssues;
use App\Enums\IssueLinkType;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Enums\PullRequestState;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\PullRequest;
use App\Models\Upload;
use App\Models\User;
use Laravel\Passport\ClientRepository;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->token = mcpToken();
});

/**
 * @return array<string, mixed>
 */
function summaryOf(Issue $issue): array
{
    $issue->refresh()->load('project');

    return [
        'id' => $issue->identifier(),
        'title' => $issue->title,
        'status' => $issue->status->label(),
        'status_type' => $issue->status->type()->value,
        'url' => url("/issues/{$issue->identifier()}"),
    ];
}

test('an issue comes with every field filled, for a program and for a person', function () {
    $reports = Program::factory()->create(['name' => 'Reports']);
    $factory = Program::query()->where('name', 'Factory')->sole();
    $ada = User::factory()->create(['name' => 'Ada Member']);
    $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round', 'status' => 'in_progress']);
    $upload = Upload::factory()->create(['name' => 'shot.png', 'size' => 48211]);
    $this->project->forceFill(['last_issue_number' => 11])->save();
    $description = "It drips.\n\n![shot.png](/uploads/{$upload->id})";

    $issue = Issue::factory()->inProject($this->project)->by($reports)->create([
        'title' => 'The kettle leaks',
        'description' => $description,
        'priority' => IssuePriority::High,
        'reporter_id' => $ada->id,
        'initiative_id' => $initiative->id,
    ]);
    $child = Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create(['title' => 'Descale it', 'parent_id' => $issue->id]);
    $issue->labels()->attach([
        Label::factory()->inGroup($type)->create(['name' => 'Bug'])->id,
        Label::factory()->create(['name' => 'ready'])->id,
    ]);

    $issue->pullRequests()->attach([
        PullRequest::factory()->create([
            'number' => 7, 'title' => 'Stop the leak', 'state' => PullRequestState::Merged,
            'url' => 'https://github.example.com/example/demo/pull/7',
        ])->id => ['fixes' => true],
        PullRequest::factory()->create([
            'repository_id' => 1002, 'repository_name' => 'example/demo-app', 'number' => 3, 'title' => 'Show the leak',
            'state' => PullRequestState::Draft, 'url' => 'https://github.example.com/example/demo-app/pull/3',
        ])->id => ['fixes' => false],
    ]);

    $this->travelTo('2026-12-29 08:00:00');
    $issue->recordStatus(IssueStatus::InProgress, $factory);
    app(AddComment::class)->handle($factory, $issue, 'Picked up.');
    $this->travelTo('2026-12-30 09:00:00');
    app(AddComment::class)->handle($factory, $issue, 'Still going.');

    $expected = [
        'id' => 'HUB-12',
        'url' => url('/issues/HUB-12'),
        'project' => ['key' => 'HUB', 'name' => 'Hub'],
        'title' => 'The kettle leaks',
        'description' => $description,
        'description_version' => 0,
        'status' => 'In Progress',
        'status_type' => 'started',
        'priority' => 'High',
        'reporter' => ['name' => 'Ada Member'],
        'created_by' => ['type' => 'program', 'name' => 'Reports'],
        'last_worked_on_by' => ['type' => 'program', 'name' => 'Factory'],
        'labels' => [['name' => 'Bug', 'group' => 'Type'], ['name' => 'ready', 'group' => null]],
        'initiative' => ['id' => $initiative->id, 'name' => 'Tea round', 'status' => 'In Progress', 'url' => url("/initiatives/{$initiative->id}")],
        'parent' => null,
        'sub_issues' => [summaryOf($child)],
        'links' => ['related' => [], 'blocks' => [], 'blocked_by' => [], 'duplicate_of' => [], 'duplicated_by' => []],
        'pull_requests' => [
            ['repo' => 'example/demo', 'number' => 7, 'title' => 'Stop the leak', 'state' => 'merged', 'url' => 'https://github.example.com/example/demo/pull/7', 'fixes' => true],
            ['repo' => 'example/demo-app', 'number' => 3, 'title' => 'Show the leak', 'state' => 'draft', 'url' => 'https://github.example.com/example/demo-app/pull/3', 'fixes' => false],
        ],
        'files' => [['id' => $upload->id, 'name' => 'shot.png', 'mime_type' => 'image/png', 'size' => 48211, 'url' => url("/uploads/{$upload->id}")]],
        'branch' => 'feature/hub-12-the-kettle-leaks',
        'comment_count' => 2,
        'created_at' => '2026-12-28T09:00:00Z',
        'updated_at' => '2026-12-30T09:00:00Z',
        'started_at' => '2026-12-29T08:00:00Z',
        'completed_at' => null,
    ];

    $result = askHubTool($this->token, 'get_issue', ['id' => 'HUB-12'])->assertOk()->json('result');

    expect($result['isError'])->toBeFalse()
        ->and($result['content'])->toHaveCount(2)
        ->and($result['content'][0]['text'])->toBe('HUB-12: The kettle leaks. In Progress, High, reported by Ada Member. 2 comments.')
        ->and($result['structuredContent'])->toBe($expected)
        ->and(json_decode($result['content'][1]['text'], true))->toBe($expected);

    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $person = User::factory()->create()->createToken('Laptop', ['mcp:use'])->accessToken;

    expect(toolData($person, 'get_issue', ['id' => 'HUB-12']))->toBe($expected);
});

test('an issue with nothing filled in has every field, empty', function () {
    $ada = User::factory()->create(['name' => 'Ada Member']);
    $issue = Issue::factory()->inProject($this->project)->by($ada)->create(['title' => 'Bare', 'description' => null, 'reporter_id' => $ada->id]);

    $result = askHubTool($this->token, 'get_issue', ['id' => 'HUB-1'])->json('result');

    expect($result['content'][0]['text'])->toBe('HUB-1: Bare. Triage, No priority, reported by Ada Member. 0 comments.')
        ->and($result['structuredContent'])->toBe([
            'id' => 'HUB-1',
            'url' => url('/issues/HUB-1'),
            'project' => ['key' => 'HUB', 'name' => 'Hub'],
            'title' => 'Bare',
            'description' => null,
            'description_version' => 0,
            'status' => 'Triage',
            'status_type' => 'triage',
            'priority' => 'No priority',
            'reporter' => ['name' => 'Ada Member'],
            'created_by' => ['type' => 'person', 'name' => 'Ada Member'],
            'last_worked_on_by' => null,
            'labels' => [],
            'initiative' => null,
            'parent' => null,
            'sub_issues' => [],
            'links' => ['related' => [], 'blocks' => [], 'blocked_by' => [], 'duplicate_of' => [], 'duplicated_by' => []],
            'pull_requests' => [],
            'files' => [],
            'branch' => 'feature/hub-1-bare',
            'comment_count' => 0,
            'created_at' => '2026-12-28T09:00:00Z',
            'updated_at' => '2026-12-28T09:00:00Z',
            'started_at' => null,
            'completed_at' => null,
        ]);
});

test('a finished issue says when it was done', function () {
    $issue = Issue::factory()->inProject($this->project)->create();

    $this->travelTo('2026-12-29 17:30:05');
    $issue->recordStatus(IssueStatus::Done, User::factory()->create());

    expect(toolData($this->token, 'get_issue', ['id' => 'HUB-1']))->toMatchArray([
        'status' => 'Done',
        'status_type' => 'completed',
        'completed_at' => '2026-12-29T17:30:05Z',
    ]);
});

test('all five kinds of link show from both ends, and a parent from its sub-issue', function () {
    $actor = User::factory()->create();
    [$a, $related, $blocked, $blocker, $original, $copy] = Issue::factory()->inProject($this->project)->count(6)->create();
    $link = app(LinkIssues::class);
    $link->handle($actor, $a, IssueLinkType::Related, $related);
    $link->handle($actor, $a, IssueLinkType::Blocks, $blocked);
    $link->handle($actor, $a, IssueLinkType::BlockedBy, $blocker);
    $link->handle($actor, $copy, IssueLinkType::DuplicateOf, $a);
    $link->handle($actor, $a, IssueLinkType::DuplicateOf, $original);
    $child = Issue::factory()->inProject($this->project)->create(['parent_id' => $a->id]);

    $links = fn (Issue $issue): array => toolData($this->token, 'get_issue', ['id' => $issue->load('project')->identifier()])['links'];
    $none = ['related' => [], 'blocks' => [], 'blocked_by' => [], 'duplicate_of' => [], 'duplicated_by' => []];

    expect($links($a))->toBe([
        'related' => [summaryOf($related)],
        'blocks' => [summaryOf($blocked)],
        'blocked_by' => [summaryOf($blocker)],
        'duplicate_of' => [summaryOf($original)],
        'duplicated_by' => [summaryOf($copy)],
    ])
        ->and($links($related))->toBe([...$none, 'related' => [summaryOf($a)]])
        ->and($links($blocked))->toBe([...$none, 'blocked_by' => [summaryOf($a)]])
        ->and($links($blocker))->toBe([...$none, 'blocks' => [summaryOf($a)]])
        ->and($links($original))->toBe([...$none, 'duplicated_by' => [summaryOf($a)]])
        ->and($links($copy))->toBe([...$none, 'duplicate_of' => [summaryOf($a)]])
        ->and(toolData($this->token, 'get_issue', ['id' => $child->load('project')->identifier()])['parent'])->toBe(summaryOf($a));
});

test('an id works in any case, with spaces around it', function (string $id) {
    Issue::factory()->inProject($this->project)->create();

    expect(toolData($this->token, 'get_issue', ['id' => $id])['id'])->toBe('HUB-1');
})->with(['hub-1', ' HUB-1 ', "\tHub-1\n"]);

test('text comes back exactly as it is stored', function () {
    $description = "  >>> Agent notes\r\n\n<details><summary>More</summary><b>x</b></details>\n🎉 café — a/b \\ \"q\" 'r' &amp; <!-- c -->  \nnext\t \n>>>\n\n";
    $title = 'Slashes a/b, "quotes" & <tags> 🎉';
    Issue::factory()->inProject($this->project)->create(['title' => $title, 'description' => $description]);

    $result = askHubTool($this->token, 'get_issue', ['id' => 'HUB-1'])->json('result');

    expect($result['structuredContent']['description'])->toBe($description)
        ->and($result['structuredContent']['title'])->toBe($title)
        ->and($result['content'][1]['text'])->toContain('🎉 café —', 'a/b', '<b>x</b>', '&amp;')
        ->and(json_decode($result['content'][1]['text'], true)['description'])->toBe($description);
});

test("the description, its version and its files are all the latest version's", function () {
    $ada = User::factory()->create();
    [$old, $new] = Upload::factory()->count(2)->create();
    $issue = app(CreateIssue::class)->handle($ada, $this->project, $ada, 'Leaks', "Old /uploads/{$old->id}");
    $read = fn (): array => toolData($this->token, 'get_issue', ['id' => 'HUB-1']);

    expect($read()['description_version'])->toBe(1);

    app(ChangeIssueDescription::class)->handle($ada, $issue, 1, "New /uploads/{$new->id}");
    // As if the issue had been read just before that edit, and its version just after.
    Issue::query()->toBase()->update(['description' => "Old /uploads/{$old->id}"]);

    expect($read())->toMatchArray(['description' => "New /uploads/{$new->id}", 'description_version' => 2])
        ->and(array_column($read()['files'], 'id'))->toBe([$new->id]);

    app(ChangeIssueDescription::class)->handle($ada, $issue, 2, null);
    expect($read())->toMatchArray(['description' => null, 'description_version' => 3, 'files' => []]);
});

test('updated_at moves when a comment is added', function () {
    $issue = Issue::factory()->inProject($this->project)->create();
    $updated = fn (): string => toolData($this->token, 'get_issue', ['id' => 'HUB-1'])['updated_at'];

    expect($updated())->toBe('2026-12-28T09:00:00Z');

    $this->travelTo('2026-12-30 10:11:12');
    app(AddComment::class)->handle(User::factory()->create(), $issue, 'News.');

    expect($updated())->toBe('2026-12-30T10:11:12Z');
});
