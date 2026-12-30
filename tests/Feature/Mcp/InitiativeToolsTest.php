<?php

use App\Actions\Initiatives\CreateInitiative;
use App\Actions\Issues\ListInitiativeIssues;
use App\Enums\InitiativeStatus;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Project;
use App\Models\Upload;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-12-30 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->token = mcpToken();
});

test('list_initiatives gives the unfinished ones unless statuses or a project are asked for', function () {
    $shed = Project::factory()->create(['key' => 'SHED', 'name' => 'Shed']);
    $tea = Initiative::factory()->inProject($this->project)->withStatus(InitiativeStatus::InProgress)->create(['name' => 'Tea round', 'summary' => 'Tea for everyone.']);
    $paint = Initiative::factory()->inProject($shed)->withStatus(InitiativeStatus::Planned)->create(['name' => 'Paint']);
    Initiative::factory()->inProject($this->project)->withStatus(InitiativeStatus::Completed)->create(['name' => 'Done with']);
    Initiative::factory()->inProject($this->project)->withStatus(InitiativeStatus::Canceled)->create(['name' => 'Dropped']);
    Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Done)->count(2)->create(['initiative_id' => $tea->id]);
    Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->count(3)->create(['initiative_id' => $tea->id]);

    $result = askHubTool($this->token, 'list_initiatives')->json('result');

    expect($result['content'][0]['text'])->toBe('2 initiatives.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['structuredContent']['total'])->toBe(2)
        ->and($result['structuredContent']['next_cursor'])->toBeNull()
        ->and($result['structuredContent']['initiatives'][0])->toBe([
            'id' => $tea->id,
            'name' => 'Tea round',
            'summary' => 'Tea for everyone.',
            'status' => 'In Progress',
            'project' => ['key' => 'HUB', 'name' => 'Hub'],
            'done_percent' => 40,
            'url' => url("/initiatives/{$tea->id}"),
            'updated_at' => '2026-12-30T09:00:00Z',
        ])
        ->and($result['structuredContent']['initiatives'][1]['id'])->toBe($paint->id)
        ->and($result['structuredContent']['initiatives'][1]['done_percent'])->toBeNull();

    $names = fn (array $arguments): array => array_column(toolData($this->token, 'list_initiatives', $arguments)['initiatives'], 'name');

    expect($names(['statuses' => ['Completed', 'Canceled']]))->toBe(['Done with', 'Dropped'])
        ->and($names(['project' => 'shed']))->toBe(['Paint'])
        ->and($names(['project' => 'HUB', 'statuses' => ['Planned']]))->toBe([])
        ->and($names(['statuses' => [], 'project' => null]))->toBe(['Tea round', 'Paint']);
});

test('list_initiatives pages by 50', function () {
    Initiative::factory()->inProject($this->project)->count(51)->create();

    $first = toolData($this->token, 'list_initiatives');
    $second = toolData($this->token, 'list_initiatives', ['cursor' => $first['next_cursor']]);

    expect($first['initiatives'])->toHaveCount(50)
        ->and($second['initiatives'])->toHaveCount(1)
        ->and($second['total'])->toBe(51)
        ->and($second['next_cursor'])->toBeNull()
        ->and(array_column($first['initiatives'], 'id'))->not->toContain($second['initiatives'][0]['id']);
});

test('get_initiative gives one in full', function () {
    $upload = Upload::factory()->create(['name' => 'plan.pdf', 'mime_type' => 'application/pdf', 'size' => 9]);
    $description = "The plan: [plan.pdf](/uploads/{$upload->id})  \nA/b 🎉\n";
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round', 'summary' => 'Tea for everyone.', 'description' => $description]);
    $issue = Issue::factory()->inProject($this->project)->create(['title' => 'Boil', 'initiative_id' => $initiative->id]);

    $result = askHubTool($this->token, 'get_initiative', ['id' => $initiative->id])->json('result');

    expect($result['content'][0]['text'])->toBe('Tea round (HUB), Backlog, 0% done. 1 issue.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['structuredContent'])->toBe([
            'id' => $initiative->id,
            'name' => 'Tea round',
            'summary' => 'Tea for everyone.',
            'status' => 'Backlog',
            'project' => ['key' => 'HUB', 'name' => 'Hub'],
            'done_percent' => 0,
            'url' => url("/initiatives/{$initiative->id}"),
            'updated_at' => '2026-12-30T09:00:00Z',
            'description' => $description,
            'files' => [['id' => $upload->id, 'name' => 'plan.pdf', 'mime_type' => 'application/pdf', 'size' => 9, 'url' => url("/uploads/{$upload->id}")]],
            'created_at' => '2026-12-30T09:00:00Z',
            // From before Hub kept versions or who made it.
            'description_version' => 0,
            'created_by' => null,
            'issue_total' => 1,
            'issues' => [['id' => 'HUB-1', 'title' => 'Boil', 'status' => 'Triage', 'status_type' => 'triage', 'url' => url("/issues/{$issue->load('project')->identifier()}")]],
            'next_cursor' => null,
        ]);
});

test('get_initiative says who made it, and the version of its description', function () {
    $person = User::factory()->create(['name' => 'Ada Member']);
    $initiative = app(CreateInitiative::class)->handle($person, $this->project, 'Tea round', description: 'Boil it.');

    $data = toolData($this->token, 'get_initiative', ['id' => $initiative->id]);

    expect($data['description_version'])->toBe(1)
        ->and($data['created_by'])->toBe(['type' => 'person', 'name' => 'Ada Member']);
});

test("an initiative's issues come 100 at a time in the screen's order, without the description again", function () {
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Big', 'description' => 'Long.']);

    foreach (range(0, 100) as $i) {
        Issue::factory()->inProject($this->project)->create([
            'initiative_id' => $initiative->id,
            'status' => IssueStatus::cases()[$i % 8],
            'priority' => IssuePriority::cases()[$i % 5],
        ]);
    }

    $first = toolData($this->token, 'get_initiative', ['id' => (string) $initiative->id]);
    $result = askHubTool($this->token, 'get_initiative', ['id' => $initiative->id, 'cursor' => $first['next_cursor']])->json('result');
    $second = $result['structuredContent'];

    expect($first['issues'])->toHaveCount(100)
        ->and($first['issue_total'])->toBe(101)
        ->and($result['content'][0]['text'])->toBe('Big: 1 of 101 issues.')
        ->and(array_keys($second))->toBe(['id', 'name', 'issue_total', 'issues', 'next_cursor'])
        ->and($second['next_cursor'])->toBeNull()
        ->and(array_column([...$first['issues'], ...$second['issues']], 'id'))->toBe(
            collect(app(ListInitiativeIssues::class)->handle($initiative, 200, 1)->items())->map(fn (Issue $issue): string => $issue->identifier())->all(),
        );
});
