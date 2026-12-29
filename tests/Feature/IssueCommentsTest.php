<?php

use App\Actions\Issues\AddComment;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Upload;
use App\Models\User;

beforeEach(function () {
    $this->person = User::factory()->create(['name' => 'Test Person', 'email' => 'person@example.com']);
    $this->issue = Issue::factory()->create(['reporter_id' => $this->person->id]);
});

test("a person's comment is theirs", function () {
    $comment = app(AddComment::class)->handle($this->person, $this->issue, 'Looks right.');

    expect($comment->fresh()->actor_type)->toBe('user')
        ->and($comment->fresh()->actor->actorName())->toBe('Test Person')
        ->and($comment->fresh()->body)->toBe('Looks right.')
        ->and($comment->fresh()->created_at)->not->toBeNull()
        ->and($comment->issue_id)->toBe($this->issue->id);
});

test("a program's comment is the program's, not the reporter's", function () {
    $program = Program::factory()->create(['name' => 'Factory']);

    $comment = app(AddComment::class)->handle($program, $this->issue, 'Picked up.');

    expect($comment->fresh()->actor_type)->toBe('program')
        ->and($comment->fresh()->actor->actorName())->toBe('Factory');
});

test('comments are listed oldest first, including within the same second', function () {
    $add = fn (string $body) => app(AddComment::class)->handle($this->person, $this->issue, $body);

    $this->freezeSecond();
    $add('first');

    $this->travel(1)->minutes();
    $add('second');
    $add('third, in the same second');

    Comment::factory()->for($this->issue)->create(['body' => 'brought in late', 'created_at' => now()->subDay()]);

    expect($this->issue->comments()->pluck('body')->all())
        ->toBe(['brought in late', 'first', 'second', 'third, in the same second']);
});

test("a comment moves the issue's updated_at forward, whoever wrote it", function (Closure $author) {
    $other = Issue::factory()->create();
    $before = $this->issue->updated_at;
    $otherBefore = $other->updated_at;

    $this->travel(1)->hours();
    app(AddComment::class)->handle($author(), $this->issue, 'A comment.');

    expect($this->issue->updated_at->isAfter($before))->toBeTrue()
        ->and($this->issue->fresh()->updated_at->equalTo($this->issue->updated_at))->toBeTrue()
        ->and($other->fresh()->updated_at->equalTo($otherBefore))->toBeTrue();
})->with([
    'a person' => [fn () => User::factory()->create()],
    'a program' => [fn () => Program::factory()->create()],
]);

test('a blank comment is refused and changes nothing', function (string $body) {
    $before = $this->issue->updated_at;

    $this->travel(1)->hours();
    $errors = refusal(fn () => app(AddComment::class)->handle($this->person, $this->issue, $body));

    expect($errors)->toHaveKey('body')
        ->and(Comment::query()->count())->toBe(0)
        ->and($this->issue->fresh()->updated_at->equalTo($before))->toBeTrue();
})->with([
    'empty' => [''],
    'whitespace only' => ["  \n\t  "],
]);

test('a long Markdown body comes back exactly as given', function () {
    $body = "    indented code\n\n# Hand-back\n\n".str_repeat("- a line of the report  \n", 2000)."\n";

    $comment = app(AddComment::class)->handle($this->person, $this->issue, $body);

    expect($comment->fresh()->body)->toBe($body);
});

test("an image uploaded into a comment shows on the issue's page", function () {
    $upload = Upload::factory()->create(['name' => 'gate.png']);
    app(AddComment::class)->handle($this->person, $this->issue, $upload->markdown());

    $response = $this->actingAs($this->person)->get("/issues/{$this->issue->identifier()}")->assertOk();

    $image = issueDocument($response->getContent())->querySelector('li .markdown img');
    expect($image?->getAttribute('src'))->toBe("/uploads/{$upload->id}")
        ->and($image?->getAttribute('alt'))->toBe('gate.png');
});

test("a comment leaves the issue's status and its status changes alone", function () {
    $this->issue->recordStatus(IssueStatus::Todo, $this->person);
    $changes = $this->issue->statusChanges()->count();

    app(AddComment::class)->handle($this->person, $this->issue, 'A comment.');

    expect($this->issue->status)->toBe(IssueStatus::Todo)
        ->and($this->issue->statusChanges()->count())->toBe($changes);
});
