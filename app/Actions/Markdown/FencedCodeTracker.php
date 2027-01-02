<?php

namespace App\Actions\Markdown;

/**
 * Reads Markdown a line at a time and says which lines are in a fenced code block that a line with no indent can't end,
 * by CommonMark's rules. SplitCollapsibleSections uses it to leave the markers in code alone. FindReporters, which reads
 * indented lines too, also asks isCodeInItem().
 *
 * - A fence is three or more backticks or tildes, indented at most 3 spaces. A backtick fence has no backtick after it
 *   on its line. It closes at the same character, at least as many times, with nothing after it, or at the end.
 * - A fence in a list item belongs to the item, whether it's on the item's own line (`1. ```bash`) or a later one. Any
 *   line indented as far as the item's content is in the item, and the first line that isn't ends the item and its fence,
 *   closed or not. So such a fence never holds a line with no indent, and is followed so that its lines aren't taken for
 *   fences of their own, and for isCodeInItem(). Only the outermost item matters, since a line in a nested item is in
 *   that one too.
 * - A line that carries on a paragraph in an item stays in it without being indented.
 *
 * Limits: HTML blocks and tables count as paragraphs, and so does indented code in a list item. A quote whose text carries
 * on without its `>` counts as a paragraph after the quote, and a fence never closed in a nested item counts as open until
 * the outermost one ends. At worst, a fence after one of these is misread, and a section below it shows as ordinary text,
 * or markers in code as a section.
 */
class FencedCodeTracker
{
    /** The run of characters that opened the block being read. */
    private ?string $fence = null;

    /** How many columns the outermost open list item's content is indented. */
    private ?int $itemIndent = null;

    /** Whether that item has had nothing in it so far. A blank line ends one that hasn't. */
    private bool $itemIsEmpty = false;

    /** The run of characters that opened a block in that item. */
    private ?string $itemFence = null;

    /** Whether the line just read is in that block, or is the fence at either end of it. */
    private bool $isItemCode = false;

    /** Whether the line above is a paragraph's, so that plain text carries it on. */
    private bool $inParagraph = false;

    /**
     * Forget what came before, for text that's parsed on its own.
     */
    public function startAfresh(): void
    {
        $this->fence = null;
        $this->endItem();
    }

    /**
     * Read the next line. Whether it's in a block, or is the fence at either end of one, but not a block in a list item.
     */
    public function isCode(string $line): bool
    {
        $this->isItemCode = false;

        if ($this->fence !== null) {
            $this->fence = $this->closesFence($line, $this->fence) ? null : $this->fence;

            return true;
        }

        [$indent, $start] = $this->measureIndent($line);

        if ($start === strlen($line)) {
            if ($this->itemIsEmpty) {
                $this->endItem();
            }

            $this->inParagraph = false;
        } elseif ($this->itemIndent !== null && $indent >= $this->itemIndent) {
            $this->itemIsEmpty = false;
            $this->readItemText($line, $start);
        } elseif ($indent > 3) {
            // More of the paragraph above, or indented code.
            if (! $this->inParagraph) {
                $this->endItem();
            }
        } else {
            $this->readUnindented($line, $indent, $start);
        }

        return $this->fence !== null;
    }

    /**
     * Whether the line that isCode() just read is in a block in a list item, or is the fence at either end of one.
     */
    public function isCodeInItem(): bool
    {
        return $this->isItemCode;
    }

    /**
     * Read a line that's outside any item, unless it carries on an item's paragraph.
     */
    private function readUnindented(string $line, int $indent, int $start): void
    {
        $text = substr($line, $start);
        $fence = $this->openingFence($text);

        if ($fence !== null || $this->endsParagraph($text)) {
            $this->endItem();
            $this->fence = $fence;

            return;
        }

        if ($this->startItem($line, $indent, $start)) {
            return;
        }

        if (! $this->inParagraph) {
            $this->endItem();
        }

        // A line of `=` or `-` under a paragraph makes it a heading.
        $this->inParagraph = ! ($this->inParagraph && $this->itemIndent === null && preg_match('/^(?:=++|-++)[ \t]*+$/', $text) === 1);
    }

