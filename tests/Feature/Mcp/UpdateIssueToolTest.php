<?php

use App\Actions\Issues\AddComment;
use App\Actions\Issues\CreateIssue;
use App\Enums\IssuePriority;
use App\Enums\IssueStatus;
use App\Models\Comment;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\IssueChange;
use App\Models\IssueLink;
use App\Models\IssueStatusChange;
use App\Models\Label;
use App\Models\LabelGroup;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Passport\ClientRepository;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB', 'name' => 'Hub']);
    $this->token = mcpToken();
    $this->program = Program::query()->sole();
    $this->person = User::factory()->create(['name' => 'Ada Member', 'email' => 'ada@example.com']);
    $this->ready = Label::factory()->create(['name' => 'agent-ready']);
    $this->blocked = Label::factory()->create(['name' => 'agent-run-blocked']);

    $this->issue = app(CreateIssue::class)->handle($this->person, $this->project, $this->person, 'The kettle leaks', 'It drips.', IssueStatus::Todo);
    $this->issue->labels()->attach($this->ready);

    $this->update = fn (array $arguments): array => toolData($this->token, 'update_issue', ['id' => 'HUB-1', ...$arguments]);
    $this->refused = fn (array $arguments): string => toolError($this->token, 'update_issue', ['id' => 'HUB-1', ...$arguments]);
    $this->labels = fn (): array => $this->issue->labels()->orderBy('name')->pluck('name')->all();
    $this->links = fn (string $id): array => array_map(
        fn (array $issues): array => array_column($issues, 'id'),
        array_filter(toolData($this->token, 'get_issue', ['id' => $id])['links']),
    );

    // Everything a call could have changed, in every issue.
    $this->everything = fn (): array => [
        Issue::query()->orderBy('id')->get()->map->getAttributes()->all(),
        DB::table('issue_label')->orderBy('issue_id')->orderBy('label_id')->get(['issue_id', 'label_id'])->map(fn (object $row): array => (array) $row)->all(),
        IssueLink::query()->orderBy('id')->get()->map->getAttributes()->all(),
        IssueChange::query()->count(),
        IssueStatusChange::query()->count(),
        Comment::query()->count(),
    ];
});

test('the factory claims, blocks and hands back an issue in one call each, as itself', function (array $arguments, string $status, array $labels, array $changes) {
    $this->travelTo('2026-12-29 10:00:00');
    $changesBefore = IssueChange::query()->max('id') ?? 0;
    $movesBefore = IssueStatusChange::query()->max('id');

    $result = askHubTool($this->token, 'update_issue', ['id' => 'HUB-1', ...$arguments])->assertOk()->json('result');
    $comment = Comment::query()->sole();

    expect($result['content'][0]['text'])->toBe('HUB-1: '.implode('. ', $changes).'.')
        ->and($result['structuredContent'])->toBe([
            'id' => 'HUB-1',
            'title' => 'The kettle leaks',
            'url' => url('/issues/HUB-1'),
            'status' => $status,
            'status_type' => $this->issue->refresh()->status->type()->value,
            'priority' => 'No priority',
            'labels' => array_map(fn (string $name): array => ['name' => $name, 'group' => null], $labels),
            'initiative' => null,
            'parent' => null,
            'changes' => $changes,
            'comment_id' => $comment->id,
        ])
        ->and($this->issue->status->label())->toBe($status)
        ->and(($this->labels)())->toBe($labels)
        ->and($comment->body)->toBe($arguments['comment']);

    $made = [
        $comment,
        ...IssueChange::query()->where('id', '>', $changesBefore)->get(),
        ...IssueStatusChange::query()->where('id', '>', $movesBefore)->get(),
    ];
    expect($made)->toHaveCount(count($changes));

    foreach ($made as $change) {
        expect($change->actor->is($this->program))->toBeTrue();
    }

    // Sent again, as after an answer was lost.
    $before = ($this->everything)();
    $this->travel(1)->minutes();
    $again = ($this->update)($arguments);

    expect($again['changes'])->toBe([])
        ->and($again['comment_id'])->toBe($comment->id)
        ->and(($this->everything)())->toBe($before);
})->with([
    'claim' => [
        ['status' => 'In Progress', 'comment' => 'Picked up.'],
        'In Progress', ['agent-ready'], ['Status: Todo to In Progress', 'Comment added'],
    ],
    'block' => [
        ['remove_labels' => ['agent-ready'], 'add_labels' => ['agent-run-blocked'], 'comment' => 'It needs an answer.'],
        'Todo', ['agent-run-blocked'], ['Removed label agent-ready', 'Added label agent-run-blocked', 'Comment added'],
    ],
    'hand back' => [
        ['status' => 'In Review', 'remove_labels' => ['agent-ready'], 'comment' => 'Ready to look at.'],
        'In Review', [], ['Status: Todo to In Review', 'Removed label agent-ready', 'Comment added'],
    ],
]);

