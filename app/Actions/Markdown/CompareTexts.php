<?php

namespace App\Actions\Markdown;

use App\Models\Issue;

/**
 * Compares two texts line by line, then marks the words that changed inside a line. Show it with `<x-text-comparison>`.
 *
 * The matching start and end are set aside, and the most lines in common are found between them. In each run of removed
 * and added lines, a removed line is paired with the first added line that has at least half its words, and their words
 * are compared in the same way.
 *
 * The time and memory depend on how the texts differ, not on how long they are, so one comparison has a budget of steps
 * for its lines and words together. When it runs out for the lines, everything between the matching ends is given as
 * removed, then added, and `complete` is false. When it runs out for a pair's words, that pair just isn't marked.
 *
 * @phpstan-type Part array{text: string, changed: bool}
 * @phpstan-type Line string|array{parts: list<Part>, spacesOnly: bool}
 * @phpstan-type Block array{type: 'unchanged'|'removed'|'added', lines: list<Line>}
 * @phpstan-type Comparison array{blocks: list<Block>, removed: int, added: int, complete: bool}
 */
class CompareTexts
{
    /**
     * The most steps in one comparison. It keeps the time well under two seconds, and since a table takes a byte for
     * each step, it keeps the memory to 4 MB.
     */
    public const int MAX_STEPS = 4_000_000;

    /**
     * Runs with more possible pairs of lines than this aren't paired. It limits how often each line's words are counted,
     * and with that many lines changed together, marked words say little.
     */
    private const int MAX_PAIRS = 400;

    private const string SAME = '=';

    private const string REMOVE = '-';

    private const string ADD = '+';

    /**
     * A word, as a pattern.
     */
    private const string WORD = '[\p{L}\p{M}\p{N}_]+';

    private int $stepsLeft = 0;

    /**
     * `$maxSteps` is for tests of what happens when it runs out.
     */
    public function __construct(private int $maxSteps = self::MAX_STEPS) {}

    /**
     * No text at all, null or empty, has no lines.
     *
     * @return Comparison
     */
    public function handle(?string $old, ?string $new): array
    {
        $this->stepsLeft = $this->maxSteps;

        $old = $this->lines($old);
        $new = $this->lines($new);
        $steps = $this->steps($old, $new);
        $complete = $steps !== null;
        $steps ??= $this->allChanged($old, $new);

        $runs = $this->runs($steps, $old, $new);

        return [...$this->blocks($complete ? $this->markWords($runs) : $runs), 'complete' => $complete];
    }

    /**
     * Runs as blocks to show, and how many lines were removed and added. Changes with nothing unchanged between them
     * become one block of removed lines, then one of added.
     *
     * @param  list<array{list<string>, list<Line>, list<Line>}>  $runs
     * @return array{blocks: list<Block>, removed: int, added: int}
     */
    private function blocks(array $runs): array
    {
        $blocks = [];
        $counts = ['removed' => 0, 'added' => 0];
        $changed = ['removed' => [], 'added' => []];

        // The empty run at the end puts in the last changes.
        foreach ([...$runs, [[], [], []]] as $index => [$unchanged, $removed, $added]) {
            if ($unchanged !== [] || $index === count($runs)) {
                foreach ($changed as $type => $lines) {
                    $counts[$type] += count($lines);

                    if ($lines !== []) {
                        $blocks[] = ['type' => $type, 'lines' => $lines];
                    }
                }

                $changed = ['removed' => [], 'added' => []];
            }

            if ($unchanged !== []) {
                $last = array_key_last($blocks);

                if ($last !== null && $blocks[$last]['type'] === 'unchanged') {
                    array_push($blocks[$last]['lines'], ...$unchanged);
                } else {
                    $blocks[] = ['type' => 'unchanged', 'lines' => $unchanged];
                }
            }

            array_push($changed['removed'], ...$removed);
            array_push($changed['added'], ...$added);
        }

        return ['blocks' => $blocks, ...$counts];
    }

    /**
     * @return list<string>
     */
    private function lines(?string $text): array
    {
        return $text === null || $text === '' ? [] : explode("\n", Issue::normaliseLineEndings($text));
    }

