<?php

namespace App\Actions\GitHub;

use App\Actions\Issues\FindMentionedIssues;
use App\Actions\Markdown\LinkIssueIdentifiers;
use App\Actions\Markdown\RenderMarkdown;
use App\Models\Issue;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;

/**
 * Finds the issues a pull request names: by its branch, `feature/<key>-<number>`, or by an id in its title or body. The
 * title and body go by the pattern that links ids in Hub's own text, and the body is read as Markdown, so code and raw
 * HTML don't count. A link can't be removed, so this is stricter than FindMentionedIssues, which only looks them up.
 */
class FindNamedIssues
{
    /**
     * In any case, with nothing but a `-` or the end after the number. A key is 2 to 5 characters.
     */
    private const string BRANCH = '/\Afeature\/([a-z][a-z0-9]{1,4}-[1-9][0-9]*+)(?=-|\z)/i';

    public function __construct(private FindMentionedIssues $findMentionedIssues) {}

    /**
     * In two queries at most, and none when nothing is named. An id with no issue is left out.
     *
     * @return array<string, Issue> by identifier
     */
    public function handle(string $title, ?string $body, string $headBranch): array
    {
        return $this->findMentionedIssues->handle($this->identifiers($title, $body, $headBranch));
    }

    /**
     * The ids named, each once, whether or not there are such issues.
     *
     * @return list<string>
     */
    public function identifiers(string $title, ?string $body, string $headBranch): array
    {
        $identifiers = preg_match(self::BRANCH, $headBranch, $branch) === 1 ? [strtoupper($branch[1])] : [];

        foreach ([$title, ...$this->texts((string) $body)] as $text) {
            preg_match_all(LinkIssueIdentifiers::PATTERN, $text, $matches);
            array_push($identifiers, ...$matches[0]);
        }

        return array_values(array_unique($identifiers));
    }

    /**
     * The body's text as the parser reads it. A body too long to format isn't read, as the parser can run out of memory.
     *
     * @return list<string>
     */
    private function texts(string $body): array
    {
        if ($body === '' || strlen($body) > RenderMarkdown::MAX_BYTES) {
            return [];
        }

        $environment = (new GithubFlavoredMarkdownConverter(RenderMarkdown::OPTIONS))->getEnvironment();
        $walker = (new MarkdownParser($environment))->parse($body)->walker();
        $texts = [];

        while ($event = $walker->next()) {
            $node = $event->getNode();

            // A node with children is met twice, but text has none.
            if ($node instanceof Text) {
                $texts[] = $node->getLiteral();
            }
        }

        // The parsed document refers to itself, so it would stay in memory in a worker that reads many.
        unset($walker, $event, $node);
        gc_collect_cycles();

        return $texts;
    }
}