test('a repeated comment beside a real change is not added, and the reply says so', function () {
    $claim = ['status' => 'In Progress', 'comment' => 'Picked up.'];
    $first = ($this->update)($claim);
    ($this->update)(['status' => 'Todo', 'comment' => 'It needs an answer.']);
    $this->travel(5)->minutes();

    $result = askHubTool($this->token, 'update_issue', ['id' => 'HUB-1', ...$claim])->assertOk()->json('result');

    expect($result['content'][0]['text'])->toBe("HUB-1: Status: Todo to In Progress. The same comment was already there, so it wasn't added again.")
        ->and($result['structuredContent']['changes'])->toBe(['Status: Todo to In Progress'])
        ->and($result['structuredContent']['comment_id'])->toBe($first['comment_id'])
        ->and(Comment::query()->count())->toBe(2);
});

test('a person connected makes the changes as themselves', function () {
    app(ClientRepository::class)->createPersonalAccessGrantClient('Hub people', 'users');
    $token = $this->person->createToken('Laptop', ['mcp:use'])->accessToken;

    toolData($token, 'update_issue', ['id' => ' hub-1 ', 'status' => 'Done', 'comment' => 'Fixed.']);

    expect($this->issue->statusChanges()->get()->last()->actor->is($this->person))->toBeTrue()
        ->and(Comment::query()->sole()->actor->is($this->person))->toBeTrue();
});

test('when one part is refused, nothing at all is changed', function (array $refused, string $message) {
    Issue::factory()->inProject($this->project)->create();
    $old = Label::factory()->retired()->create(['name' => 'old']);
    ($this->update)(['add_links' => ['blocked_by' => ['HUB-2']]]);
    Issue::query()->where('number', 2)->sole()->update(['parent_id' => $this->issue->id]);
    $elsewhere = Initiative::factory()->create(['id' => 7, 'name' => 'Elsewhere']);
    $before = ($this->everything)();
    $this->travel(1)->hours();

    $said = ($this->refused)([
        'title' => 'A new title',
        'status' => 'In Progress',
        'priority' => 'High',
        'add_labels' => ['agent-run-blocked'],
        'remove_labels' => ['agent-ready'],
        'comment' => 'Picked up.',
        ...$refused,
    ]);

    expect($said)->toBe("{$message} Nothing was changed.")
        ->and(($this->everything)())->toBe($before);
})->with([
    'a retired label' => [['add_labels' => ['agent-run-blocked', 'old']], "old is retired and can't be added."],
    'a link that makes a loop' => [['add_links' => ['blocks' => ['HUB-2']]], "HUB-2 already blocks HUB-1, directly or through other issues, so HUB-1 can't block it."],
    'a link to itself' => [['add_links' => ['related' => ['HUB-1']]], "An issue can't be linked to itself."],
    'a parent that is under it' => [['parent' => 'HUB-2'], "HUB-2 is under HUB-1, so it can't be its parent."],
    'its own parent' => [['parent' => 'HUB-1'], "An issue can't be its own parent."],
    "another project's initiative" => [['initiative' => 7], 'Elsewhere is in another project.'],
    'a blank comment, the last thing done' => [['comment' => "  \n "], "A comment can't be blank."],
    'a blank title' => [['title' => '  '], 'The title field is required.'],
    'a title too long' => [['title' => str_repeat('a', 256)], 'The title field must not be greater than 255 characters.'],
    'Duplicate with no original' => [['status' => 'Duplicate'], "Give duplicate_of: the original's id."],
]);

