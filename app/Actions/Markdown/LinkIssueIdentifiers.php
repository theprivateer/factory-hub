<?php

namespace App\Actions\Markdown;

use App\Models\Issue;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\CommonMark\Node\Inline\Link;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Node\Node;

/**
 * Turns issue identifiers, such as `HUB-5`, in a parsed document into links to the issues. It works on text alone, so
 * code is left as it is, and so are the text of a link (an address too) and an image's description.
 *
 * Make one for each text: it counts its links, up to MAX_LINKS, across the text's sections. A page with many texts
 * gives them one LinkAllowance to share too.
 */
class LinkIssueIdentifiers
{
    /**
     * The most links in one text. Later identifiers stay plain, so that a text of nothing but identifiers can't make a
     * huge page.
     */
    public const int MAX_LINKS = 500;

    /**
     * An identifier that isn't part of something longer, such as a branch name, a file name or `P-HUB-35`. It's for a
     * pattern with `/` around it and the `u` flag: PATTERN here, and FindNamedIssues' own.
     */
    public const string IDENTIFIER = '(?<![\p{L}\p{M}\p{N}_\/\-])(?<![\p{L}\p{M}\p{N}_]\.)'
        .'[A-Z][A-Z0-9]{1,4}-[1-9][0-9]*+'
        .'(?![\p{L}\p{M}\p{N}_]|[\-\/.][\p{L}\p{M}\p{N}_])';

    /** FindNamedIssues goes by it too. */
    public const string PATTERN = '/'.self::IDENTIFIER.'/u';

    private int $links = 0;

    /**
     * @param  array<string, Issue>  $issues  by identifier, from FindMentionedIssues
     */
    public function __construct(private array $issues, private ?LinkAllowance $allowance = null) {}

    public function __invoke(DocumentParsedEvent $event): void
    {
        foreach ($this->textNodes($event->getDocument()) as $node) {
            $this->link($node);
        }
    }

    /**
     * The text outside links and images. The parser has merged neighbouring text by now, so no identifier is split
     * across nodes. They're all gathered before any is replaced, so the walk never meets what's been added.
     *
     * @return list<Text>
     */
    private function textNodes(Node $document): array
    {
        $nodes = [];
        $inside = 0;
        $walker = $document->walker();

        while ($event = $walker->next()) {
            $node = $event->getNode();

            // One with no children is only entered, never left.
            if (($node instanceof Link || $node instanceof Image) && $node->hasChildren()) {
                $inside += $event->isEntering() ? 1 : -1;
            }

            if ($node instanceof Text && $inside === 0) {
                $nodes[] = $node;
            }
        }

        return $nodes;
    }

    private function link(Text $node): void
    {
        if ($this->isFull()) {
            return;
        }

        $text = $node->getLiteral();
        preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);

        $parts = [];
        $from = 0;

        foreach ($matches[0] as [$identifier, $offset]) {
            if (! isset($this->issues[$identifier])) {
                continue;
            }

            if ($offset > $from) {
                $parts[] = new Text(substr($text, $from, $offset - $from));
            }

            $parts[] = $this->linkTo($this->issues[$identifier], $identifier);
            $from = $offset + strlen($identifier);

            $this->links++;
            $this->allowance?->use();

            if ($this->isFull()) {
                break;
            }
        }

        if ($parts === []) {
            return;
        }

        if ($from < strlen($text)) {
            $parts[] = new Text(substr($text, $from));
        }

        foreach ($parts as $part) {
            $node->insertBefore($part);
        }

        $node->detach();
    }

    private function isFull(): bool
    {
        return $this->links >= self::MAX_LINKS || $this->allowance?->isUsedUp();
    }

    private function linkTo(Issue $issue, string $identifier): Link
    {
        $link = new Link(route('issues.show', $identifier), $identifier, "{$issue->title} ({$issue->status->label()})");
        $link->data->set('attributes/wire:navigate', true);

        if ($issue->status->isClosed()) {
            $link->data->set('attributes/class', 'closed-issue');
        }

        return $link;
    }
}
