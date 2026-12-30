<?php

use App\Models\DescriptionVersion;
use App\Models\Initiative;
use App\Models\Issue;
use App\Models\Program;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

beforeEach(function () {
    $this->person = User::factory()->create(['name' => 'Ada Member']);
    $this->program = Program::factory()->create(['name' => 'Robin Robot']);
    $this->issue = Issue::factory()->create();
    $this->actingAs($this->person);

    foreach (["One.\nOld end.", "One.\nNew end.", null, 'Four <i>now</i>. **Bold**'] as $index => $text) {
        $this->issue->recordDescription($text, $index === 1 ? $this->program : $this->person);
    }
});

function descriptionHistory(Issue|Initiative $described): Testable
{
    return Livewire::test('description-history', ['described' => $described]);
}

/**
 * What's shown above the list: its heading, then the lines removed and added.
 *
 * @return list<string>
 */
function shownChanges(Testable $page): array
{
    return [
        ...shownTexts($page, '#description-history-shown'),
        ...array_map(fn (string $line): string => "-{$line}", shownTexts($page, '.removed > div')),
        ...array_map(fn (string $line): string => "+{$line}", shownTexts($page, '.added > div')),
    ];
}

test('it reads nothing until it is opened, then lists every version without reading their texts', function () {
    DB::enableQueryLog();
    $page = descriptionHistory($this->issue)->assertDontSee('Version 4');
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'description_versions')))->toBeEmpty();

    $page->call('toggle');

    expect(array_map(fn (string $row): string => preg_replace('/ \d+ \w+ (ago|from now).*$/', '', $row), shownTexts($page, 'ol li')))->toBe([
        'Version 4 Current Ada Member',
        'Version 3 Ada Member',
        'Version 2 Robin Robot Program',
        'Version 1 Ada Member',
    ])
        ->and(shownTexts($page, 'ol time'))->toHaveCount(4)
        ->and(shownTexts($page, 'ol li:last-child button'))->toBe(['View'])
        ->and(shownTexts($page, '#toggle-description-history'))->toBe(['Description history'])
        ->and($page->versions->first()->getAttributes())->not->toHaveKey('body');

    $page->call('toggle')->assertDontSee('Version 4');
});

test('it opens on a comparison of the newest two', function () {
    expect(shownChanges(descriptionHistory($this->issue)->call('toggle')))
        ->toBe(['Version 3 to version 4', '+Four <i>now</i>. **Bold**']);
});

test('any two versions can be compared, whichever way they are chosen', function (int $from, int $to, array $shown) {
    $page = descriptionHistory($this->issue)->call('toggle')->call('chooseFrom', $from)->call('chooseTo', $to);

    expect(shownChanges($page))->toBe($shown);
})->with([
    'older to newer' => [1, 2, ['Version 1 to version 2', '-Old end.', '+New end.']],
    'newer to older' => [2, 1, ['Version 1 to version 2', '-Old end.', '+New end.']],
    'one that was cleared' => [2, 3, ['Version 2 to version 3', '-One.', '-New end.']],
    'the same twice' => [2, 2, ['Version 2 to version 2']],
]);

test('comparing a version with itself says there are no differences', function () {
    descriptionHistory($this->issue)->call('toggle')->call('chooseFrom', 4)->assertSee('No differences.');
});

test('a version is compared with the one before it, and the focus goes to what is shown', function () {
    $page = descriptionHistory($this->issue)->call('toggle')->call('compareWithPrevious', 2)
        ->assertJs("document.getElementById('description-history-shown')?.focus()");

    expect(shownChanges($page))->toBe(['Version 1 to version 2', '-Old end.', '+New end.']);
});

test('a version is shown formatted, with its HTML as text', function () {
    $page = descriptionHistory($this->issue)->call('toggle')->call('viewVersion', 4)
        ->assertJs("document.getElementById('description-history-shown')?.focus()");

    expect(shownTexts($page, '#description-history-shown'))->toBe(['Version 4'])
        ->and(shownTexts($page, '.markdown'))->toBe(['Four <i>now</i>. Bold'])
        ->and(shownTexts($page, '.markdown strong'))->toBe(['Bold'])
        ->and(shownTexts($page, '.comparison'))->toBe([]);

    $page->call('viewVersion', 3)->assertSee('No description.');
    expect(shownChanges($page->call('chooseTo', 4)))->toBe(['Version 3 to version 4', '+Four <i>now</i>. **Bold**']);
});

test('an issue with one version or none has nothing to compare', function (array $texts, string $shown) {
    $issue = Issue::factory()->create();

    foreach ($texts as $text) {
        $issue->recordDescription($text, $this->person);
    }

    $page = descriptionHistory($issue)->call('toggle')->assertSee($shown);

    expect(issueDocument($page)->querySelector('#description-history-shown'))->toBeNull();
})->with(['one' => [['One.'], 'Current'], 'none' => [[], 'No versions yet.']]);

