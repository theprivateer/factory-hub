<?php

use App\Actions\Issues\SearchIssues;
use App\Models\Issue;
use App\Models\Project;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;

beforeEach(function () {
    config(['app.debug' => false]);
    Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    Project::factory()->create(['key' => 'SHED', 'name' => 'Shed']);
    Issue::factory()->inProject(Project::query()->where('key', 'HUB')->sole())->create();
    $this->token = mcpToken();
    $this->logged = [];
    Event::listen(function (MessageLogged $message): void {
        $this->logged[] = $message->message;
    });
});

$cursor = "That cursor isn't from this tool. Leave it out to start again.";
$issueId = fn (string $given): string => "\"{$given}\" isn't an issue's id. An id is a project's key and a number, such as HUB-12.";
$initiativeId = fn (string $given): string => "\"{$given}\" isn't an initiative's id. An id is a number, such as 3. Use list_initiatives to find it.";
$fileId = fn (string $given): string => "\"{$given}\" isn't a file's id. An id is the UUID at the end of a file's url.";
$statuses = 'The statuses are Triage, Backlog, Todo, In Progress, In Review, Done, Canceled, Duplicate.';

test('every mistake is answered with what to do, and is not logged', function (string $tool, array $arguments, string $message) {
    expect(toolError($this->token, $tool, $arguments))->toBe($message)
        ->and($this->logged)->toBe([]);
})->with([
    'unknown issue' => ['get_issue', ['id' => 'HUB-999'], "There's no issue HUB-999. Use search_issues to find it by its words."],
    'unknown issue, unknown project' => ['list_comments', ['issue' => 'abc-1'], "There's no issue ABC-1. Use search_issues to find it by its words."],
    'a number past the column' => ['get_issue', ['id' => 'HUB-99999999999999999999'], "There's no issue HUB-99999999999999999999. Use search_issues to find it by its words."],
    'a bare number' => ['get_issue', ['id' => '140'], $issueId('140')],
    'a long one is cut' => ['get_issue', ['id' => str_repeat('a', 90)], $issueId(str_repeat('a', 50))],
    'a null byte' => ['get_issue', ['id' => "HUB\0-1"], $issueId("HUB\0-1")],
    'no id' => ['get_issue', [], "Give id: an issue's id, such as HUB-12."],
    'a null id' => ['get_issue', ['id' => null], "Give id: an issue's id, such as HUB-12."],
    'a number as id' => ['get_issue', ['id' => 140], $issueId('140')],
    'a list as id' => ['get_issue', ['id' => ['HUB-1']], $issueId('["HUB-1"]')],
    'no issue' => ['list_comments', [], "Give issue: an issue's id, such as HUB-12."],
    'a null issue' => ['list_comments', ['issue' => null], "Give issue: an issue's id, such as HUB-12."],
    'a number as issue' => ['list_comments', ['issue' => 1], $issueId('1')],
    'a list as issue' => ['list_comments', ['issue' => []], $issueId('[]')],
    'unknown project' => ['search_issues', ['query' => 'x', 'project' => 'abc'], "There's no project ABC. The keys are HUB, SHED."],
    'a project with a null byte' => ['list_initiatives', ['project' => "H\0B"], "There's no project H\0B. The keys are HUB, SHED."],
    'a number as project' => ['list_initiatives', ['project' => 5], "There's no project 5. The keys are HUB, SHED."],
    'a list as project' => ['search_issues', ['query' => 'x', 'project' => ['HUB']], "There's no project [\"HUB\"]. The keys are HUB, SHED."],
    'unknown status' => ['search_issues', ['query' => 'x', 'statuses' => ['in_progress']], "\"in_progress\" isn't a status. {$statuses}"],
    'statuses as text' => ['search_issues', ['query' => 'x', 'statuses' => 'Todo'], "statuses is a list of names. {$statuses}"],
    "an issue's status on an initiative" => ['list_initiatives', ['statuses' => ['Todo']], "\"Todo\" isn't a status. The statuses are Backlog, Planned, In Progress, Completed, Canceled."],
    'a number as a status' => ['list_initiatives', ['statuses' => [3]], "\"3\" isn't a status. The statuses are Backlog, Planned, In Progress, Completed, Canceled."],
    'unknown initiative' => ['get_initiative', ['id' => 999], "There's no initiative 999. Use list_initiatives to find it."],
    'a name as initiative' => ['get_initiative', ['id' => 'Tea'], $initiativeId('Tea')],
    'too big an initiative' => ['get_initiative', ['id' => str_repeat('9', 30)], $initiativeId(str_repeat('9', 30))],
    'no initiative' => ['get_initiative', [], "Give id: an initiative's id, such as 3. Use list_initiatives to find it."],
    'a null initiative' => ['get_initiative', ['id' => null], "Give id: an initiative's id, such as 3. Use list_initiatives to find it."],
    'a list as initiative' => ['get_initiative', ['id' => [1]], $initiativeId('[1]')],
    'a fraction as initiative' => ['get_initiative', ['id' => 1.5], $initiativeId('1.5')],
    'unknown file' => ['get_file', ['id' => '0198c1de-0000-7000-8000-000000000009'], "There's no file 0198c1de-0000-7000-8000-000000000009. get_issue, list_comments and get_initiative list the files in their text."],
    'a name as file' => ['get_file', ['id' => 'shot.png'], $fileId('shot.png')],
    'no file' => ['get_file', [], "Give id: a file's id, the UUID at the end of its url."],
    'a null file' => ['get_file', ['id' => null], "Give id: a file's id, the UUID at the end of its url."],
    'a number as file' => ['get_file', ['id' => 7], $fileId('7')],
    'a list as file' => ['get_file', ['id' => []], $fileId('[]')],
    'no query' => ['search_issues', [], 'Give query: the words to search for, such as two or three from the title.'],
    'a null query' => ['search_issues', ['query' => null], 'Give query: the words to search for, such as two or three from the title.'],
    'a number as query' => ['search_issues', ['query' => 5], 'Give query: the words to search for, such as two or three from the title.'],
    'a list as query' => ['search_issues', ['query' => ['a']], 'Give query: the words to search for, such as two or three from the title.'],
    'a made-up cursor' => ['list_comments', ['issue' => 'HUB-1', 'cursor' => 'nonsense!'], $cursor],
    'a number as cursor' => ['search_issues', ['query' => 'x', 'cursor' => 2], $cursor],
    'a list as cursor' => ['list_initiatives', ['cursor' => ['a']], $cursor],
    'an empty cursor' => ['list_initiatives', ['cursor' => ''], $cursor],
    "another tool's cursor" => ['list_initiatives', ['cursor' => rtrim(base64_encode('search_issues:2'), '=')], $cursor],
    'a page past any number' => ['list_initiatives', ['cursor' => rtrim(base64_encode('list_initiatives:99999999999999999999'), '=')], $cursor],
]);

test('an argument a tool does not take is refused by name, with what it takes', function (string $tool, string $takes) {
    expect(toolError($this->token, $tool, ['label' => 'Bug']))->toBe("There's no \"label\" here. {$tool} takes {$takes}.")
        ->and($this->logged)->toBe([]);
})->with([
    ['list_projects', 'no arguments'],
    ['list_labels', 'no arguments'],
    ['get_issue', 'id'],
    ['list_comments', 'issue, cursor'],
    ['list_initiatives', 'project, statuses, cursor'],
    ['get_initiative', 'id, cursor'],
    ['search_issues', 'query, project, statuses, cursor'],
    ['get_file', 'id'],
]);

test('a real fault is still logged, and says nothing of itself', function () {
    $this->mock(SearchIssues::class)->shouldReceive('clean')->andThrow(new RuntimeException('secret detail'));

    expect(toolError($this->token, 'search_issues', ['query' => 'x']))->toBe('An internal server error occurred.')
        ->and($this->logged)->toBe(['secret detail']);
});
