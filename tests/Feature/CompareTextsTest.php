<?php

use App\Actions\Markdown\CompareTexts;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

/**
 * A comparison as lines, each with a sign for what happened to it, and its changed words in [square brackets].
 *
 * @return list<string>
 */
function comparedLines(array $comparison): array
{
    $lines = [];

    foreach ($comparison['blocks'] as $block) {
        foreach ($block['lines'] as $line) {
            $text = is_string($line) ? $line : implode('', array_map(
                fn (array $part): string => $part['changed'] ? "[{$part['text']}]" : $part['text'],
                $line['parts'],
            ));
            $lines[] = ['unchanged' => ' ', 'removed' => '-', 'added' => '+'][$block['type']].$text;
        }
    }

    return $lines;
}

/**
 * The old and new texts, put back together from a comparison.
 *
 * @return array{string, string}
 */
function rebuiltTexts(array $comparison): array
{
    $texts = [];

    foreach (['removed', 'added'] as $side) {
        $lines = [];

        foreach ($comparison['blocks'] as $block) {
            foreach (in_array($block['type'], ['unchanged', $side], true) ? $block['lines'] : [] as $line) {
                $lines[] = is_string($line) ? $line : implode('', array_column($line['parts'], 'text'));
            }
        }

        $texts[] = implode("\n", $lines);
    }

    return $texts;
}

function shownComparison(?string $old, ?string $new): HTMLDocument
{
    return HTMLDocument::createFromString('<!DOCTYPE html>'.Blade::render('<x-text-comparison :$old :$new />', ['old' => $old, 'new' => $new]), LIBXML_NOERROR);
}

test('lines are kept, removed and added, with changed words marked', function (?string $old, ?string $new, array $lines) {
    $comparison = (new CompareTexts)->handle($old, $new);

    expect(comparedLines($comparison))->toBe($lines)
        ->and($comparison['removed'])->toBe(count(array_filter($lines, fn (string $line): bool => $line[0] === '-')))
        ->and($comparison['added'])->toBe(count(array_filter($lines, fn (string $line): bool => $line[0] === '+')))
        ->and($comparison['complete'])->toBeTrue();
})->with([
    'the same text' => ["One.\nTwo.", "One.\nTwo.", [' One.', ' Two.']],
    'the same text with other line endings' => ["One.\r\nTwo.", "One.\nTwo.", [' One.', ' Two.']],
    'no text on either side' => [null, '', []],
    'no old text' => [null, "One.\n\nTwo.", ['+One.', '+', '+Two.']],
    'no new text' => ["One.\nTwo.", null, ['-One.', '-Two.']],
    'a line added' => ["One.\nThree.", "One.\nTwo.\nThree.", [' One.', '+Two.', ' Three.']],
    'a line removed' => ["One.\nTwo.\nThree.", "One.\nThree.", [' One.', '-Two.', ' Three.']],
    'an unlike line in place of another' => ["One.\nOil it.\nThree.", "One.\nPaint.\nThree.", [' One.', '-Oil it.', '+Paint.', ' Three.']],
    'a word in a long paragraph' => [
        'The gate sticks when it rains, so lift it a little and push. Mind the cat.',
        'The gate sticks when it snows, so lift it a little and push. Mind the cat.',
        [
            '-The gate sticks when it [rains], so lift it a little and push. Mind the cat.',
            '+The gate sticks when it [snows], so lift it a little and push. Mind the cat.',
        ],
    ],
    'words next to each other are marked as one' => [
        'Paint the old gate with red paint today.',
        'Paint the old gate with dark green paint today.',
        ['-Paint the old gate with [red] paint today.', '+Paint the old gate with [dark green] paint today.'],
    ],
    'words only added to a line' => ['Oil it.', 'Oil it twice.', ['-Oil it.', '+Oil it[ twice].']],
    'accents and emoji' => ['Le café est fermé 🙂 ici', 'Le café est fermé 🙁 ici', ['-Le café est fermé [🙂] ici', '+Le café est fermé [🙁] ici']],
    'a paragraph added before one that was edited' => [
        "Start.\nThe gate sticks when it rains.\nEnd.",
        "Start.\nBring some oil.\nThe gate sticks when it snows.\nEnd.",
        [' Start.', '-The gate sticks when it [rains].', '+Bring some oil.', '+The gate sticks when it [snows].', ' End.'],
    ],
    'the same with blank lines between the paragraphs' => [
        "Start.\n\nThe gate sticks when it rains.\n\nEnd.",
        "Start.\n\nBring some oil.\n\nThe gate sticks when it snows.\n\nEnd.",
        [' Start.', ' ', '-The gate sticks when it [rains].', '+Bring some oil.', '+', '+The gate sticks when it [snows].', ' ', ' End.'],
    ],
    'paragraphs next to each other, both edited' => [
        "Lift the gate a little.\n\nMind the sleeping cat.",
        "Lift the gate a lot.\n\nMind the sleeping dog.",
        ['-Lift the gate a [little].', '+Lift the gate a [lot].', ' ', '-Mind the sleeping [cat].', '+Mind the sleeping [dog].'],
    ],
    'two lines swapped' => ["One two.\nThree four.", "Three four.\nOne two.", ['-One two.', ' Three four.', '+One two.']],
]);