    /**
     * How to get from one list to the other, a character for each step: keep the next item, remove the next old one, or
     * add the next new one. Null when it would take more steps than are left.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function steps(array $old, array $new): ?string
    {
        [$start, $end] = $this->matchingEnds($old, $new);
        $rows = count($old) - $start - $end;
        $columns = count($new) - $start - $end;

        if ($rows * $columns > $this->stepsLeft) {
            return null;
        }

        $this->stepsLeft -= $rows * $columns;

        return str_repeat(self::SAME, $start)
            .$this->shortestSteps(array_slice($old, $start, $rows), array_slice($new, $start, $columns))
            .str_repeat(self::SAME, $end);
    }

    /**
     * How many items match at the start, and how many of the rest match at the end.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return array{int, int}
     */
    private function matchingEnds(array $old, array $new): array
    {
        $shorter = min(count($old), count($new));
        $start = 0;

        while ($start < $shorter && $old[$start] === $new[$start]) {
            $start++;
        }

        $end = 0;

        while ($end < $shorter - $start && $old[count($old) - 1 - $end] === $new[count($new) - 1 - $end]) {
            $end++;
        }

        return [$start, $end];
    }

    /**
     * The steps that keep the longest common subsequence. The table is filled from the last items back, so that it's then
     * read forwards, and where two ways are as good, removing comes before adding.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function shortestSteps(array $old, array $new): string
    {
        $rows = count($old);
        $columns = count($new);

        if ($rows === 0 || $columns === 0) {
            return $this->replacing($rows, $columns);
        }

        // Comparing numbers is quicker than comparing lines.
        $numbers = [];
        $old = array_map(function (string $item) use (&$numbers): int {
            return $numbers[$item] ??= count($numbers);
        }, $old);
        $new = array_map(function (string $item) use (&$numbers): int {
            return $numbers[$item] ??= count($numbers);
        }, $new);
        unset($numbers);

        // One string with a byte for each step, since an array would take sixteen.
        $table = str_repeat(self::ADD, $rows * $columns);
        $below = array_fill(0, $columns + 1, 0);

        for ($row = $rows - 1; $row >= 0; $row--) {
            $item = $old[$row];
            $offset = $row * $columns;
            $lengths = $below;
            $right = 0;

            for ($column = $columns - 1; $column >= 0; $column--) {
                if ($item === $new[$column]) {
                    $right = $below[$column + 1] + 1;
                    $table[$offset + $column] = self::SAME;
                } elseif ($below[$column] >= $right) {
                    $right = $below[$column];
                    $table[$offset + $column] = self::REMOVE;
                }

                $lengths[$column] = $right;
            }

            $below = $lengths;
        }

        $steps = '';
        $row = 0;
        $column = 0;

        while ($row < $rows && $column < $columns) {
            $step = $table[$row * $columns + $column];
            $steps .= $step;
            $row += $step === self::ADD ? 0 : 1;
            $column += $step === self::REMOVE ? 0 : 1;
        }

        return $steps.$this->replacing($rows - $row, $columns - $column);
    }

    /**
     * The steps that remove some old items, then add some new ones.
     */
    private function replacing(int $removed, int $added): string
    {
        return str_repeat(self::REMOVE, $removed).str_repeat(self::ADD, $added);
    }

    /**
     * The steps when there are too many lines to compare: only the matching ends are kept.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     */
    private function allChanged(array $old, array $new): string
    {
        [$start, $end] = $this->matchingEnds($old, $new);

        return str_repeat(self::SAME, $start)
            .$this->replacing(count($old) - $start - $end, count($new) - $start - $end)
            .str_repeat(self::SAME, $end);
    }

    /**
     * The lines in runs: some unchanged, then all those removed before the next unchanged one, then all those added.
     *
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{list<string>, list<string>, list<string>}>
     */
    private function runs(string $steps, array $old, array $new): array
    {
        preg_match_all('/(=*)([-+]*)/', $steps, $matches, PREG_SET_ORDER);
        $runs = [];
        $oldAt = 0;
        $newAt = 0;

        foreach ($matches as [, $same, $changed]) {
            $kept = strlen($same);
            $removed = substr_count($changed, self::REMOVE);
            $added = strlen($changed) - $removed;

            if ($kept + $removed + $added > 0) {
                $runs[] = [
                    array_slice($old, $oldAt, $kept),
                    array_slice($old, $oldAt + $kept, $removed),
                    array_slice($new, $newAt + $kept, $added),
                ];
            }

            $oldAt += $kept + $removed;
            $newAt += $kept + $added;
        }

        return $runs;
    }

