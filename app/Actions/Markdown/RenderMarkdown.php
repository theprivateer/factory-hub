<?php

namespace App\Actions\Markdown;

use App\Actions\Issues\FindMentionedIssues;
use App\Models\Issue;
use Illuminate\Support\HtmlString;
use League\CommonMark\Event\DocumentParsedEvent;
use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * Renders Markdown as HTML that's safe to put on a page. Show it with `<x-markdown>`, which styles it.
 *
 * It's GitHub-flavoured, with Linear's collapsible sections (SplitCollapsibleSections) as closed `<details>`. The text
 * is untrusted: raw HTML is shown as text, links that could run something lose their address, and an image from another
 * site becomes a link, because loading it would tell that site the text was read.
 *
 * The identifier of an issue that exists, such as `HUB-5`, links to it (LinkIssueIdentifiers).
 *
 * Text longer than MAX_BYTES isn't formatted: it's shown as written, escaped, with a line saying why.
 */
class RenderMarkdown
{
    /**
     * The longest text that's formatted, in bytes. Very dense Markdown can use up a request's memory inside the parser,
     * whose own limits don't stop it: about 110 KB of `[` on one line is too much for 128 MB.
     */
    public const int MAX_BYTES = 50 * 1024;

    /**
     * The memory a text took is freed straight after it's formatted when it's longer than this. PHP frees what shorter
     * ones leave in its own time.
     */
    private const int COLLECT_ABOVE_BYTES = 10 * 1024;

    /**
     * The limits keep hostile text from using up the server's memory or time. FindNamedIssues parses with them too.
     */
    public const array OPTIONS = [
        'html_input' => 'escape',
        'allow_unsafe_links' => false,
        'max_nesting_level' => 100,
        'max_delimiters_per_line' => 1000,
    ];

    /**
     * `$maxBytes` is for tests of the parser's own limits, which need longer text to reach it.
     */
    public function __construct(
        private SplitCollapsibleSections $splitCollapsibleSections,
        private FindMentionedIssues $findMentionedIssues,
        private int $maxBytes = self::MAX_BYTES,
    ) {}

    /**
     * `$asWritten` leaves the text unformatted whatever its length, for a page that has formatted as much as it can.
     *
     * `$issues` are the ones the text could mention, from FindMentionedIssues, for a page that looks them up once for
     * all its texts. Left null, they're looked up here. Such a page also limits the links in all of them together, with
     * one `$linkAllowance`.
     *
     * @param  array<string, Issue>|null  $issues
     */
    public function handle(?string $markdown, bool $asWritten = false, ?array $issues = null, ?LinkAllowance $linkAllowance = null): HtmlString
    {
        $markdown ??= '';

        if (strlen($markdown) > $this->maxBytes) {
            return $this->asWritten($markdown, __("This text is too long to format, so it's shown as it was written."));
        }

        if ($asWritten && trim($markdown) !== '') {
            return $this->asWritten($markdown, __("There's too much text on this page to format it all, so this is shown as it was written."));
        }

        $pieces = $this->splitCollapsibleSections->handle($markdown);
        $converter = new GithubFlavoredMarkdownConverter(self::OPTIONS);
        $issues ??= $this->findMentionedIssues->handle([$markdown]);

        if ($issues !== []) {
            $converter->getEnvironment()->addEventListener(DocumentParsedEvent::class, new LinkIssueIdentifiers($issues, $linkAllowance));
        }

        $html = $this->render($pieces, $converter);

        // What the parser made refers to itself, so it would stay in memory while the page's next long text is formatted.
        if (strlen($markdown) > self::COLLECT_ABOVE_BYTES) {
            gc_collect_cycles();
        }

        return new HtmlString($html);
    }

    /**
     * The whole text, escaped, with its line breaks kept (by `.markdown .as-written`).
     */
    private function asWritten(string $markdown, string $why): HtmlString
    {
        return new HtmlString('<p><em>'.e($why)."</em></p>\n<div class=\"as-written\">".e($markdown)."</div>\n");
    }

    /**
     * Every piece goes through the one converter, which starts afresh for each. `Str::markdown()` makes the same converter
     * on every call, and since its parts refer to each other, thousands of them would wait in memory for PHP's collector.
     *
     * @param  list<mixed>  $pieces  what SplitCollapsibleSections gives
     */
    private function render(array $pieces, GithubFlavoredMarkdownConverter $converter): string
    {
        $html = '';

        foreach ($pieces as $piece) {
            $html .= is_array($piece)
                ? '<details><summary>'.e($piece['title'])."</summary>\n".$this->render($piece['content'], $converter)."</details>\n"
                : $this->replaceOtherSitesImages((string) $converter->convert($piece));
        }

        return $html;
    }

    /**
     * Turn every image that isn't Hub's own into a link, or into its description alone when it has no address (the
     * parser empties an unsafe one) or is in a link already, since links can't nest.
     *
     * Raw HTML is escaped by now, so the only tags are the parser's own, and its attributes have `<`, `>` and `"` escaped.
     */
    private function replaceOtherSitesImages(string $html): string
    {
        $inLink = false;

        return (string) preg_replace_callback('/<(a|\/a|img)(?: [^>]*)?>/', function (array $match) use (&$inLink): string {
            if ($match[1] !== 'img') {
                $inLink = $match[1] === 'a';

                return $match[0];
            }

            $address = $this->attribute($match[0], 'src');

            if ($this->isOwnAddress(html_entity_decode($address, ENT_QUOTES | ENT_HTML5))) {
                return $match[0];
            }

            $description = $this->attribute($match[0], 'alt');
            $description = trim($description) === '' ? e(__('Image')) : $description;

            return $address === '' || $inLink ? $description : '<a href="'.$address.'">'.$description.'</a>';
        }, $html);
    }

    /**
     * An attribute of one of the parser's tags, still escaped, or an empty string when it has none.
     */
    private function attribute(string $tag, string $name): string
    {
        return preg_match('/ '.$name.'="([^"]*)"/', $tag, $matches) === 1 ? $matches[1] : '';
    }

    /**
     * Whether an address is on Hub itself: it starts with a single `/`, or with APP_URL followed by `/`. Browsers read
     * `/\` as `//`, which starts another site's address.
     */
    private function isOwnAddress(string $address): bool
    {
        $appUrl = rtrim((string) config('app.url'), '/');

        return preg_match('/^\/(?![\/\\\\])/', $address) === 1
            || ($appUrl !== '' && str_starts_with($address, $appUrl.'/'));
    }
}
