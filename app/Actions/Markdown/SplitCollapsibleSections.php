<?php

namespace App\Actions\Markdown;

use App\Models\Issue;

/**
 * Splits Markdown into ordinary text and Linear's collapsible sections: `>>> Title` to `>>>`, and `+++ Title` to `+++`.
 *
 * 1. Line endings are made `\n` first. A marker counts only at the very start of a line.
 * 2. Lines in a fenced code block are skipped, by CommonMark's rules for where a fence starts and ends.
 * 3. A line of only `>>>` or `+++` closes the nearest open section with the same marker. Sections opened after that one
 *    and still open are unclosed.
 * 4. `+++ Title` always opens a section.
 * 5. `>>> Title` opens one only when it can't be part of a quote: the line above is blank, the start of the text or a
 *    section's marker, and the line below doesn't start with `>`.
 * 6. Anything unmatched stays ordinary Markdown, so an unclosed `>>> text` is a nested quote, a stray `+++` is text, and
 *    neither hides what follows it.
 * 7. Sections nest to MAX_DEPTH levels. Anything deeper stays ordinary Markdown.
 *
 * It takes two passes over the lines, one to pair the markers and one to build the pieces, so its time grows with the
 * length of the text however the markers are arranged.
 *
 * @phpstan-type Section array{title: string, content: list<mixed>}
 */
class SplitCollapsibleSections
{
    public const int MAX_DEPTH = 10;

    /**
     * The pieces in order. A section's content is a list of the same kind of pieces.
     *
     * @return list<string|Section>
     */
    public function handle(string $markdown): array
    {
        $lines = explode("\n", Issue::normaliseLineEndings($markdown));

        return $this->build($lines, $this->pairMarkers($lines));
    }

    /**
     * The line each section closes on, by the line it opens on. Pairs never cross.
     *
     * @param  list<string>  $lines
     * @return array<int, int>
     */
    private function pairMarkers(array $lines): array
    {
        $pairs = [];
        $open = [];
        $openByMarker = ['>>>' => 0, '+++' => 0];
        $fence = null;
        $afterMarker = true;

        foreach ($lines as $number => $line) {
            if ($fence !== null) {
                $fence = $this->closesFence($line, $fence) ? null : $fence;

                continue;
            }

            $fence = $this->openingFence($line);

            if ($fence !== null) {
                $afterMarker = false;

                continue;
            }

            $marker = substr($line, 0, 3);
            $isMarker = false;

            if (isset($openByMarker[$marker])) {
                if (trim(substr($line, 3)) === '') {
                    // With none open it's a stray, and looking through the whole stack for one each time would be slow.
                    if ($openByMarker[$marker] > 0) {
                        do {
                            $opener = array_pop($open);
                            $openByMarker[$opener['marker']]--;
                        } while ($opener['marker'] !== $marker);

                        $pairs[$opener['line']] = $number;
                        $isMarker = true;
                    }
                } elseif ($this->opensSection($line, $marker, $afterMarker, $lines[$number + 1] ?? '')) {
                    $open[] = ['marker' => $marker, 'line' => $number];
                    $openByMarker[$marker]++;
                    $isMarker = true;
                }
            }

            $afterMarker = $isMarker || trim($line) === '';
        }

        return $pairs;
    }

    /**
     * Whether a line that starts with a marker and has more on it opens a section. `$canStart` is whether the line above
     * is blank, a section's marker or the start of the text.
     */
    private function opensSection(string $line, string $marker, bool $canStart, string $next): bool
    {
        if (! in_array($line[3], [' ', "\t"], true)) {
            return false;
        }

        return $marker === '+++' || ($canStart && ! str_starts_with($next, '>'));
    }

    /**
     * The run of backticks or tildes that opens a fenced code block, or null when the line doesn't open one.
     */
    private function openingFence(string $line): ?string
    {
        if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/s', $line, $matches) !== 1) {
            return null;
        }

        return $matches[1][0] === '`' && str_contains($matches[2], '`') ? null : $matches[1];
    }

    private function closesFence(string $line, string $fence): bool
    {
        $indent = strspn($line, ' ');
        $length = strspn($line, $fence[0], $indent);

        return $indent <= 3 && $length >= strlen($fence) && trim(substr($line, $indent + $length)) === '';
    }

    /**
     * @param  list<string>  $lines
     * @param  array<int, int>  $pairs
     * @return list<string|Section>
     */
    private function build(array $lines, array $pairs, int $from = 0, ?int $to = null, int $depth = 0): array
    {
        $to ??= count($lines);
        $pieces = [];
        $text = [];

        for ($number = $from; $number < $to; $number++) {
            if (! isset($pairs[$number]) || $depth === self::MAX_DEPTH) {
                $text[] = $lines[$number];

                continue;
            }

            $this->addText($pieces, $text);
            $text = [];

            $pieces[] = [
                'title' => trim(substr($lines[$number], 3)),
                'content' => $this->build($lines, $pairs, $number + 1, $pairs[$number], $depth + 1),
            ];
            $number = $pairs[$number];
        }

        $this->addText($pieces, $text);

        return $pieces;
    }

    /**
     * Add lines as a piece of ordinary Markdown, unless they're all blank.
     *
     * @param  list<string|Section>  $pieces
     * @param  list<string>  $lines
     */
    private function addText(array &$pieces, array $lines): void
    {
        $text = implode("\n", $lines);

        if (trim($text) !== '') {
            $pieces[] = $text;
        }
    }
}
