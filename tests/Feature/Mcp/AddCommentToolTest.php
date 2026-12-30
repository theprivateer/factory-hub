<?php

use App\Models\Comment;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Laravel\Passport\ClientRepository;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->issue = Issue::factory()->inProject($this->project)->create();
    $this->token = mcpToken();
    $this->travelTo('2026-12-29 10:00:00');
    $this->add = fn (string $body, string $issue = 'HUB-1', ?string $token = null): array => toolData($token ?? $this->token, 'add_comment', ['issue' => $issue, 'body' => $body]);
});

test("a program's comment is kept exactly as given, as the program's", function () {
    $body = "    code\n\n# Done  \n🎉 <b>x</b>\n";

    $result = askHubTool($this->token, 'add_comment', ['issue' => 'hub-1', 'body' => $body])->assertOk()->json('result');
    $comment = Comment::query()->sole();

    expect($result['content'][0]['text'])->toBe('Comment added to HUB-1.')
        ->and($result['structuredContent'])->toBe([
            'id' => $comment->id,
            'issue' => 'HUB-1',
            'url' => url('/issues/HUB-1'),
            'created_at' => '2026-12-29T10:00:00Z',
            'added' => true,
        ])
        ->and($comment->body)->toBe($body)
        ->and($comment->actor->is(Program::query()->sole()))->toBeTrue()
        ->and($this->issue->refresh()->updated_at->toDateTimeString())->toBe('2026-12-29 10:00:00');
});

test("a person's comment is theirs", function () {
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $ada = User::factory()->create();

    ($this->add)('Looks right.', token: $ada->createToken('Laptop', ['mcp:use'])->accessToken);

    expect(Comment::query()->sole()->actor->is($ada))->toBeTrue();
});

test('a blank comment is refused, and changes nothing', function (string $body) {
    expect(toolError($this->token, 'add_comment', ['issue' => 'HUB-1', 'body' => $body]))->toBe("A comment can't be blank. Nothing was changed.")
        ->and(Comment::query()->count())->toBe(0)
        ->and($this->issue->refresh()->updated_at->toDateTimeString())->toBe('2026-12-28 09:00:00');
})->with(['', "  \n\t", "\0"]);

test('the same comment sent again within ten minutes is not added twice', function () {
    $first = ($this->add)('Picked up.');

    $this->travelTo('2026-12-29 10:10:00');
    $result = askHubTool($this->token, 'add_comment', ['issue' => 'HUB-1', 'body' => 'Picked up.'])->json('result');

    expect($result['structuredContent'])->toBe([...$first, 'added' => false])
        ->and($result['content'][0]['text'])->toStartWith('Already there')
        ->and(Comment::query()->count())->toBe(1)
        ->and($this->issue->refresh()->updated_at->toDateTimeString())->toBe('2026-12-29 10:00:00');

    $this->travelTo('2026-12-29 10:10:01');
    expect(($this->add)('Picked up.')['added'])->toBeTrue()
        ->and(Comment::query()->count())->toBe(2);
});

test('only the same words, from the same actor, on the same issue are a repeat', function () {
    Issue::factory()->inProject($this->project)->create();
    // A person with the program's id isn't the program.
    $id = Program::query()->sole()->id;
    $sameId = User::query()->find($id) ?? User::factory()->create(['id' => $id]);
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');

    ($this->add)('Picked up.');

    expect(($this->add)('Picked up')['added'])->toBeTrue()
        ->and(($this->add)('Picked up.', 'HUB-2')['added'])->toBeTrue()
        ->and(($this->add)('Picked up.', token: mcpToken(Program::factory()->create()))['added'])->toBeTrue()
        ->and(($this->add)('Picked up.', token: $sameId->createToken('Laptop', ['mcp:use'])->accessToken)['added'])->toBeTrue()
        ->and(Comment::query()->count())->toBe(5);
});
