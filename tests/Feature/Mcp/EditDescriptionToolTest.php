<?php

use App\Actions\Issues\CreateIssue;
use App\Models\Issue;
use App\Models\Program;
use App\Models\Project;
use App\Models\User;

beforeEach(function () {
    $this->travelTo('2026-12-28 09:00:00');
    $this->project = Project::factory()->create(['key' => 'HUB']);
    $this->token = mcpToken();
    $this->person = User::factory()->create();

    // At version 1.
    $this->create = fn (?string $description): Issue => $this->issue = app(CreateIssue::class)
        ->handle($this->person, $this->project, $this->person, 'The kettle leaks', $description);
    $this->edit = fn (string $action, string $text, ?string $anchor = null, ?int $version = null): array => toolData($this->token, 'edit_description', [
        'issue' => 'HUB-1', 'action' => $action, 'text' => $text, 'anchor' => $anchor, 'version' => $version,
    ]);
    $this->text = fn (): ?string => $this->issue->refresh()->description;

    // What a refused edit says, after checking that it saved nothing.
    $this->refused = function (array $arguments): string {
        $before = $this->issue->refresh()->getAttributes();
        $versions = $this->issue->descriptionVersions()->count();
        $this->travel(1)->hours();
        $said = toolError($this->token, 'edit_description', ['issue' => 'HUB-1', ...$arguments]);

        expect($this->issue->refresh()->getAttributes())->toBe($before)
            ->and($this->issue->descriptionVersions()->count())->toBe($versions);

        return $said;
    };
});

test('a section goes in above the agent notes, or at the end, and the rest stays byte for byte', function (string $action, ?string $anchor) {
    $top = "It drips.  \nEvery\ttime. 🎉 — café\n\n\n* one\n    * two &amp; <b>x</b>";
    $notes = ">>> Agent notes\n\n* See `kettle.php`.  \n\n>>>";
    $section = "## Update, 29 December\n\n* It's the seal.  \n  Not the lid.";
    ($this->create)("{$top}\n\n{$notes}");

    $this->travelTo('2026-12-29 10:00:00');
    $result = askHubTool($this->token, 'edit_description', ['issue' => 'HUB-1', 'action' => $action, 'text' => "\n{$section}\n\n", 'anchor' => $anchor])->json('result');

    expect($result['structuredContent'])->toBe(['id' => 'HUB-1', 'url' => url('/issues/HUB-1'), 'changed' => true, 'description_version' => 2])
        ->and($result['content'][0]['text'])->toBe("HUB-1's description is changed. It's now at version 2.")
        ->and(($this->text)())->toBe($action === 'append' ? "{$top}\n\n{$notes}\n\n{$section}" : "{$top}\n\n{$section}\n\n{$notes}")
        ->and($this->issue->updated_at->toDateTimeString())->toBe('2026-12-29 10:00:00');

    $version = $this->issue->latestDescriptionVersion()->sole();
    expect($version->body)->toBe($this->issue->description)
        ->and($version->actor->is(Program::query()->sole()))->toBeTrue()
        ->and($this->issue->descriptionAt(1))->toBe("{$top}\n\n{$notes}");
})->with([
    'above the line' => ['insert_before', '>>> Agent notes'],
    'from the middle of the line' => ['insert_before', 'Agent notes'],
    'with the blank line above it' => ['insert_before', "\n\n>>> Agent"],
    'at the end' => ['append', null],
]);

