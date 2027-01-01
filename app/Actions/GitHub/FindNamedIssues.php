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
 *
 * It says which of them the title or body says it fixes, too.
 */
class FindNamedIssues
{
    /**
     * In any case, with nothing but a `-` or the end after the number. A key is 2 to 5 characters.
     */
    private const string BRANCH = '/\Afeature\/([a-z][a-z0-9]{1,4}-[1-9][0-9]*+)(?=-|\z)/i';

    /**
     * `Fixes HUB-5`: the word in any case, and one id. It closes the issue, and a wrong close is easy to miss, so nothing
     * looser counts, such as `Fixed HUB-5` or the second id in `Fixes HUB-5 and HUB-6`.
     */
    private const string FIXES = '/(?<![\p{L}\p{M}\p{N}_\/\-])(?i:fixes|closes|resolves):?\h++('.LinkIssueIdentifiers::IDENTIFIER.')/u';

    public function __construct(private FindMentionedIssues $findMentionedIssues) {}

    /**
     * In two queries at most, and none when nothing is named. An id with no issue is left out. Those fixed are among those
     * named.
     *
     * @return array{named: array<string, Issue>, fixed: array<string, Issue>} each by identifier
     */
    public function handle(string $title, ?string $body, string $headBranch): array
    {
        $identifiers = $this->identifiers($title, $body, $headBranch);
        $named = $this->findMentionedIssues->handle($identifiers['named']);

        return ['named' => $named, 'fixed' => array_intersect_key($named, array_flip($identifiers['fixed']))];
    }

    /**
     * The ids named and those fixed, each once, whether or not there are such issues.
     *
     * @return array{named: list<string>, fixed: list<string>}
     */
    public function identifiers(string $title, ?string $body, string $headBranch): array
    {
        $named = preg_match(self::BRANCH, $headBranch, $branch) === 1 ? [strtoupper($branch[1])] : [];
        $fixed = [];

        foreach ([$title, ...$this->texts((string) $body)] as $text) {
            preg_match_all(LinkIssueIdentifiers::PATTERN, $text, $matches);
            array_push($named, ...$matches[0]);

            preg_match_all(self::FIXES, $text, $matches);
            array_push($fixed, ...$matches[1]);
        }

        return ['named' => array_values(array_unique($named)), 'fixed' => array_values(array_unique($fixed))];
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