    /**
     * Pair the lines that were edited, and mark the words that differ in each pair.
     *
     * Every paragraph has a blank line after it, and one of those matching says nothing about the paragraphs around it.
     * So changes with only blank lines between them are paired as one run first, and each by itself if that finds none.
     *
     * @param  list<array{list<string>, list<string>, list<string>}>  $runs
     * @return list<array{list<string>, list<Line>, list<Line>}>
     */
    private function markWords(array $runs): array
    {
        $groups = [];

        foreach ($runs as $index => $run) {
            if ($index > 0 && trim(implode('', $run[0])) === '' && ($run[1] !== [] || $run[2] !== [])) {
                $groups[array_key_last($groups)][] = $run;
            } else {
                $groups[] = [$run];
            }
        }

        $marked = [];

        foreach ($groups as $group) {
            [$unchanged, $removed, $added] = $group[0];

            foreach (array_slice($group, 1) as [$blank, $moreRemoved, $moreAdded]) {
                $removed = [...$removed, ...$blank, ...$moreRemoved];
                $added = [...$added, ...$blank, ...$moreAdded];
            }

            $split = $this->splitAtPairs([$unchanged, $removed, $added]);

            if ($split !== null) {
                array_push($marked, ...$split);

                continue;
            }

            foreach ($group as $run) {
                array_push($marked, ...($this->splitAtPairs($run) ?? [$run]));
            }
        }

        return $marked;
    }

    /**
     * Pair the lines of a run, and compare what's between the pairs afresh. Each pair is a run of its own, with its words
     * marked. Null when there are no pairs.
     *
     * @param  array{list<string>, list<string>, list<string>}  $run
     * @return non-empty-list<array{list<string>, list<Line>, list<Line>}>|null
     */
    private function splitAtPairs(array $run): ?array
    {
        [$unchanged, $removed, $added] = $run;
        $pairs = $this->pairs($removed, $added);

        if ($pairs === []) {
            return null;
        }

        $split = [[$unchanged, [], []]];
        $removedAt = 0;
        $addedAt = 0;

        foreach ($pairs as [$old, $new, $spacesOnly]) {
            array_push($split, ...$this->compareBetween(
                array_slice($removed, $removedAt, $old - $removedAt),
                array_slice($added, $addedAt, $new - $addedAt),
            ));

            $words = $this->compareWords($removed[$old], $added[$new]);
            $split[] = $words === null ? [[], [$removed[$old]], [$added[$new]]] : [
                [],
                [['parts' => $words[0], 'spacesOnly' => $spacesOnly]],
                [['parts' => $words[1], 'spacesOnly' => $spacesOnly]],
            ];

            $removedAt = $old + 1;
            $addedAt = $new + 1;
        }

        return [...$split, ...$this->compareBetween(array_slice($removed, $removedAt), array_slice($added, $addedAt))];
    }

    /**
     * @param  list<string>  $removed
     * @param  list<string>  $added
     * @return list<array{list<string>, list<string>, list<string>}>
     */
    private function compareBetween(array $removed, array $added): array
    {
        $steps = $this->steps($removed, $added);

        return $steps === null ? [[[], $removed, $added]] : $this->runs($steps, $removed, $added);
    }

