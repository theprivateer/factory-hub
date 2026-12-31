<?php

use App\Actions\Issues\SearchIssues;
use App\Models\Comment;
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
$label = fn (string $given): string => "There's no label \"{$given}\". Use list_labels to see them.";
$types = 'The types are triage, backlog, unstarted, started, completed, canceled, duplicate.';
$ids = 'ids is a list of 1 to 50 issue ids, such as HUB-12. Leave it out to list every issue.';
$title = "title is an issue's exact title. Leave it out to list every issue.";
$text = 'text is the words to look for in titles and descriptions. Leave it out to list every issue.';
$since = 'created_since is a date, such as 2026-12-18, or a time with its zone, such as 2026-12-18T09:30:00Z.';
$made = fn (string $inside): string => rtrim(base64_encode($inside), '=');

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
    'unknown label' => ['list_issues', ['labels' => ['agent-redy']], $label('agent-redy')],
    'unknown label to leave out' => ['list_issues', ['without_labels' => ['agent-redy']], $label('agent-redy')],
    'a label with a null byte' => ['list_issues', ['labels' => ["a\0b"]], $label("a\0b")],
    'a number as a label' => ['list_issues', ['labels' => [5]], $label('5')],
    'a list as a label' => ['list_issues', ['without_labels' => [['a']]], $label('["a"]')],
    'labels as text' => ['list_issues', ['labels' => 'Bug'], 'labels is a list of label names. Use list_labels to see them.'],
    'labels to leave out as text' => ['list_issues', ['without_labels' => 'Bug'], 'without_labels is a list of label names. Use list_labels to see them.'],
    '51 labels' => ['list_issues', ['labels' => array_fill(0, 51, 'agent-redy')], 'labels takes 50 label names at most. Give each label once, and fewer of them.'],
    '51 labels to leave out' => ['list_issues', ['without_labels' => array_fill(0, 51, 'agent-redy')], 'without_labels takes 50 label names at most. Give each label once, and fewer of them.'],
    'unknown status in a list' => ['list_issues', ['statuses' => ['todo']], "\"todo\" isn't a status. {$statuses}"],
    'a number as a status of an issue' => ['list_issues', ['statuses' => [3]], "\"3\" isn't a status. {$statuses}"],
    'statuses of issues as text' => ['list_issues', ['statuses' => 'Todo'], "statuses is a list of names. {$statuses}"],
    'unknown status type' => ['list_issues', ['status_types' => ['todo']], "\"todo\" isn't a status type. {$types}"],
    'a number as a status type' => ['list_issues', ['status_types' => [3]], "\"3\" isn't a status type. {$types}"],
    'status types as text' => ['list_issues', ['status_types' => 'started'], "status_types is a list of types. {$types}"],
    'unknown sort' => ['list_issues', ['sort' => 'updated'], "\"updated\" isn't a sort. Use oldest, newest or priority."],
    'a list as sort' => ['list_issues', ['sort' => ['oldest']], '"["oldest"]" isn\'t a sort. Use oldest, newest or priority.'],
    'unknown project to list' => ['list_issues', ['project' => 'abc'], "There's no project ABC. The keys are HUB, SHED."],
    'ids as text' => ['list_issues', ['ids' => 'HUB-1'], $ids],
    'no ids in the list' => ['list_issues', ['ids' => []], $ids],
    '51 ids' => ['list_issues', ['ids' => array_map(fn (int $number): string => "HUB-{$number}", range(1, 51))], $ids],
    'a number among ids' => ['list_issues', ['ids' => [5]], $issueId('5')],
    'a null among ids' => ['list_issues', ['ids' => [null]], $issueId('null')],
    'not an id among ids' => ['list_issues', ['ids' => ['HUB-1', 'HUB']], $issueId('HUB')],
    'a blank title' => ['list_issues', ['title' => '  '], $title],
    'a number as title' => ['list_issues', ['title' => 5], $title],
    'a blank text' => ['list_issues', ['text' => '  '], $text],
    'a list as text' => ['list_issues', ['text' => ['a']], $text],
    'text too long' => ['list_issues', ['text' => str_repeat('a', 201)], 'text can be 200 characters at most. Use fewer words.'],
    'a time with no zone' => ['list_issues', ['created_since' => '2026-12-18T09:30:00'], $since],
    '30 February' => ['list_issues', ['created_since' => '2026-02-30'], $since],
    'an hour that is not' => ['list_issues', ['created_since' => '2026-12-18T24:00:00Z'], $since],
    'words as a date' => ['list_issues', ['created_since' => 'yesterday'], $since],
    'a number as a date' => ['list_issues', ['created_since' => 2026], $since],
    'unknown parent' => ['list_issues', ['parent' => 'hub-999'], "There's no issue HUB-999. Use search_issues to find it by its words."],
    'a number as parent' => ['list_issues', ['parent' => 1], $issueId('1')],
    'unknown initiative to list' => ['list_issues', ['initiative' => 999], "There's no initiative 999. Use list_initiatives to find it."],
    'a name as initiative to list' => ['list_issues', ['initiative' => 'Tea'], $initiativeId('Tea')],
    "another tool's cursor on issues" => ['list_issues', ['cursor' => $made('list_comments:10')], $cursor],
    'a cursor with no priority' => ['list_issues', ['cursor' => $made('list_issues:19')], $cursor],
    'a cursor for no issue' => ['list_issues', ['cursor' => $made('list_issues:9990')], $cursor],
    'a cursor too short for an issue' => ['list_issues', ['cursor' => $made('list_issues:1')], $cursor],
]);

