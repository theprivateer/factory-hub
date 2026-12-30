<?php

use App\Actions\Issues\SearchIssues;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Project;

beforeEach(function () {
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->token = mcpToken();
});

/**
 * @return list<string>
 */
function foundIds(string $token, array $arguments): array
{
    return array_column(toolData($token, 'search_issues', $arguments)['results'], 'id');
}

test('search gives what the Search page gives, in the same order', function () {
    $make = fn (array $attributes) => Issue::factory()->inProject($this->project)->create($attributes);
    $make(['title' => 'Nothing here', 'description' => 'Nor here']);
    $inComment = $make(['title' => 'Third', 'description' => 'Plain']);
    Comment::factory()->for($inComment)->create(['body' => 'The kettle again']);
    $make(['title' => 'Second', 'description' => 'A kettle drips']);
    $make(['title' => 'The kettle leaks', 'description' => 'Plain']);

    $result = askHubTool($this->token, 'search_issues', ['query' => ' kettle '])->json('result');

    expect($result['content'][0]['text'])->toBe('3 issues match "kettle", best first.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and(array_column($result['structuredContent']['results'], 'id'))
        ->toBe(collect(app(SearchIssues::class)->handle('kettle')->items())->map(fn (Issue $issue): string => $issue->identifier())->all())
        ->toBe(['HUB-4', 'HUB-3', 'HUB-2'])
        ->and($result['structuredContent']['query'])->toBe('kettle')
        ->and($result['structuredContent']['total'])->toBe(3)
        ->and($result['structuredContent']['next_cursor'])->toBeNull()
        ->and($result['structuredContent']['results'][0])->toBe([
            'id' => 'HUB-4', 'title' => 'The kettle leaks', 'status' => 'Triage', 'status_type' => 'triage', 'url' => url('/issues/HUB-4'),
        ]);
});

test('a query that is an id gives that issue alone, whatever the filters', function () {
    Project::factory()->create(['key' => 'SHED']);
    Issue::factory()->inProject($this->project)->create(['title' => 'Kettle']);
    Issue::factory()->inProject($this->project)->create(['title' => 'About HUB-1 and HUB-99']);

    expect(toolData($this->token, 'search_issues', ['query' => 'hub-1', 'project' => 'SHED', 'statuses' => ['Done']]))
        ->toMatchArray(['total' => 1, 'next_cursor' => null])
        ->and(foundIds($this->token, ['query' => 'hub-1', 'project' => 'SHED']))->toBe(['HUB-1']);

    // With no such issue, it's searched for as words.
    expect(foundIds($this->token, ['query' => 'HUB-99']))->toBe(['HUB-2']);
});

test('project and statuses narrow the results', function () {
    $shed = Project::factory()->create(['key' => 'SHED']);
    Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Done)->create(['title' => 'Kettle one']);
    Issue::factory()->inProject($this->project)->withStatus(IssueStatus::Todo)->create(['title' => 'Kettle two']);
    Issue::factory()->inProject($shed)->withStatus(IssueStatus::Todo)->create(['title' => 'Kettle three']);

    expect(foundIds($this->token, ['query' => 'kettle', 'project' => 'hub']))->toEqualCanonicalizing(['HUB-1', 'HUB-2'])
        ->and(foundIds($this->token, ['query' => 'kettle', 'statuses' => ['Todo']]))->toEqualCanonicalizing(['HUB-2', 'SHED-1'])
        ->and(foundIds($this->token, ['query' => 'kettle', 'project' => 'HUB', 'statuses' => ['Todo', 'Done']]))->toHaveCount(2);
});

test('no match says so, with the query cut in the text', function () {
    $query = str_repeat('z', 80);

    $result = askHubTool($this->token, 'search_issues', ['query' => $query])->json('result');

    expect($result['content'][0]['text'])->toBe('No issues match "'.str_repeat('z', 50).'".')
        ->and($result['structuredContent'])->toBe(['query' => $query, 'total' => 0, 'results' => [], 'next_cursor' => null]);
});

test('results come 25 at a time, in the order the action gives', function () {
    // Matches in titles and in descriptions, made at times out of step with their ids.
    foreach (range(0, 25) as $i) {
        Issue::factory()->inProject($this->project)->create([
            'title' => $i % 3 === 0 ? 'Kettle' : 'Plain',
            'description' => $i % 3 === 0 ? 'Plain' : 'A kettle',
            'created_at' => now()->subMinutes(($i * 7) % 26),
        ]);
    }

    $first = toolData($this->token, 'search_issues', ['query' => 'kettle']);
    $second = toolData($this->token, 'search_issues', ['query' => 'kettle', 'cursor' => $first['next_cursor']]);

    expect($first['results'])->toHaveCount(25)
        ->and($second['results'])->toHaveCount(1)
        ->and($second['total'])->toBe(26)
        ->and($second['next_cursor'])->toBeNull()
        ->and(array_column([...$first['results'], ...$second['results']], 'id'))->toBe(
            collect(app(SearchIssues::class)->handle('kettle', perPage: 100)->items())->map(fn (Issue $issue): string => $issue->identifier())->all(),
        );
});

test('a blank query and one over 200 characters are refused, and 200 is not', function () {
    $blank = 'Give query: the words to search for, such as two or three from the title.';

    expect(toolError($this->token, 'search_issues', ['query' => '   ']))->toBe($blank)
        ->and(toolError($this->token, 'search_issues', ['query' => "\0"]))->toBe($blank)
        ->and(toolError($this->token, 'search_issues', ['query' => str_repeat('é', 201)]))->toBe('A query can be 200 characters at most. Search for fewer words.')
        ->and(toolData($this->token, 'search_issues', ['query' => ' '.str_repeat('é', 200).' '])['total'])->toBe(0);
});