test('a line whose spaces alone changed is said to be', function (string $old, string $new) {
    $comparison = (new CompareTexts)->handle("Start.\n{$old}\nEnd.", "Start.\n{$new}\nEnd.");

    expect($comparison['blocks'][1]['lines'][0]['spacesOnly'])->toBeTrue()
        ->and($comparison['blocks'][2]['lines'][0]['spacesOnly'])->toBeTrue()
        ->and(shownComparison("Start.\n{$old}\nEnd.", "Start.\n{$new}\nEnd.")->querySelectorAll('.added .aside'))->toHaveCount(1);
})->with([
    'at the end' => ['Two.', 'Two.  '],
    'at the start' => ['- Two', '  - Two'],
    'between words' => ['Two words', 'Twowords'],
    'on a line of nothing else' => ['', '   '],
]);

test('what is kept and removed is the old text, and what is kept and added is the new', function (int $maxSteps) {
    mt_srand(45);
    $compare = new CompareTexts($maxSteps);
    $text = fn (): string => implode("\n", array_map(
        fn (): string => implode(['', ' ', '  '][mt_rand(0, 2)], array_map(fn (): string => ['a', 'b', 'é', '🙂', '[', '.', ' '][mt_rand(0, 6)], range(0, mt_rand(0, 5)))),
        range(0, mt_rand(0, 7)),
    ));

    foreach (range(1, 300) as $ignored) {
        [$old, $new] = [$text(), $text()];

        expect(rebuiltTexts($compare->handle($old, $new)))->toBe([$old, $new]);
    }
})->with(['within the budget' => [CompareTexts::MAX_STEPS], 'with a small budget' => [20], 'with none' => [0]]);

test('many paragraphs edited at once are each marked', function () {
    $text = fn (string $weather): string => implode("\n\n", array_map(fn (int $number): string => "Gate {$number} sticks when it {$weather}.", range(1, 30)));

    $lines = comparedLines((new CompareTexts)->handle($text('rains'), $text('snows')));

    expect($lines)->toHaveCount(89)
        ->and(array_slice($lines, 0, 4))->toBe(['-Gate 1 sticks when it [rains].', '+Gate 1 sticks when it [snows].', ' ', '-Gate 2 sticks when it [rains].'])
        ->and($lines[88])->toBe('+Gate 30 sticks when it [snows].');
});

test('past the budget, the matching ends are kept and the rest is all removed, then all added', function () {
    $comparison = (new CompareTexts(8))->handle("Start.\nOne.\nTwo.\nThree.\nEnd.", "Start.\nTwo.\nFour.\nFive.\nEnd.");

    expect($comparison['complete'])->toBeFalse()
        ->and(comparedLines($comparison))->toBe([' Start.', '-One.', '-Two.', '-Three.', '+Two.', '+Four.', '+Five.', ' End.']);
});

test('a pair of lines with too many words for the budget is shown without marks', function () {
    $old = 'The gate sticks when it rains.';
    $new = 'A gate sticks when it snows.';

    expect(comparedLines((new CompareTexts(20))->handle($old, $new)))->toBe(["-{$old}", "+{$new}"])
        ->and((new CompareTexts(20))->handle($old, $new)['complete'])->toBeTrue()
        ->and(comparedLines((new CompareTexts)->handle($old, $new))[0])->toContain('[');
});

/**
 * The time isn't checked, since it depends on the machine. Each took under 0.1 seconds and 40 MB on a Mac.
 */
test('the texts that cost the most fit in the memory a web request has', function (string $case) {
    $result = Process::run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/compare-texts.php'), $case]);

    expect($result->successful())->toBeTrue(Str::limit($result->output().$result->errorOutput(), 1_000))
        ->and($result->output())->toContain('KB of HTML');
})->with([
    'lines at the budget',
    'lines that leave some for their words',
    'paragraphs with blank lines between',
    'lines at the budget, none matching',
    '25,000 lines of one character',
    'one line each, too long for its words',
    'one line each, with its words at the budget',
    'open brackets',
]);

describe('shown', function () {
    test('changes are marked without relying on colour, and HTML is shown as text', function () {
        $page = shownComparison("Same <i>line</i>.\nThe <b>old</b> gate.", "Same <i>line</i>.\nThe <b>new</b> gate.");

        expect($page->querySelector('p')->textContent)->toContain('1 line removed, 1 added.')
            ->and($page->querySelector('.removed .sr-only')->textContent)->toBe('Removed:')
            ->and($page->querySelector('.added .sr-only')->textContent)->toBe('Added:')
            ->and($page->querySelector('.removed > div')->textContent)->toBe('The <b>old</b> gate.')
            ->and($page->querySelector('del')->textContent)->toBe('old')
            ->and($page->querySelector('ins')->textContent)->toBe('new')
            ->and($page->querySelectorAll('i, b'))->toHaveCount(0);
    });

    test('the same text has no differences', function () {
        $page = shownComparison('One.', 'One.');

        expect($page->body->textContent)->toContain('No differences.')
            ->and($page->querySelector('.comparison'))->toBeNull();
    });

    test('a long unchanged run is folded, with three lines left at each end', function (int $count, array $folded) {
        $lines = array_map(fn (int $number): string => "Line {$number}", range(1, $count));

        $page = shownComparison(implode("\n", $lines), implode("\n", [...$lines, 'New']));

        expect(array_map(fn (Element $line): string => $line->textContent, iterator_to_array($page->querySelectorAll('details div > div'), false)))->toBe($folded)
            ->and($page->querySelectorAll('.comparison div > div'))->toHaveCount($count + 1);
    })->with([
        'eight lines' => [8, []],
        'nine lines' => [9, ['Line 4', 'Line 5', 'Line 6']],
    ]);

    test('a comparison that was too big says so', function () {
        app()->bind(CompareTexts::class, fn (): CompareTexts => new CompareTexts(1));

        expect(shownComparison("a\nb", "c\nd")->body->textContent)->toContain('Too much changed to compare line by line.');
    });
});
