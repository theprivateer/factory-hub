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
 * Make one for each text: it counts its links, up to MAX_LINKS, across the text's sections.
 */
class LinkIssueIdentifiers
{
    /**
     * The most links in one text. Later identifiers stay plain, so that a text of nothing but identifiers can't make a
     * huge page.
     */
    public const int MAX_LINKS = 500;

    /**
     * An identifier that isn't part of something longer, such as a branch name, a file name or `P-HUB-35`.
     */
    private const string PATTERN = '/(?<![\p{L}\p{M}\p{N}_\/\-])(?<![\p{L}\p{M}\p{N}_]\.)'
        .'[A-Z][A-Z0-9]{1,4}-[1-9][0-9]*+'
        .'(?![\p{L}\p{M}\p{N}_]|[\-\/.][\p{L}\p{M}\p{N}_])/u';

    private int $links = 0;

    /**
     * @param  array<string, Issue>  $issues  by identifier, from FindMentionedIssues
     */
    public function __construct(private array $issues) {}

    public function __invoke(DocumentParsedEvent $event): void
    {
        foreach ($this->textRuns($event->getDocument()) as $run) {
            $this->link($run);
        }
    }

    /**
     * The text outside links and images, as runs of neighbouring nodes. The parser can split a word across nodes, so
     * a run is read as one. They're all gathered before any is replaced, so the walk never meets what's been added.
     *
     * @return list<list<Text>>
     */
    private function textRuns(Node $document): array
    {
        $runs = [];
        $run = [];
        $inside = 0;
        $walker = $document->walker();

        while ($event = $walker->next()) {
            $node = $event->getNode();

            // One with no children is only entered, never left.
            if (($node instanceof Link || $node instanceof Image) && $node->hasChildren()) {
                $inside += $event->isEntering() ? 1 : -1;
            }

            if (! $node instanceof Text || $inside > 0) {
                continue;
            }

            if ($run !== [] && $node->previous() !== $run[array_key_last($run)]) {
                $runs[] = $run;
                $run = [];
            }

            $run[] = $node;
        }

        if ($run !== []) {
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * @param  list<Text>  $run
     */
    private function link(array $run): void
    {
        if ($this->links >= self::MAX_LINKS) {
            return;
        }

        $text = implode('', array_map(fn (Text $node): string => $node->getLiteral(), $run));
        preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE);

        $nodes = [];
        $from = 0;

        foreach ($matches[0] as [$identifier, $offset]) {
            if (! isset($this->issues[$identifier])) {
                continue;
            }

            if ($offset > $from) {
                $nodes[] = new Text(substr($text, $from, $offset - $from));
            }

            $nodes[] = $this->linkTo($this->issues[$identifier], $identifier);
            $from = $offset + strlen($identifier);

            if (++$this->links >= self::MAX_LINKS) {
                break;
            }
        }

        if ($nodes === []) {
            return;
        }

        if ($from < strlen($text)) {
            $nodes[] = new Text(substr($text, $from));
        }

        foreach ($nodes as $node) {
            $run[0]->insertBefore($node);
        }

        foreach ($run as $node) {
            $node->detach();
        }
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