test('a fault half way changes nothing, is logged, and says nothing of itself', function () {
    config(['app.debug' => false]);
    $logged = [];
    Event::listen(function (MessageLogged $message) use (&$logged): void {
        $logged[] = $message->message;
    });
    $before = ($this->everything)();
    $this->mock(AddComment::class)->shouldReceive('handle')->andThrow(new RuntimeException('secret detail'));

    expect(($this->refused)(['status' => 'Done', 'comment' => 'Fixed.']))->toBe('An internal server error occurred.')
        ->and($logged)->toBe(['secret detail'])
        ->and(($this->everything)())->toBe($before);
});

test('labels not named stay, and one that is there or gone already changes nothing', function () {
    $other = Label::factory()->create(['name' => 'kitchen']);
    $this->issue->labels()->attach($other);

    expect(($this->update)(['add_labels' => ['AGENT-RUN-BLOCKED', 'agent-run-blocked', 'Kitchen'], 'remove_labels' => []])['changes'])
        ->toBe(['Added label agent-run-blocked'])
        ->and(($this->labels)())->toBe(['agent-ready', 'agent-run-blocked', 'kitchen'])
        ->and(($this->update)(['remove_labels' => ['Agent-Ready']])['changes'])->toBe(['Removed label agent-ready'])
        ->and(($this->update)(['remove_labels' => ['agent-ready']])['changes'])->toBe([])
        ->and(($this->labels)())->toBe(['agent-run-blocked', 'kitchen']);
});

test('a retired label can still be taken off', function () {
    $this->issue->labels()->attach(Label::factory()->retired()->create(['name' => 'old']));

    expect(($this->update)(['remove_labels' => ['old']])['changes'])->toBe(['Removed label old']);
});

test('a second label from a pick-one group is refused, unless the first is taken off', function () {
    $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
    $this->issue->labels()->attach(Label::factory()->inGroup($type)->create(['name' => 'Bug']));
    Label::factory()->inGroup($type)->create(['name' => 'Feature']);

    expect(($this->refused)(['add_labels' => ['Feature']]))
        ->toBe('HUB-1 already has Bug, and can have only one Type label. To swap it for Feature, put Bug in remove_labels. Nothing was changed.')
        ->and(($this->labels)())->toBe(['agent-ready', 'Bug']);

    $data = ($this->update)(['add_labels' => ['Feature'], 'remove_labels' => ['Bug']]);

    expect($data['changes'])->toBe(['Removed label Bug', 'Added label Feature'])
        ->and($data['labels'])->toBe([['name' => 'agent-ready', 'group' => null], ['name' => 'Feature', 'group' => 'Type']])
        ->and(($this->refused)(['remove_labels' => ['Feature'], 'add_labels' => ['Bug', 'Feature']]))
        ->toBe('Feature is in both add_labels and remove_labels. Leave it out of one. Nothing was changed.');
});

test('two new labels from a pick-one group are refused', function () {
    $type = LabelGroup::factory()->pickOne()->create(['name' => 'Type']);
    Label::factory()->inGroup($type)->create(['name' => 'Bug']);
    Label::factory()->inGroup($type)->create(['name' => 'Feature']);

    expect(($this->refused)(['add_labels' => ['Feature', 'Bug']]))
        ->toBe('An issue can have only one Type label: Bug and Feature. Nothing was changed.');
});

test('each kind of link lands the right way round, and comes off again', function (string $kind, string $fromOther, string $added, string $removed) {
    Issue::factory()->inProject($this->project)->create();

    $data = ($this->update)(['add_links' => [$kind => ['hub-002']]]);

    expect($data['changes'])->toBe([$added])
        ->and(($this->links)('HUB-1'))->toBe([$kind => ['HUB-2']])
        ->and(($this->links)('HUB-2'))->toBe([$fromOther => ['HUB-1']])
        ->and(($this->update)(['add_links' => [$kind => ['HUB-2']]])['changes'])->toBe([])
        ->and(($this->update)(['remove_links' => [$kind => ['HUB-2']]])['changes'])->toBe([$removed])
        ->and(($this->links)('HUB-1'))->toBe([])
        ->and(($this->links)('HUB-2'))->toBe([])
        ->and(($this->update)(['remove_links' => [$kind => ['HUB-2']]])['changes'])->toBe([]);
})->with([
    ['blocks', 'blocked_by', 'Now blocks HUB-2', 'No longer blocks HUB-2'],
    ['blocked_by', 'blocks', 'Now blocked by HUB-2', 'No longer blocked by HUB-2'],
    ['related', 'related', 'Now related to HUB-2', 'No longer related to HUB-2'],
]);