test('an edit saved on the page is listed and compared, when it is open', function () {
    $page = descriptionHistory($this->issue);
    DB::enableQueryLog();
    $page->dispatch('description-saved')->assertDontSee('Version 4');
    expect(collect(DB::getQueryLog())->pluck('query')->filter(fn (string $query): bool => str_contains($query, 'description_versions')))->toBeEmpty();

    $page->call('toggle')->call('viewVersion', 1);

    $this->issue->recordDescription('Five.', $this->person);
    $page->dispatch('description-saved');

    expect(shownTexts($page, '#description-history-shown'))->toBe(['Version 4 to version 5'])
        ->and(shownTexts($page, 'ol li')[0])->toStartWith('Version 5 Current');
});

test('50 are listed at a time, and the focus goes to the first of the older ones', function () {
    foreach (range(5, 51) as $number) {
        $this->issue->recordDescription("Text {$number}", $this->person);
    }

    $page = descriptionHistory($this->issue)->call('toggle')->assertSee('Show older versions');
    expect(shownTexts($page, 'ol li'))->toHaveCount(50);

    $page->call('compareWithPrevious', 2);
    expect(shownTexts($page, '#description-history-shown'))->toBe(['Version 1 to version 2']);

    $page->call('showOlder')->assertDontSee('Show older versions')->assertJs("document.getElementById('view-version-1')?.focus()");
    expect(shownTexts($page, 'ol li'))->toHaveCount(51);

    $page->call('showOlder')->assertSet('limit', 100);
});

test('a number that is not one of the versions changes nothing', function (mixed $version) {
    $page = descriptionHistory($this->issue)->call('toggle');

    foreach (['chooseFrom', 'chooseTo', 'compareWithPrevious', 'viewVersion'] as $method) {
        $page->call($method, $version)->assertOk();
    }

    $page->assertSet('from', 3)->assertSet('to', 4)->assertSet('viewing', null);
})->with([
    'nothing' => [null], 'none' => [0], 'a negative number' => [-1], 'one too many' => [5],
    'more than the column holds' => [Issue::NUMBER_MAX + 1], 'text' => ['1'], 'text that is not a number' => ["one\0"],
    'a fraction' => [1.5], 'true' => [true], 'an array' => [[1]], 'nested arrays' => [[[['version' => 1]]]],
]);

test('the versions of another issue cannot be reached, nor any while it is closed', function () {
    $short = Issue::factory()->create();
    $short->recordDescription('Only one.', $this->person);

    descriptionHistory($short)->call('viewVersion', 1)->assertSet('viewing', null)
        ->call('toggle')->call('viewVersion', 4)->assertSet('viewing', null)->assertDontSee('Bold');
});

describe('an initiative', function () {
    beforeEach(function () {
        // With the issue's id, so its versions would be found if only the number were looked at.
        $this->initiative = Initiative::factory()->create(['id' => $this->issue->id]);
        DescriptionVersion::query()->insert([
            'initiative_id' => $this->initiative->id, 'version' => 1, 'body' => "Before.\nOld end.", 'created_at' => now()->subDays(3),
        ]);
        $this->initiative->recordDescription("Before.\nNew <i>end</i>.", $this->program);
    });

    test('its versions are listed, compared and shown, and one with no actor says so', function () {
        $page = descriptionHistory($this->initiative)->call('toggle');

        expect(shownTexts($page, 'ol li > div:first-child'))->toBe(['Version 2 Current Robin Robot Program 0 seconds ago', 'Version 1 Author not known 3 days ago'])
            ->and(shownChanges($page))->toBe(['Version 1 to version 2', '-Old end.', '+New <i>end</i>.']);

        $page->call('viewVersion', 1);
        expect(shownTexts($page, '#description-history-shown'))->toBe(['Version 1'])
            ->and(shownTexts($page, '.markdown'))->toBe(['Before. Old end.']);
    });

    test('the versions of an issue with the same id cannot be reached', function () {
        $page = descriptionHistory($this->initiative)->call('toggle');

        foreach (['chooseFrom', 'chooseTo', 'compareWithPrevious', 'viewVersion'] as $method) {
            $page->call($method, 4)->assertOk();
        }

        $page->assertSet('from', 1)->assertSet('to', 2)->assertSet('viewing', null)->assertDontSee('Bold');
        expect(shownTexts(descriptionHistory($this->issue)->call('toggle'), 'ol li'))->toHaveCount(4);
    });

    test('the browser cannot change what the versions are of', function () {
        expect(fn () => descriptionHistory($this->initiative)->set('described', $this->issue->id))->toThrow(CannotUpdateLockedPropertyException::class);
    });
});

test('the number of queries does not grow with the versions', function () {
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        descriptionHistory($this->issue)->call('toggle');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };
    $before = $queries();

    foreach (range(1, 10) as $number) {
        $this->issue->recordDescription("Person's {$number}", User::factory()->create());
        $this->issue->recordDescription("Program's {$number}", Program::factory()->create());
    }

    expect($before)->toBeGreaterThan(0)->and($queries())->toBe($before);
});
