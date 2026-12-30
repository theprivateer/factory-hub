<?php

use App\Models\Comment;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\Upload;

beforeEach(function () {
    $this->travelTo('2026-12-29 08:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->issue = Issue::factory()->inProject($this->project)->create();
    $this->token = mcpToken();
    $this->factory = Program::query()->sole();
});

/**
 * @return array<string, mixed>
 */
function commentsPage(string $token, ?string $cursor = null): array
{
    return toolData($token, 'list_comments', ['issue' => 'HUB-1', ...($cursor === null ? [] : ['cursor' => $cursor])]);
}

test('a comment comes with its author, time, text and files', function () {
    $upload = Upload::factory()->create(['name' => 'log.txt', 'mime_type' => 'text/plain', 'size' => 12]);
    $body = "Picked up. 🎉 a/b  \n[log.txt](/uploads/{$upload->id})";
    $comment = Comment::factory()->for($this->issue)->by($this->factory)->create(['body' => $body]);

    $result = askHubTool($this->token, 'list_comments', ['issue' => 'hub-1'])->json('result');

    expect($result['content'][0]['text'])->toBe('1 of 1 comment on HUB-1, oldest first.')
        ->and(json_decode($result['content'][1]['text'], true))->toBe($result['structuredContent'])
        ->and($result['content'][1]['text'])->toContain('🎉 a/b')
        ->and($result['structuredContent'])->toBe([
            'issue' => 'HUB-1',
            'total' => 1,
            'comments' => [[
                'id' => $comment->id,
                'author' => ['type' => 'program', 'name' => 'Factory'],
                'created_at' => '2026-12-29T08:00:00Z',
                'body' => $body,
                'files' => [['id' => $upload->id, 'name' => 'log.txt', 'mime_type' => 'text/plain', 'size' => 12, 'url' => url("/uploads/{$upload->id}")]],
            ]],
            'next_cursor' => null,
        ]);
});

test('an issue with no comments has an empty list', function () {
    expect(commentsPage($this->token))->toBe(['issue' => 'HUB-1', 'total' => 0, 'comments' => [], 'next_cursor' => null]);
});

test('every comment comes once, oldest first, across pages, with ties and new ones arriving', function () {
    // Made out of order, several in each second, so that neither the ids nor the times alone give the order.
    foreach (range(0, 119) as $i) {
        Comment::factory()->for($this->issue)->by($this->factory)->create([
            'created_at' => now()->addSeconds(intdiv(($i * 37) % 120, 7)),
        ]);
    }
    Comment::factory()->create();

    $first = askHubTool($this->token, 'list_comments', ['issue' => 'HUB-1'])->json('result');
    expect($first['content'][0]['text'])->toBe('50 of 120 comments on HUB-1, oldest first. There are more: call again with next_cursor as cursor.');

    $this->travel(1)->hours();
    $late = Comment::factory()->for($this->issue)->by($this->factory)->create();

    $page = $first['structuredContent'];
    $sizes = [count($page['comments'])];
    $ids = array_column($page['comments'], 'id');

    while ($page['next_cursor'] !== null) {
        $page = commentsPage($this->token, $page['next_cursor']);
        $sizes[] = count($page['comments']);
        $ids = [...$ids, ...array_column($page['comments'], 'id')];
    }

    expect($sizes)->toBe([50, 50, 21])
        ->and($page['total'])->toBe(121)
        ->and($ids)->toBe(Comment::query()->where('issue_id', $this->issue->id)->orderBy('created_at')->orderBy('id')->pluck('id')->all())
        ->and(end($ids))->toBe($late->id);
});

test('a page stops at 60,000 characters, counting characters and not bytes', function (array $lengths, array $pages) {
    foreach ($lengths as $length) {
        Comment::factory()->for($this->issue)->by($this->factory)->create(['body' => str_repeat('é', $length)]);
    }

    $given = [];
    $cursor = null;

    do {
        $page = commentsPage($this->token, $cursor);
        $given[] = array_map(fn (array $comment): int => mb_strlen($comment['body']), $page['comments']);
        $cursor = $page['next_cursor'];
    } while ($cursor !== null);

    expect($given)->toBe($pages);
})->with([
    'exactly the limit' => [[30000, 30000, 1], [[30000, 30000], [1]]],
    'one over' => [[30000, 30001], [[30000], [30001]]],
    'three that do not fit together' => [[25000, 25000, 25000], [[25000, 25000], [25000]]],
    'one longer than a page, alone and whole' => [[10, 70000, 10], [[10], [70000], [10]]],
]);

test("another issue's cursor is refused, and so is another tool's", function () {
    Comment::factory()->for($this->issue)->by($this->factory)->count(51)->create();
    $other = Issue::factory()->inProject($this->project)->create();
    Comment::factory()->for($other)->by($this->factory)->create();
    $cursor = commentsPage($this->token)['next_cursor'];
    $refused = "That cursor isn't from this tool. Leave it out to start again.";

    expect(toolError($this->token, 'list_comments', ['issue' => 'HUB-2', 'cursor' => $cursor]))->toBe($refused)
        ->and(toolError($this->token, 'search_issues', ['query' => 'x', 'cursor' => $cursor]))->toBe($refused);
});
