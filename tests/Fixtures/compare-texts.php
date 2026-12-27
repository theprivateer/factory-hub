<?php

/**
 * Compares one of the pairs of texts below that cost the most, and shows what changed as a page does, in a process of its
 * own. CompareTextsTest runs it with a memory limit. It prints how long that took and the most memory it used.
 */

use App\Actions\Markdown\CompareTexts;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Blade;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$kilobytes = 50 * 1024;
$atTheBudget = (int) floor(sqrt(CompareTexts::MAX_STEPS));

// Lines picked at random from a few, so that many match and many of the rest are paired. The seed keeps them the same.
mt_srand(45);
$mixedLines = fn (float $share): string => implode("\n", array_map(
    fn (): string => 'Line '.mt_rand(1, 60).' of the text '.mt_rand(1, 3),
    range(1, (int) ($atTheBudget * $share)),
));
$words = fn (string $word, int $count): string => implode(' ', array_map(fn (int $number): string => $word.$number, range(1, $count)));

[$old, $new] = match ($argv[1]) {
    'lines at the budget' => [$mixedLines(1), $mixedLines(1)],
    'lines that leave some for their words' => [$mixedLines(0.9), $mixedLines(0.9)],
    'paragraphs with blank lines between' => [str_replace("\n", "\n\n", $mixedLines(0.45)), str_replace("\n", "\n\n", $mixedLines(0.45))],
    'lines at the budget, none matching' => [
        implode("\n", array_map(fn (int $number): string => "Old line number {$number}", range(1, $atTheBudget))),
        implode("\n", array_map(fn (int $number): string => "New text, item {$number}", range(1, $atTheBudget))),
    ],
    '25,000 lines of one character' => [implode("\n", array_fill(0, 25_000, 'a')), implode("\n", array_fill(0, 25_000, 'b'))],
    'one line each, too long for its words' => [str_pad('', $kilobytes, 'old word '), str_pad('', $kilobytes, 'new word ')],
    // Each word but the last has a space after it, which counts too.
    'one line each, with its words at the budget' => [
        $words('old', (int) ($atTheBudget * 0.2)).' '.$words('same', (int) ($atTheBudget * 0.29)),
        $words('same', (int) ($atTheBudget * 0.29)).' '.$words('new', (int) ($atTheBudget * 0.2)),
    ],
    'open brackets' => [str_repeat('[', $kilobytes), str_repeat('[(', intdiv($kilobytes, 2))],
};

$started = hrtime(true);
$html = Blade::render('<x-text-comparison :$old :$new />', ['old' => $old, 'new' => $new]);
$milliseconds = intdiv(hrtime(true) - $started, 1_000_000);

echo $milliseconds.' ms, '.intdiv(memory_get_peak_usage(true), 1024 * 1024).' MB, '
    .intdiv(strlen($html), 1024).' KB of HTML with '.substr_count($html, '<del>').' parts marked as removed';