test('a block has a blank line each side, and only missing newlines are added', function (string $old, string $action, ?string $anchor, string $new) {
    ($this->create)($old);

    ($this->edit)($action, 'NEW', $anchor);

    expect(($this->text)())->toBe($new);
})->with([
    'before the first line' => ["One\nTwo", 'insert_before', 'One', "NEW\n\nOne\nTwo"],
    'after the last line' => ["One\nTwo", 'insert_after', 'Two', "One\nTwo\n\nNEW"],
    'before, one newline' => ["One\nTwo", 'insert_before', 'Two', "One\n\nNEW\n\nTwo"],
    'after, one newline' => ["One\nTwo", 'insert_after', 'One', "One\n\nNEW\n\nTwo"],
    'before, a blank line' => ["One\n\nTwo", 'insert_before', 'Two', "One\n\nNEW\n\nTwo"],
    'after, a blank line' => ["One\n\nTwo", 'insert_after', 'One', "One\n\nNEW\n\nTwo"],
    'before, three newlines' => ["One\n\n\nTwo", 'insert_before', 'Two', "One\n\n\nNEW\n\nTwo"],
    'after, three newlines' => ["One\n\n\nTwo", 'insert_after', 'One', "One\n\nNEW\n\n\nTwo"],
    'after, a blank line with spaces' => ["One\n  \nTwo", 'insert_after', 'One', "One\n\nNEW\n  \nTwo"],
    'before, mid-line' => ["One\nabc def\nTwo", 'insert_before', 'c d', "One\n\nNEW\n\nabc def\nTwo"],
    'after, mid-line' => ["One\nabc def\nTwo", 'insert_after', 'c d', "One\nabc def\n\nNEW\n\nTwo"],
    'before, over two lines' => ["One\nabc\ndef\nTwo", 'insert_before', "c\nd", "One\n\nNEW\n\nabc\ndef\nTwo"],
    'after, over two lines' => ["One\nabc\ndef\nTwo", 'insert_after', "c\r\nd", "One\nabc\ndef\n\nNEW\n\nTwo"],
    'after, a newline at its end' => ["One\nTwo", 'insert_after', "One\n", "One\n\nNEW\n\nTwo"],
    'before, only a blank line' => ["One\n\nTwo", 'insert_before', "\n\n", "One\n\nNEW\n\nTwo"],
    'after, only a blank line' => ["One\n\nTwo", 'insert_after', "\n\n", "One\n\nNEW\n\nTwo"],
    'at the end' => ['One', 'append', null, "One\n\nNEW"],
    'an indented line is kept whole' => ["One\n    two", 'insert_before', 'two', "One\n\nNEW\n\n    two"],
]);

test('the first text goes in with append, and with replace_all', function (string $action, ?int $version) {
    ($this->create)(null);

    expect(($this->edit)($action, "\n\nNow there is one.\n", version: $version)['description_version'])->toBe(2)
        ->and(($this->text)())->toBe('Now there is one.');
})->with([['append', null], ['replace_all', 1]]);

test('an anchor that is not there exactly once is refused, and changes nothing', function (?string $description, string $anchor, string $message, string $action) {
    ($this->create)($description);

    expect(($this->refused)(['action' => $action, 'text' => 'NEW', 'anchor' => $anchor]))->toBe("{$message} Nothing was changed.");
})->with([
    'missing' => ['One.', 'Two.', "The anchor isn't in the description. It has to match exactly, spaces and line breaks included."],
    'in other capitals' => ['One.', 'one.', "The anchor isn't in the description. It has to match exactly, spaces and line breaks included."],
    'twice' => ['One. One.', 'One.', 'The anchor appears 2 times in the description. Include more of the text around it, so it appears once.'],
    'overlapping' => ['One --- two', '--', 'The anchor appears 2 times in the description. Include more of the text around it, so it appears once.'],
    'no description' => [null, 'One.', 'The description is empty, so no anchor is in it. Use append.'],
])->with(['insert_before', 'insert_after', 'replace_text']);

test('replace_text swaps exactly the anchor, spaces and all', function (string $anchor, string $text, string $new) {
    ($this->create)("One two  three.\n- a\n- b");

    ($this->edit)('replace_text', $text, $anchor);

    expect(($this->text)())->toBe($new);
})->with([
    'a word' => ['two', 'TWO', "One TWO  three.\n- a\n- b"],
    'spaces at its ends' => [' two  ', '-', "One-three.\n- a\n- b"],
    'an item in a list' => ["- a\n", "- a\n- a2\n", "One two  three.\n- a\n- a2\n- b"],
    'deleting' => [' two ', '', "One three.\n- a\n- b"],
    'text that looks like a pattern' => ['two', '$0 \\1', "One \$0 \\1  three.\n- a\n- b"],
]);

test('an anchor with spaces at its ends is not trimmed on the way in', function () {
    ($this->create)('One two');

    expect(($this->refused)(['action' => 'replace_text', 'text' => 'NEW', 'anchor' => ' One']))->toContain("The anchor isn't in the description.")
        ->and(($this->refused)(['action' => 'insert_after', 'text' => 'NEW', 'anchor' => "two\n"]))->toContain("The anchor isn't in the description.");
});