    /**
     * Where the lines that were edited are: each removed line with the first added one, after the last pair, that has at
     * least half its words, or that differs only in its spaces.
     *
     * @param  list<string>  $removed
     * @param  list<string>  $added
     * @return list<array{int, int, bool}>
     */
    private function pairs(array $removed, array $added): array
    {
        $isWritten = fn (string $line): bool => trim($line) !== '';

        if (count(array_filter($removed, $isWritten)) * count(array_filter($added, $isWritten)) > self::MAX_PAIRS) {
            return [];
        }

        $addedWords = array_map($this->countWords(...), $added);
        $addedWithoutSpaces = array_map($this->withoutSpaces(...), $added);
        $pairs = [];
        $next = 0;

        foreach ($removed as $old => $line) {
            $words = $this->countWords($line);
            $half = array_sum($words) / 2;
            $withoutSpaces = $this->withoutSpaces($line);

            for ($new = $next; $new < count($added); $new++) {
                // The same line in both is one that moved, or a blank one. There's nothing in it to mark.
                if ($line === $added[$new]) {
                    continue;
                }

                $spacesOnly = $withoutSpaces === $addedWithoutSpaces[$new];

                if ($spacesOnly || $this->shares($half, $words, $addedWords[$new])) {
                    $pairs[] = [$old, $new, $spacesOnly];
                    $next = $new + 1;

                    break;
                }
            }
        }

        return $pairs;
    }

    /**
     * How often each word is in a line. A line with none, such as a rule or a bracket, has its other characters counted.
     *
     * @return array<array-key, int>
     */
    private function countWords(string $line): array
    {
        preg_match_all('/'.self::WORD.'/u', $line, $matches);

        if ($matches[0] === []) {
            preg_match_all('/\S/u', $line, $matches);
        }

        return array_count_values($matches[0]);
    }

    private function withoutSpaces(string $line): string
    {
        return preg_replace('/\s+/u', '', $line) ?? $line;
    }

    /**
     * Whether two lines have at least this many words in common. It takes a step for each different word it looks up,
     * and says no when they've run out.
     *
     * @param  array<array-key, int>  $words
     * @param  array<array-key, int>  $candidate
     */
    private function shares(float|int $enough, array $words, array $candidate): bool
    {
        [$fewer, $more] = count($words) <= count($candidate) ? [$words, $candidate] : [$candidate, $words];

        if ($fewer === [] || count($fewer) > $this->stepsLeft) {
            return false;
        }

        $this->stepsLeft -= count($fewer);
        $shared = 0;

        foreach ($fewer as $word => $count) {
            $shared += min($count, $more[$word] ?? 0);
        }

        return $shared >= $enough;
    }

    /**
     * Two lines in parts, with those that differ marked. Null when it would take more steps than are left.
     *
     * @return array{list<Part>, list<Part>}|null
     */
    private function compareWords(string $old, string $new): ?array
    {
        $old = $this->words($old);
        $new = $this->words($new);
        $steps = $this->steps($old, $new);

        if ($steps === null) {
            return null;
        }

        $oldParts = [];
        $newParts = [];

        foreach ($this->runs($steps, $old, $new) as [$unchanged, $removed, $added]) {
            $this->addParts($oldParts, implode('', $unchanged), implode('', $removed));
            $this->addParts($newParts, implode('', $unchanged), implode('', $added));
        }

        return [$oldParts, $newParts];
    }

    /**
     * A line as its words, its spaces and each other character. Joined up, they're the line again.
     *
     * @return list<string>
     */
    private function words(string $line): array
    {
        preg_match_all('/'.self::WORD.'|\s+|\X/u', $line, $matches);

        // Text that isn't valid UTF-8 matches nothing.
        return $matches[0] === [] && $line !== '' ? [$line] : $matches[0];
    }

    /**
     * Add an unchanged part and the changed one after it. Spaces between two changed words are part of the change, so
     * that a changed phrase is marked as one.
     *
     * @param  list<Part>  $parts
     */
    private function addParts(array &$parts, string $unchanged, string $changed): void
    {
        $last = array_key_last($parts);

        if ($last !== null && $parts[$last]['changed'] && $changed !== '' && trim($unchanged) === '') {
            $parts[$last]['text'] .= $unchanged.$changed;

            return;
        }

        if ($unchanged !== '') {
            // A word was removed or added here in the other line only, so this one just carries on.
            if ($last !== null && ! $parts[$last]['changed']) {
                $parts[$last]['text'] .= $unchanged;
            } else {
                $parts[] = ['text' => $unchanged, 'changed' => false];
            }
        }

        if ($changed !== '') {
            $parts[] = ['text' => $changed, 'changed' => true];
        }
    }
}