test('links of several kinds, in several projects, go on and off in one call', function () {
    $shed = Project::factory()->create(['key' => 'SHED']);
    Issue::factory()->inProject($this->project)->count(2)->create();
    Issue::factory()->inProject($shed)->create();
    ($this->update)(['add_links' => ['blocks' => ['HUB-2']]]);

    // The direction is turned round, which would be a loop if the old one weren't removed first.
    $data = ($this->update)([
        'remove_links' => ['blocks' => ['HUB-2']],
        'add_links' => ['blocked_by' => ['HUB-2', 'SHED-1'], 'related' => ['HUB-3'], 'blocks' => null],
    ]);

    expect($data['changes'])->toBe(['No longer blocks HUB-2', 'Now related to HUB-3', 'Now blocked by HUB-2', 'Now blocked by SHED-1'])
        ->and(($this->links)('HUB-1'))->toBe(['related' => ['HUB-3'], 'blocked_by' => ['HUB-2', 'SHED-1']]);
});

test('a link both added and removed is refused, from either end', function (int $from) {
    Issue::factory()->inProject($this->project)->create();
    $other = $from === 1 ? 'HUB-2' : 'HUB-1';

    expect(toolError($this->token, 'update_issue', ['id' => "HUB-{$from}", 'add_links' => ['related' => [$other]], 'remove_links' => ['related' => [$other]]]))
        ->toBe("related {$other} is in both add_links and remove_links. Leave it out of one. Nothing was changed.");
})->with([1, 2]);

test('duplicate_of moves an issue to Duplicate, to another original, and another status moves it out', function () {
    Issue::factory()->inProject($this->project)->count(2)->create();

    $data = ($this->update)(['duplicate_of' => 'HUB-2']);
    expect($data['changes'])->toBe(['Status: Todo to Duplicate', 'Now a duplicate of HUB-2'])
        ->and($data['status'])->toBe('Duplicate')
        ->and($data['status_type'])->toBe('duplicate')
        ->and(($this->links)('HUB-2'))->toBe(['duplicated_by' => ['HUB-1']]);

    // The same again, with and without the status beside it.
    expect(($this->update)(['duplicate_of' => 'HUB-2', 'status' => 'Duplicate'])['changes'])->toBe([])
        ->and(($this->update)(['status' => 'Duplicate'])['changes'])->toBe([]);

    expect(($this->update)(['duplicate_of' => 'HUB-3'])['changes'])->toBe(['No longer a duplicate of HUB-2', 'Now a duplicate of HUB-3'])
        ->and(($this->links)('HUB-1'))->toBe(['duplicate_of' => ['HUB-3']])
        ->and(($this->links)('HUB-2'))->toBe([]);

    expect(($this->update)(['status' => 'Backlog'])['changes'])->toBe(['Status: Duplicate to Backlog', 'No longer a duplicate of HUB-3'])
        ->and(($this->links)('HUB-3'))->toBe([]);
});

test('duplicates are refused with another status, in links, of itself and in a loop', function (array $arguments, string $message) {
    Issue::factory()->inProject($this->project)->create();
    toolData($this->token, 'update_issue', ['id' => 'HUB-2', 'duplicate_of' => 'HUB-1']);

    expect(($this->refused)($arguments))->toBe("{$message} Nothing was changed.");
})->with([
    'another status' => [['duplicate_of' => 'HUB-2', 'status' => 'Done'], "duplicate_of moves the issue to Duplicate, so it can't go with the status Done. Give one of them."],
    'added as a link' => [['add_links' => ['duplicate_of' => ['HUB-2']]], "add_links doesn't take duplicate_of. To mark a duplicate, call update_issue on the duplicate with duplicate_of. To undo it, give the duplicate another status."],
    'removed as a link' => [['remove_links' => ['duplicated_by' => ['HUB-2']]], "remove_links doesn't take duplicated_by. To mark a duplicate, call update_issue on the duplicate with duplicate_of. To undo it, give the duplicate another status."],
    'of itself' => [['duplicate_of' => 'HUB-1'], "An issue can't be linked to itself."],
    'in a loop' => [['duplicate_of' => 'HUB-2'], "HUB-2 is already a duplicate of HUB-1, directly or through other issues, so HUB-1 can't be a duplicate of it."],
]);