test('replace_all needs the current version, and gives the next', function () {
    ($this->create)('One.');
    $read = fn (): int => toolData($this->token, 'get_issue', ['id' => 'HUB-1'])['description_version'];

    expect(($this->refused)(['action' => 'replace_all', 'text' => 'Two.']))
        ->toBe('Give version for replace_all: the description_version you read with the description. Nothing was changed.');

    $next = ($this->edit)('replace_all', 'Two.', version: $read())['description_version'];
    expect(($this->text)())->toBe('Two.')->and($next)->toBe(2)->and($read())->toBe(2);

    foreach ([1, 3] as $wrong) {
        expect(($this->refused)(['action' => 'replace_all', 'text' => 'Three.', 'version' => $wrong]))
            ->toBe("The description is at version 2, not {$wrong}. Read it again, and make the change to that. Nothing was changed.");
    }

    expect(($this->edit)('replace_all', '', version: $next)['description_version'])->toBe(3)
        ->and(($this->text)())->toBeNull();
});

test('a version given with a partial edit has to be current too', function () {
    ($this->create)('One.');
    ($this->edit)('append', 'Two.', version: 1);

    expect(($this->refused)(['action' => 'append', 'text' => 'Three.', 'version' => 1]))->toContain('The description is at version 2, not 1.')
        ->and(($this->edit)('append', 'Three.')['description_version'])->toBe(3);
});

test('a block sent twice goes in once', function (string $old, string $action, string $text, ?string $anchor) {
    ($this->create)($old);
    expect(($this->edit)($action, $text, $anchor)['changed'])->toBeTrue();
    $after = ($this->text)();
    $this->travel(1)->minutes();

    $result = askHubTool($this->token, 'edit_description', ['issue' => 'HUB-1', 'action' => $action, 'text' => $text, 'anchor' => $anchor])->json('result');

    expect($result['content'][0]['text'])->toBe("HUB-1's description already says that, so nothing was changed. It's at version 2.")
        ->and($result['structuredContent']['changed'])->toBeFalse()
        ->and($result['structuredContent']['description_version'])->toBe(2)
        ->and(($this->text)())->toBe($after)
        ->and($this->issue->updated_at->toDateTimeString())->toBe('2026-12-28 09:00:00');
})->with([
    'at the end' => ["One\n\nTwo", 'append', "NEW\n\nmore", null],
    'at the end, with spaces saving trims' => ['One', 'append', 'NEW  ', null],
    'as the first text' => ['', 'append', '    NEW', null],
    'above' => ["One\nTwo", 'insert_before', "NEW\r\nmore", 'Two'],
    'above the first line, with spaces saving trims' => ['One', 'insert_before', '    NEW', 'One'],
    'below' => ["One\nTwo", 'insert_after', 'NEW', 'One'],
    'below the last line' => ['One', 'insert_after', 'NEW  ', 'One'],
    'with a null byte' => ['One', 'append', "N\0EW", null],
]);

test('text that only looks like the block is not taken for it', function (string $old, string $action, ?string $anchor, string $new) {
    ($this->create)($old);

    expect(($this->edit)($action, '- b', $anchor)['changed'])->toBeTrue()
        ->and(($this->text)())->toBe($new);
})->with([
    'the end of a list' => ["- a\n- b", 'append', null, "- a\n- b\n\n- b"],
    'the end of a line' => ["One\n\nTwo - b", 'append', null, "One\n\nTwo - b\n\n- b"],
    'the start of a list' => ["One\n\n- b\n- c", 'insert_after', 'One', "One\n\n- b\n\n- b\n- c"],
    'the start of a line' => ["One\n\n- bee", 'insert_after', 'One', "One\n\n- b\n\n- bee"],
    'right against the anchor' => ["- b\nOne", 'insert_before', 'One', "- b\n\n- b\n\nOne"],
]);

test('a replacement sent twice is refused once its anchor has gone', function () {
    ($this->create)('One two.');
    ($this->edit)('replace_text', 'three', 'two');

    expect(($this->refused)(['action' => 'replace_text', 'text' => 'three', 'anchor' => 'two']))->toContain("The anchor isn't in the description.");
});

test('a description can grow to 100,000 characters, and a longer one can only shrink', function () {
    ($this->create)(str_repeat('é', 99_990));
    expect(($this->edit)('append', str_repeat('a', 8))['changed'])->toBeTrue()
        ->and(($this->refused)(['action' => 'append', 'text' => 'b']))
        ->toBe('A description can be 100,000 characters at most, and this would make it 100003. Shorten the text, or put some of it in a comment. Nothing was changed.');

    $this->issue->forceFill(['description' => str_repeat('a', 100_500).'END'])->save();
    expect(($this->edit)('replace_text', 'EN', 'END')['changed'])->toBeTrue()
        ->and(($this->refused)(['action' => 'replace_text', 'text' => 'END', 'anchor' => 'EN']))->toContain('100,000 characters at most');
});