    /**
     * Start a list item if the line has one's marker. Only text, and only a bullet or the number 1, can end a paragraph.
     */
    private function startItem(string $line, int $indent, int $start): bool
    {
        if (preg_match('/\G(?:[-*+]|(\d{1,9})[.)])(?=[ \t]|$)/', $line, $marker, 0, $start) !== 1) {
            return false;
        }

        $markerEnd = $start + strlen($marker[0]);
        $contentIndent = $indent + strlen($marker[0]);
        [$spaces, $textStart] = $this->measureIndent($line, $markerEnd, $contentIndent);
        $isEmpty = $textStart === strlen($line);

        if ($this->inParagraph && $this->itemIndent === null && ($isEmpty || (int) ($marker[1] ?? 1) !== 1)) {
            return false;
        }

        $this->endItem();
        // With 5 or more spaces the text is indented code, one space in from the marker.
        $this->itemIndent = $contentIndent + ($isEmpty || $spaces > 4 ? 1 : $spaces);
        $this->itemIsEmpty = $isEmpty;
        $this->readItemText($line, $textStart);

        return true;
    }

    /**
     * Read what an item has on a line, to know whether it ends in a paragraph that the next line could carry on.
     */
    private function readItemText(string $line, int $start): void
    {
        if ($this->itemFence !== null) {
            $this->itemFence = $this->closesFence(substr($line, $start), $this->itemFence) ? null : $this->itemFence;
            $this->inParagraph = false;
            $this->isItemCode = true;

            return;
        }

        while (preg_match('/\G(?:[-*+]|\d{1,9}[.)])(?:[ \t]++|$)/', $line, $marker, 0, $start) === 1) {
            $start += strlen($marker[0]);
        }

        $text = substr($line, $start);
        $this->itemFence = $this->openingFence($text);
        $this->isItemCode = $this->itemFence !== null;
        $this->inParagraph = $text !== '' && $this->itemFence === null && ! $this->endsParagraph($text);
    }

    private function endItem(): void
    {
        $this->itemIndent = null;
        $this->itemIsEmpty = false;
        $this->itemFence = null;
        $this->inParagraph = false;
    }

    /**
     * Whether text is a quote, a heading or a rule, which end a paragraph and aren't one.
     */
    private function endsParagraph(string $text): bool
    {
        if (preg_match('/^(?:>|#{1,6}(?:[ \t]|$))/', $text) === 1) {
            return true;
        }

        $characters = str_replace([' ', "\t"], '', $text);

        return strlen($characters) >= 3
            && in_array($characters[0], ['-', '*', '_'], true)
            && strspn($characters, $characters[0]) === strlen($characters);
    }

    /**
     * The run of backticks or tildes that opens a block, or null when the text, without its indent, doesn't open one.
     */
    private function openingFence(string $text): ?string
    {
        if (preg_match('/^(?:`{3,}+(?!.*`)|~{3,}+)/s', $text, $matches) !== 1) {
            return null;
        }

        return $matches[0];
    }

    private function closesFence(string $line, string $fence): bool
    {
        $indent = strspn($line, ' ');
        $length = strspn($line, $fence[0], $indent);

        return $indent <= 3 && $length >= strlen($fence) && trim(substr($line, $indent + $length)) === '';
    }

    /**
     * How many columns of spaces and tabs a line has from an offset, and the offset where they end. A tab goes to the
     * next multiple of 4 columns.
     *
     * @return array{int, int}
     */
    private function measureIndent(string $line, int $from = 0, int $column = 0): array
    {
        $end = $from + strspn($line, " \t", $from);
        $endColumn = $column;

        for ($offset = $from; $offset < $end; $offset++) {
            $endColumn += $line[$offset] === "\t" ? 4 - $endColumn % 4 : 1;
        }

        return [$endColumn - $column, $end];
    }
}