$links = 'It takes blocks, blocked_by and related.';
$editing = fn (array $arguments): array => ['edit_description', ['issue' => 'HUB-1', 'action' => 'append', 'text' => 'x', ...$arguments]];
$creating = fn (array $arguments): array => ['create_issue', ['project' => 'HUB', 'title' => 'x', ...$arguments]];

test('a tool that changes things also says that nothing was changed', function (string $tool, array $arguments, string $message) {
    $before = Issue::query()->sole()->getAttributes();

    expect(toolError($this->token, $tool, $arguments))->toBe("{$message} Nothing was changed.")
        ->and($this->logged)->toBe([])
        ->and(Issue::query()->sole()->getAttributes())->toBe($before)
        ->and(Comment::query()->count())->toBe(0);
})->with([
    'no id' => ['update_issue', ['status' => 'Done'], "Give id: an issue's id, such as HUB-12."],
    'unknown issue' => ['update_issue', ['id' => 'HUB-999', 'status' => 'Done'], "There's no issue HUB-999. Use search_issues to find it by its words."],
    'only an id' => ['update_issue', ['id' => 'HUB-1'], 'Give something to change as well as the id, such as status, add_labels or comment.'],
    'an id and nothing else filled in' => ['update_issue', ['id' => 'HUB-1', 'status' => null, 'clear' => [], 'add_labels' => [], 'add_links' => (object) [], 'remove_links' => ['blocks' => []]], 'Give something to change as well as the id, such as status, add_labels or comment.'],
    'unknown status' => ['update_issue', ['id' => 'HUB-1', 'status' => 'in_progress'], "\"in_progress\" isn't a status. {$statuses}"],
    'a list as status' => ['update_issue', ['id' => 'HUB-1', 'status' => ['Done']], "\"[\"Done\"]\" isn't a status. {$statuses}"],
    'unknown priority' => ['update_issue', ['id' => 'HUB-1', 'priority' => 'urgent'], "\"urgent\" isn't a priority. The priorities are None, Urgent, High, Medium, Low."],
    'a number as priority' => ['update_issue', ['id' => 'HUB-1', 'priority' => 1], "\"1\" isn't a priority. The priorities are None, Urgent, High, Medium, Low."],
    'unknown original' => ['update_issue', ['id' => 'HUB-1', 'duplicate_of' => 'HUB-999'], "There's no issue HUB-999. Use search_issues to find it by its words."],
    'a number as parent of an issue' => ['update_issue', ['id' => 'HUB-1', 'parent' => 1], $issueId('1')],
    'unknown initiative to set' => ['update_issue', ['id' => 'HUB-1', 'initiative' => 999], "There's no initiative 999. Use list_initiatives to find it."],
    'a list as title' => ['update_issue', ['id' => 'HUB-1', 'title' => ['a']], 'title has to be text.'],
    'clear as text' => ['update_issue', ['id' => 'HUB-1', 'clear' => 'parent'], 'clear is a list of what to empty: initiative, parent or both.'],
    'something else to clear' => ['update_issue', ['id' => 'HUB-1', 'clear' => ['priority']], "\"priority\" can't be cleared. clear takes initiative and parent."],
    'unknown label to add' => ['update_issue', ['id' => 'HUB-1', 'add_labels' => ['agent-redy']], $label('agent-redy')],
    'a label to remove with a null byte' => ['update_issue', ['id' => 'HUB-1', 'remove_labels' => ["a\0b"]], $label("a\0b")],
    'labels to add as text' => ['update_issue', ['id' => 'HUB-1', 'add_labels' => 'Bug'], 'add_labels is a list of label names. Use list_labels to see them.'],
    '21 labels' => ['update_issue', ['id' => 'HUB-1', 'remove_labels' => array_fill(0, 21, 'a')], 'remove_labels takes 20 label names at most. Give each label once, and fewer of them.'],
    'links as a list' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['HUB-2']], "add_links is an object, such as {\"blocked_by\": [\"HUB-12\"]}. {$links}"],
    'links as text' => ['update_issue', ['id' => 'HUB-1', 'remove_links' => 'HUB-2'], "remove_links is an object, such as {\"blocked_by\": [\"HUB-12\"]}. {$links}"],
    'an unknown kind of link' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['blockedBy' => ['HUB-2']]], "There's no \"blockedBy\" in add_links. {$links}"],
    'one id as links' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['blocks' => 'HUB-2']], 'blocks in add_links is a list of issue ids, such as ["HUB-12"].'],
    'a number among links' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['blocks' => [2]]], $issueId('2')],
    'an unknown issue to link' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['related' => ['hub-0999']]], "There's no issue HUB-999. Use search_issues to find it by its words."],
    '21 links of two kinds' => ['update_issue', ['id' => 'HUB-1', 'add_links' => ['blocks' => array_fill(0, 11, 'HUB-2'), 'related' => array_fill(0, 10, 'HUB-3')]], 'add_links takes 20 issues at most. Give the rest in another call.'],
    'a comment too long' => ['update_issue', ['id' => 'HUB-1', 'comment' => str_repeat('é', 100_001)], 'comment can be 100,000 characters at most. Shorten it.'],
    'no issue to edit' => [...$editing(['issue' => null]), 'Give issue or initiative: the id of what to edit, such as HUB-12 or 3.'],
    'no action' => [...$editing(['action' => null]), 'Give action: one of append, insert_before, insert_after, replace_text, replace_all.'],
    'unknown action' => [...$editing(['action' => 'prepend']), "\"prepend\" isn't an action. The actions are append, insert_before, insert_after, replace_text, replace_all."],
    'a list as action' => [...$editing(['action' => ['append']]), "\"[\"append\"]\" isn't an action. The actions are append, insert_before, insert_after, replace_text, replace_all."],
    'no text' => [...$editing(['text' => null]), 'Give text: the new text, in Markdown. With replace_text and replace_all, an empty text deletes.'],
    'a number as text' => [...$editing(['text' => 5]), 'text has to be text.'],
    'text too long to add' => [...$editing(['text' => str_repeat('a', 100_001)]), 'text can be 100,000 characters at most. Shorten it.'],
    'a blank text to append' => [...$editing(['text' => " \n "]), "text can't be blank for append. Give the text to add."],
    'a blank text to insert' => [...$editing(['action' => 'insert_after', 'text' => '', 'anchor' => 'a']), "text can't be blank for insert_after. Give the text to add."],
    'an anchor for append' => [...$editing(['anchor' => 'a']), 'append takes no anchor. Leave it out, or use insert_before, insert_after or replace_text.'],
    'an anchor for replace_all' => [...$editing(['action' => 'replace_all', 'anchor' => 'a', 'version' => 0]), 'replace_all takes no anchor. Leave it out, or use insert_before, insert_after or replace_text.'],
    'no anchor' => [...$editing(['action' => 'insert_before']), 'Give anchor for insert_before: exact text that appears once in the description.'],
    'an empty anchor' => [...$editing(['action' => 'replace_text', 'anchor' => '']), 'Give anchor for replace_text: exact text that appears once in the description.'],
    'a word as version' => [...$editing(['version' => 'latest']), "\"latest\" isn't a version. Use description_version from get_issue or get_initiative, a number such as 4."],
    'a version below 0' => [...$editing(['version' => -1]), "\"-1\" isn't a version. Use description_version from get_issue or get_initiative, a number such as 4."],
    'yes as version' => [...$editing(['version' => true]), "\"true\" isn't a version. Use description_version from get_issue or get_initiative, a number such as 4."],
    'an issue and an initiative to edit' => [...$editing(['initiative' => 1]), 'Give issue or initiative, not both.'],
    'a name as initiative to edit' => [...$editing(['issue' => null, 'initiative' => 'Tea']), $initiativeId('Tea')],
    'no project for an initiative' => ['create_initiative', ['name' => 'x'], "Give project: a project's key, such as HUB. Use list_projects to see them."],
    'no name' => ['create_initiative', ['project' => 'HUB'], 'Give name: a few words that say what the initiative is.'],
    'a number as name' => ['create_initiative', ['project' => 'HUB', 'name' => 5], 'name has to be text.'],
    'a list as summary' => ['create_initiative', ['project' => 'HUB', 'name' => 'x', 'summary' => ['a']], 'summary has to be text.'],
    'too long an initiative description' => ['create_initiative', ['project' => 'HUB', 'name' => 'x', 'description' => str_repeat('a', 100_001)], 'description can be 100,000 characters at most. Shorten it.'],
    'unknown status of a new initiative' => ['create_initiative', ['project' => 'HUB', 'name' => 'x', 'status' => 'Todo'], "\"Todo\" isn't a status. The statuses are Backlog, Planned, In Progress, Completed, Canceled."],
    'an argument create_initiative does not take' => ['create_initiative', ['project' => 'HUB', 'title' => 'x'], "There's no \"title\" here. create_initiative takes project, name, summary, status, description."],
    'no initiative to update' => ['update_initiative', ['name' => 'x'], "Give id: an initiative's id, such as 3. Use list_initiatives to find it."],
    'unknown initiative to update' => ['update_initiative', ['id' => 999, 'name' => 'x'], "There's no initiative 999. Use list_initiatives to find it."],
    'an argument update_initiative does not take' => ['update_initiative', ['id' => 1, 'description' => 'x'], "There's no \"description\" here. update_initiative takes id, name, summary, status."],
    'no file name to start' => ['start_upload', ['size' => 1, 'sha256' => str_repeat('a', 64)], "Give name: the file's name, such as shot.png."],
    'no size to start' => ['start_upload', ['name' => 'a.png', 'sha256' => str_repeat('a', 64)], "Give size: the file's size in bytes, as wc -c prints it."],
    'no hash to start' => ['start_upload', ['name' => 'a.png', 'size' => 1], "Give sha256: the file's SHA-256, as shasum -a 256 prints it."],
    'a number as a file name' => ['start_upload', ['name' => 5, 'size' => 1, 'sha256' => str_repeat('a', 64)], 'name has to be text.'],
    'a word as size' => ['start_upload', ['name' => 'a.png', 'size' => 'big', 'sha256' => str_repeat('a', 64)], "\"big\" isn't a size. Give the file's size in bytes, as wc -c prints it."],
    'a number as hash' => ['start_upload', ['name' => 'a.png', 'size' => 1, 'sha256' => 5], 'sha256 has to be text.'],
    'an argument start_upload does not take' => ['start_upload', ['path' => 'a.png'], "There's no \"path\" here. start_upload takes name, size, sha256."],
    'no id to finish' => ['finish_upload', [], 'Give id: the id start_upload gave.'],
    'an argument finish_upload does not take' => ['finish_upload', ['upload' => 'x'], "There's no \"upload\" here. finish_upload takes id."],
    'no file name to upload' => ['upload_file', ['content' => 'aGVsbG8='], "Give name: the file's name, such as shot.png."],
    'no content' => ['upload_file', ['name' => 'a.txt'], 'Give content: the file as base64.'],
    'a list as content' => ['upload_file', ['name' => 'a.txt', 'content' => ['a']], 'content has to be text.'],
    'an argument upload_file does not take' => ['upload_file', ['path' => 'a.txt'], "There's no \"path\" here. upload_file takes name, content, size."],
    'no issue to comment on' => ['add_comment', ['body' => 'x'], "Give issue: an issue's id, such as HUB-12."],
    'no comment' => ['add_comment', ['issue' => 'HUB-1'], 'Give body: the comment, in Markdown.'],
    'a list as comment' => ['add_comment', ['issue' => 'HUB-1', 'body' => ['x']], 'body has to be text.'],
    'too long a comment' => ['add_comment', ['issue' => 'HUB-1', 'body' => str_repeat('a', 100_001)], 'body can be 100,000 characters at most. Shorten it.'],
    'no project to create in' => [...$creating(['project' => null]), "Give project: a project's key, such as HUB. Use list_projects to see them."],
    'unknown project to create in' => [...$creating(['project' => 'abc']), "There's no project ABC. The keys are HUB, SHED."],
    'no title' => [...$creating(['title' => null]), 'Give title: a few words that say what the issue is about.'],
    'a number as title of a new issue' => [...$creating(['title' => 5]), 'title has to be text.'],
    'a list as description' => [...$creating(['description' => ['a']]), 'description has to be text.'],
    'too long a description' => [...$creating(['description' => str_repeat('a', 100_001)]), 'description can be 100,000 characters at most. Shorten it.'],
    'a new issue as Duplicate' => [...$creating(['status' => 'Duplicate']), "A new issue can't start as Duplicate. Create it, then call update_issue with duplicate_of."],
    'unknown status to start in' => [...$creating(['status' => 'todo']), "\"todo\" isn't a status. The statuses are Triage, Backlog, Todo, In Progress, In Review, Done, Canceled."],
    'unknown priority of a new issue' => [...$creating(['priority' => 'urgent']), "\"urgent\" isn't a priority. The priorities are None, Urgent, High, Medium, Low."],
    'unknown initiative of a new issue' => [...$creating(['initiative' => 999]), "There's no initiative 999. Use list_initiatives to find it."],
    'unknown parent of a new issue' => [...$creating(['parent' => 'HUB-999']), "There's no issue HUB-999. Use search_issues to find it by its words."],
    'unknown label on a new issue' => [...$creating(['labels' => ['agent-redy']]), $label('agent-redy')],
    '21 labels on a new issue' => [...$creating(['labels' => array_fill(0, 21, 'a')]), 'labels takes 20 label names at most. Give each label once, and fewer of them.'],
    'links of a new issue as a list' => [...$creating(['links' => ['HUB-1']]), "links is an object, such as {\"blocked_by\": [\"HUB-12\"]}. {$links}"],
    'a new issue linked as a duplicate' => [...$creating(['links' => ['duplicate_of' => ['HUB-1']]]), "links doesn't take duplicate_of. To mark a duplicate, call update_issue on the duplicate with duplicate_of. To undo it, give the duplicate another status."],
    '21 links of a new issue' => [...$creating(['links' => ['related' => array_fill(0, 21, 'HUB-1')]]), 'links takes 20 issues at most. Give the rest in another call.'],
    'a list as an address' => [...$creating(['reporter_email' => ['a']]), 'reporter_email has to be text.'],
    'a blank address' => [...$creating(['reporter_email' => " \0", 'reporter_name' => 'Rae']), "reporter_email can't be blank. Leave it out for the usual reporter."],
    'too long an address' => [...$creating(['reporter_email' => str_repeat('a', 256)]), 'reporter_email can be 255 characters at most. Shorten it.'],
    'a number as a name' => [...$creating(['reporter_email' => 'rae@example.com', 'reporter_name' => 5]), 'reporter_name has to be text.'],
    'too long a name' => [...$creating(['reporter_email' => 'rae@example.com', 'reporter_name' => str_repeat('é', 256)]), 'reporter_name can be 255 characters at most. Shorten it.'],
    'a name with no address' => [...$creating(['reporter_name' => 'Rae']), 'reporter_name needs reporter_email, which is how Hub finds a person. Give both, or neither.'],
    'a number as key' => [...$creating(['key' => 7]), 'key has to be text.'],
    'a blank key' => [...$creating(['key' => '  ']), "key can't be blank. Give your own text for this one issue, such as a report's number, or leave it out."],
    'too long a key' => [...$creating(['key' => str_repeat('a', 256)]), 'key can be 255 characters at most. Shorten it.'],
    'an argument create_issue does not take' => [...$creating(['reporter' => 'Rae']), "There's no \"reporter\" here. create_issue takes project, title, description, status, priority, labels, initiative, parent, links, reporter_email, reporter_name, key."],
    'an argument update_issue does not take' => ['update_issue', ['id' => 'HUB-1', 'labels' => ['Bug']], "There's no \"labels\" here. update_issue takes id, status, duplicate_of, title, priority, initiative, parent, clear, add_labels, remove_labels, add_links, remove_links, comment."],
    'an argument edit_description does not take' => [...$editing(['id' => 'HUB-1']), "There's no \"id\" here. edit_description takes issue, initiative, action, text, anchor, version."],
    'an argument add_comment does not take' => ['add_comment', ['issue' => 'HUB-1', 'comment' => 'x'], "There's no \"comment\" here. add_comment takes issue, body."],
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
    ['list_issues', 'project, statuses, status_types, labels, without_labels, parent, initiative, text, ids, title, created_since, sort, cursor'],
]);

test('a real fault is still logged, and says nothing of itself', function () {
    $this->mock(SearchIssues::class)->shouldReceive('clean')->andThrow(new RuntimeException('secret detail'));

    expect(toolError($this->token, 'search_issues', ['query' => 'x']))->toBe('An internal server error occurred.')
        ->and($this->logged)->toBe(['secret detail']);
});
