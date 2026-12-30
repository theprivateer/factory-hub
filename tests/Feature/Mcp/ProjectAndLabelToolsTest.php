<?php

use App\Models\Issue;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Project;

test('list_projects gives the projects by name with their keys, and the eight statuses once', function () {
    Project::factory()->create(['name' => 'Shed', 'key' => 'SHED']);
    Project::factory()->create(['name' => 'Hub', 'key' => 'HUB']);
    $token = mcpToken();

    $result = askHubTool($token, 'list_projects')->assertOk()->json('result');

    expect($result['content'][0]['text'])->toBe('2 projects: HUB, SHED.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['content'][1]['text'])->toContain(url('/projects/HUB'))
        ->and($result['structuredContent'])->toBe([
            'statuses' => [
                ['name' => 'Triage', 'type' => 'triage'],
                ['name' => 'Backlog', 'type' => 'backlog'],
                ['name' => 'Todo', 'type' => 'unstarted'],
                ['name' => 'In Progress', 'type' => 'started'],
                ['name' => 'In Review', 'type' => 'started'],
                ['name' => 'Done', 'type' => 'completed'],
                ['name' => 'Canceled', 'type' => 'canceled'],
                ['name' => 'Duplicate', 'type' => 'duplicate'],
            ],
            'projects' => [
                ['key' => 'HUB', 'name' => 'Hub', 'url' => url('/projects/HUB')],
                ['key' => 'SHED', 'name' => 'Shed', 'url' => url('/projects/SHED')],
            ],
        ]);
});

test('list_projects with none says so', function () {
    $result = askHubTool(mcpToken(), 'list_projects')->json('result');

    expect($result['content'][0]['text'])->toBe('No projects.')
        ->and($result['structuredContent']['projects'])->toBe([]);
});

test('list_labels gives the groups with their types, then the ungrouped, and no retired ones', function () {
    $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type', 'description' => null]);
    $area = LabelGroup::factory()->pickAny()->create(['name' => 'Area', 'description' => 'Where it is.']);
    Label::factory()->inGroup($type)->create(['name' => 'Feature', 'description' => null]);
    Label::factory()->inGroup($type)->create(['name' => 'Bug', 'description' => 'Something is broken.']);
    Label::factory()->inGroup($area)->create(['name' => 'Kitchen', 'description' => null]);
    Label::factory()->create(['name' => 'ready', 'description' => null]);
    $retired = Label::factory()->retired()->create(['name' => 'stale']);
    $issue = Issue::factory()->inProject(Project::factory()->create(['key' => 'HUB']))->create();
    $issue->labels()->attach($retired);
    $token = mcpToken();

    $result = askHubTool($token, 'list_labels')->json('result');

    expect($result['content'][0]['text'])->toBe('4 labels, in 2 groups and on their own.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['structuredContent'])->toBe([
            'groups' => [
                ['name' => 'Area', 'type' => 'pick_any', 'description' => 'Where it is.', 'labels' => [['name' => 'Kitchen', 'description' => null]]],
                ['name' => 'Type', 'type' => 'pick_one', 'description' => null, 'labels' => [
                    ['name' => 'Bug', 'description' => 'Something is broken.'],
                    ['name' => 'Feature', 'description' => null],
                ]],
            ],
            'ungrouped' => [['name' => 'ready', 'description' => null]],
        ]);

    // A retired label still shows on the issue that has it.
    expect(toolData($token, 'get_issue', ['id' => $issue->identifier()])['labels'])->toBe([['name' => 'stale', 'group' => null]]);
});

test('list_labels with none says so', function () {
    $result = askHubTool(mcpToken(), 'list_labels')->json('result');

    expect($result['content'][0]['text'])->toBe('No labels.')
        ->and($result['structuredContent'])->toBe(['groups' => [], 'ungrouped' => []]);
});
