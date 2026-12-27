<?php

namespace App\Actions\Markdown;

use Illuminate\Support\HtmlString;
use League\CommonMark\GithubFlavoredMarkdownConverter;

/**
 * Renders Markdown as HTML that's safe to put on a page. Show it with `<x-markdown>`, which styles it.
 *
 * It's GitHub-flavoured, with Linear's collapsible sections (SplitCollapsibleSections) as closed `<details>`. The text
 * is untrusted: raw HTML is shown as text, links that could run something lose their address, and an image from another
 * site becomes a link, because loading it would tell that site the text was read.
 */
class RenderMarkdown
{
    /**
     * The limits keep hostile text from using up the server's memory or time.
     */
    private const array OPTIONS = [
        'html_input' => 'escape',
        'allow_unsafe_links' => false,
        'max_nesting_level' => 100,
        'max_delimiters_per_line' => 1000,
    ];

    public function __construct(private SplitCollapsibleSections $splitCollapsibleSections) {}

    public function handle(?string $markdown): HtmlString
    {
        $pieces = $this->splitCollapsibleSections->handle($markdown ?? '');

        return new HtmlString($this->render($pieces, new GithubFlavoredMarkdownConverter(self::OPTIONS)));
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
