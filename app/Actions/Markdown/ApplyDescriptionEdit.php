<?php

namespace App\Actions\Markdown;

use App\Actions\Issues\PatchIssueDescription;
use App\Enums\DescriptionEdit;
use App\Models\Issue;
use Illuminate\Validation\ValidationException;

/**
 * Works out what a description, an issue's or an initiative's, says after an edit that sends only the change. It reads
 * and saves nothing: the caller reads the description and its version with the row locked, and saves what comes back.
 *
 * Text that's appended or inserted becomes a block of its own, with a blank line each side. Newlines are added where
 * they're missing, and every other character stays as it was. A block that's already right there isn't added again, so a
 * call sent twice changes nothing.
 *
 * An anchor is exact text that has to appear once. A block goes above the line it starts on or below the line it ends
 * on, leaving out any blank lines at its ends.
 */
class ApplyDescriptionEdit
{
    /**
     * The longest description an edit can leave, in characters: as much as search reads. One that's longer already can
     * still be shortened.
     */
    public const int MAX_LENGTH = 100_000;

    private const string BLANK = " \t\n";

    public function __construct(private PatchIssueDescription $patchIssueDescription) {}

    /**
     * The text and anchor as they're compared, once they're known to fit the edit. Call it before locking anything.
     *
     * @return array{string, string|null}
     *
     * @throws ValidationException with `anchor`, `text` or `version`
     */
    public function arguments(DescriptionEdit $edit, string $text, ?string $anchor, ?int $version): array
    {
        // As saving would, so that text sent twice is found.
        $text = str_replace("\0", '', Issue::normaliseLineEndings($text));
        $anchor = $anchor === null ? null : Issue::normaliseLineEndings($anchor);

        $message = match (true) {
            $edit->takesAnchor() && ($anchor ?? '') === '' => ['anchor' => "Give anchor for {$edit->value}: exact text that appears once in the description."],
            ! $edit->takesAnchor() && $anchor !== null => ['anchor' => "{$edit->value} takes no anchor. Leave it out, or use insert_before, insert_after or replace_text."],
            ! $edit->replaces() && trim($text) === '' => ['text' => "text can't be blank for {$edit->value}. Give the text to add."],
            $edit === DescriptionEdit::ReplaceAll && $version === null => ['version' => 'Give version for replace_all: the description_version you read with the description.'],
            default => [],
        };

        if ($message !== []) {
            throw ValidationException::withMessages($message);
        }

        return [$text, $anchor];
    }

    /**
     * The description after the edit, not yet cleaned up for saving. The text and anchor are those arguments() gave.
     *
     * @param  int  $current  the description's version, as read with it under the lock
     * @param  int|null  $version  the one the change was made from, which has to be the current one when it's given
     * @param  string  $instead  what else to do with text that won't fit
     *
     * @throws ValidationException with `version`, `anchor`, `description` or `text`
     */
    public function handle(DescriptionEdit $edit, ?string $description, int $current, string $text, ?string $anchor, ?int $version, string $instead = 'Shorten the text.'): string
    {
        if ($version !== null && $version !== $current) {
            throw ValidationException::withMessages([
                'version' => "The description is at version {$current}, not {$version}. Read it again, and make the change to that.",
            ]);
        }

        $old = Issue::normaliseLineEndings($description ?? '');
        $new = $this->edited($edit, $old, $text, $anchor ?? '');
        $length = mb_strlen((string) Issue::normaliseDescription($new));

        if ($length > self::MAX_LENGTH && $length > mb_strlen($old)) {
            throw ValidationException::withMessages([
                'text' => 'A description can be '.number_format(self::MAX_LENGTH)." characters at most, and this would make it {$length}. {$instead}",
            ]);
        }

        return $new;
    }

    /**
     * @throws ValidationException
     */
    private function edited(DescriptionEdit $edit, string $old, string $text, string $anchor): string
    {
        if ($edit === DescriptionEdit::ReplaceAll) {
            return $text;
        }

        if ($edit === DescriptionEdit::Append) {
            $block = $this->withoutBlankEnds($text);

            return $this->endsWithBlock($old, $block) ? $old : $this->joined($old, $block, '');
        }

        if (trim($old) === '') {
            throw ValidationException::withMessages(['anchor' => 'The description is empty, so no anchor is in it. Use append.']);
        }

        $from = $this->patchIssueDescription->positionOf($old, $anchor, 'The anchor');

        if ($edit === DescriptionEdit::ReplaceText) {
            return substr_replace($old, $text, $from, strlen($anchor));
        }

        $block = $this->withoutBlankEnds($text);

        if ($edit === DescriptionEdit::InsertBefore) {
            $at = $this->startOfLine($old, $from + strspn($anchor, self::BLANK));
            [$before, $after] = [substr($old, 0, $at), substr($old, $at)];
            $isThere = $this->newlinesAtEnd($before) >= 2 && $this->endsWithBlock($before, $block);
        } else {
            $at = $this->endOfLine($old, $from + strlen(rtrim($anchor, self::BLANK)));
            [$before, $after] = [substr($old, 0, $at), substr($old, $at)];
            $isThere = $this->newlinesAtStart($after) >= 2 && $this->startsWithBlock($after, $block);
        }

        return $isThere ? $old : $this->joined($before, $block, $after);
    }

    private function joined(string $before, string $block, string $after): string
    {
        $above = $before === '' ? 0 : max(0, 2 - $this->newlinesAtEnd($before));
        $below = $after === '' ? 0 : max(0, 2 - $this->newlinesAtStart($after));

        return $before.str_repeat("\n", $above).$block.str_repeat("\n", $below).$after;
    }

    /**
     * Whether a text ends with a block that has a blank line above it, or nothing. Saving trims the description's ends,
     * so the block may have lost spaces there.
     */
    private function endsWithBlock(string $text, string $block): bool
    {
        $text = rtrim($text);
        $block = rtrim($block);

        if ($text === ltrim($block)) {
            return true;
        }

        return str_ends_with($text, $block) && $this->newlinesAtEnd(substr($text, 0, -strlen($block))) >= 2;
    }

    /**
     * Whether a text starts, after any blank lines, with a block that has a blank line below it, or nothing.
     */
    private function startsWithBlock(string $text, string $block): bool
    {
        $text = $this->withoutBlankEnds($text);
        $block = rtrim($block);
        $rest = substr($text, strlen($block));

        return str_starts_with($text, $block) && (trim($rest) === '' || $this->newlinesAtStart($rest) >= 2);
    }

    /**
     * A text without the blank lines at its ends. Spaces on the lines that are left stay, as they can mean something in
     * Markdown.
     */
    private function withoutBlankEnds(string $text): string
    {
        $text = substr($text, $this->startOfLine($text, strspn($text, self::BLANK)));

        return substr($text, 0, $this->endOfLine($text, strlen(rtrim($text, self::BLANK))));
    }

    private function startOfLine(string $text, int $at): int
    {
        $newline = strrpos(substr($text, 0, $at), "\n");

        return $newline === false ? 0 : $newline + 1;
    }

    private function endOfLine(string $text, int $at): int
    {
        $newline = strpos($text, "\n", $at);

        return $newline === false ? strlen($text) : $newline;
    }

    private function newlinesAtStart(string $text): int
    {
        return substr_count(substr($text, 0, strspn($text, self::BLANK)), "\n");
    }

    private function newlinesAtEnd(string $text): int
    {
        return substr_count(substr($text, strlen(rtrim($text, self::BLANK))), "\n");
    }
}