test('the title changes, trimmed, and the same one changes nothing', function () {
    $data = ($this->update)(['title' => '  The kettle drips ']);

    expect($data['title'])->toBe('The kettle drips')
        ->and($data['changes'])->toBe(['Title: "The kettle leaks" to "The kettle drips"'])
        ->and(($this->update)(['title' => 'The kettle drips'])['changes'])->toBe([])
        ->and($this->issue->refresh()->title)->toBe('The kettle drips')
        ->and($this->issue->fieldChanges()->sole()->actor->is($this->program))->toBeTrue()
        ->and(($this->update)(['title' => str_repeat('é', 255)])['title'])->toBe(str_repeat('é', 255));
});

test('the priority changes, and none can be named either way', function (string $none) {
    expect(($this->update)(['priority' => 'High'])['changes'])->toBe(['Priority: No priority to High'])
        ->and($this->issue->refresh()->priority)->toBe(IssuePriority::High)
        ->and(($this->update)(['priority' => null, 'status' => 'Done'])['priority'])->toBe('High')
        ->and(($this->update)(['priority' => $none])['changes'])->toBe(['Priority: High to No priority']);
})->with(['None', 'No priority']);

test('an initiative and a parent are set, kept when null, and cleared', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round', 'status' => 'planned']);
    $parent = Issue::factory()->inProject($this->project)->create(['title' => 'Kitchen']);

    $data = ($this->update)(['initiative' => $initiative->id, 'parent' => 'HUB-2']);
    expect($data['changes'])->toBe(['Initiative: none to Tea round', 'Parent: none to HUB-2'])
        ->and($data['initiative'])->toBe(['id' => $initiative->id, 'name' => 'Tea round', 'status' => 'Planned', 'url' => url("/initiatives/{$initiative->id}")])
        ->and($data['parent'])->toBe(['id' => 'HUB-2', 'title' => 'Kitchen', 'status' => 'Triage', 'status_type' => 'triage', 'url' => url('/issues/HUB-2')]);

    expect(($this->update)(['initiative' => null, 'parent' => null, 'priority' => 'Low'])['changes'])->toBe(['Priority: No priority to Low'])
        ->and($this->issue->refresh()->parent_id)->toBe($parent->id);

    expect(($this->update)(['clear' => ['initiative', 'parent']])['changes'])->toBe(['Initiative: Tea round to none', 'Parent: HUB-2 to none'])
        ->and(($this->update)(['clear' => ['parent']])['changes'])->toBe([]);
});

test('an initiative called none is still a change, set and cleared', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'none']);

    expect(($this->update)(['initiative' => $initiative->id])['changes'])->toBe(['Initiative: none to none'])
        ->and($this->issue->refresh()->initiative_id)->toBe($initiative->id)
        ->and(($this->update)(['initiative' => $initiative->id])['changes'])->toBe([])
        ->and(($this->update)(['clear' => ['initiative']])['changes'])->toBe(['Initiative: none to none'])
        ->and($this->issue->refresh()->initiative_id)->toBeNull();
});

test('an initiative renamed during the call is not reported as a move', function () {
    $initiative = Initiative::factory()->inProject($this->project)->create(['name' => 'Tea round']);
    $this->issue->update(['initiative_id' => $initiative->id]);
    // As if someone else renamed it between the two reads.
    IssueStatusChange::created(fn () => $initiative->update(['name' => 'Coffee round']));

    $data = ($this->update)(['status' => 'Done']);

    expect($data['changes'])->toBe(['Status: Todo to Done'])
        ->and($data['initiative']['name'])->toBe('Coffee round');
});

test('setting and clearing the same thing is refused', function (array $arguments, string $field) {
    Initiative::factory()->inProject($this->project)->create(['id' => 7]);
    Issue::factory()->inProject($this->project)->create();

    expect(($this->refused)($arguments))->toBe("{$field} is both given and in clear. Give one of them. Nothing was changed.");
})->with([
    [['initiative' => 7, 'clear' => ['initiative']], 'initiative'],
    [['parent' => 'HUB-2', 'clear' => ['initiative', 'parent']], 'parent'],
]);

test('no reply holds a description, a comment or an email address', function () {
    $answer = askHubTool($this->token, 'update_issue', ['id' => 'HUB-1', 'status' => 'Done', 'comment' => 'Words of the comment.']);

    expect($answer->getContent())->not->toContain('It drips')
        ->not->toContain('Words of the comment')
        ->not->toContain('example.com');
});
