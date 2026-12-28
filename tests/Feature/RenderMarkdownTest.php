<?php

use App\Actions\Issues\FindMentionedIssues;
use App\Actions\Markdown\LinkIssueIdentifiers;
use App\Actions\Markdown\RenderMarkdown;
use App\Actions\Markdown\SplitCollapsibleSections;
use App\Enums\IssueStatus;
use App\Models\Issue;
use App\Models\Project;
use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use League\CommonMark\Node\Inline\Text;
use League\CommonMark\Parser\MarkdownParser;

function renderMarkdown(?string $markdown): string
{
    return app(RenderMarkdown::class)->handle($markdown)->toHtml();
}

/**
 * The rendered Markdown as a browser would read it.
 */
function renderedPage(?string $markdown): HTMLDocument
{
    return HTMLDocument::createFromString('<!DOCTYPE html><body>'.renderMarkdown($markdown).'</body>', LIBXML_NOERROR);
}

/**
 * The text of every element a selector matches, trimmed.
 *
 * @return list<string>
 */
function textsOf(HTMLDocument $page, string $selector): array
{
    return array_map(fn (Element $element): string => trim($element->textContent), iterator_to_array($page->querySelectorAll($selector), false));
}

/**
 * Check there's nothing on the page but the elements and attributes Markdown makes, and that no address could run
 * anything or load anything from another site.
 */
function expectSafe(HTMLDocument $page, array $alsoAllowed = []): void
{
    $elements = ['a', 'blockquote', 'br', 'code', 'del', 'details', 'em', 'h1', 'h2', 'h3', 'hr', 'img', 'input', 'li', 'ol', 'p', 'pre', 'strong', 'summary', 'table', 'tbody', 'td', 'th', 'thead', 'tr', 'ul'];
    $attributes = ['align', 'alt', 'checked', 'class', 'disabled', 'href', 'src', 'start', 'title', 'type', ...$alsoAllowed];

    foreach ($page->body->querySelectorAll('*') as $element) {
        expect($element->localName)->toBeIn($elements);

        foreach ($element->attributes as $attribute) {
            expect($attribute->name)->toBeIn($attributes);
        }

        if ($element->hasAttribute('href')) {
            // Browsers drop control characters and spaces at the start of an address, and tabs and line breaks in it.
            $address = preg_replace('/[\x00-\x20]+/', '', $element->getAttribute('href'));
            expect($address)->not->toMatch('/^(javascript|vbscript|data|file):/i');
        }

        if ($element->hasAttribute('src')) {
            expect($element->getAttribute('src'))->toMatch('/^\/[^\/\\\\]/');
        }
    }
}

test('GitHub-flavoured Markdown renders as the right elements', function () {
    $page = renderedPage(<<<'MARKDOWN'
        | Left | Middle | Right |
        |:-----|:------:|------:|
        | one | two | three |

        - [x] Done
        - [ ] Not done

        ```php
        echo '<b>';
        ```

        1. First

        [A link](https://example.com/page) and ~~gone~~
        MARKDOWN);

    expect(textsOf($page, 'th'))->toBe(['Left', 'Middle', 'Right'])
        ->and(textsOf($page, 'td[align="center"]'))->toBe(['two'])
        ->and(textsOf($page, 'td[align="right"]'))->toBe(['three'])
        ->and(textsOf($page, 'ul > li:has(> input[type="checkbox"][checked][disabled])'))->toBe(['Done'])
        ->and(textsOf($page, 'ul > li:has(> input[type="checkbox"]:not([checked])[disabled])'))->toBe(['Not done'])
        ->and(textsOf($page, 'pre > code.language-php'))->toBe(["echo '<b>';"])
        ->and(textsOf($page, 'ol > li'))->toBe(['First'])
        ->and(textsOf($page, 'a[href="https://example.com/page"]'))->toBe(['A link'])
        ->and(textsOf($page, 'del'))->toBe(['gone']);
});

dataset('unsafe text', [
    'a script' => ['<script>alert(1)</script>', 'alert(1)'],
    'a script in a sentence' => ['Hello <script>alert(1)</script> there', 'alert(1)'],
    'an unclosed script' => ['<script src="https://example.com/a.js">', 'example.com/a.js'],
    'an image with onerror' => ['Hello <img src=x onerror=alert(1)> there', 'onerror=alert(1)'],
    'an image with onerror on its own line' => ['<img src=x onerror=alert(1)>', 'onerror=alert(1)'],
    'an svg with onload' => ['<svg onload=alert(1)>', 'onload=alert(1)'],
    'an iframe' => ['<iframe src="https://example.com"></iframe>', 'iframe'],
    'a style' => ['<style>body { background: url(https://example.com/a.png) }</style>', 'background'],
    'a form' => ['<form action="https://example.com"><input name="email"><button>Go</button></form>', 'Go'],
    'an HTML block' => ["<div class=\"fixed\" onclick=\"alert(1)\">\n\nInside\n\n</div>", 'Inside'],
    'a comment that never ends' => ['<!-- hidden', 'hidden'],
    'details that open by themselves' => ['<details open ontoggle="alert(1)"><summary>Title</summary>Text</details>', 'ontoggle'],
    'tags that close the section' => ['</details></div></main><script>alert(1)</script>', 'alert(1)'],
    'a link with onclick' => ['<a href="https://example.com" onclick="alert(1)">Click</a>', 'Click'],
    'a javascript link' => ['[Click](javascript:alert(1))', 'Click'],
    'a javascript link in mixed case' => ['[Click](JaVaScRiPt:alert(1))', 'Click'],
    'a javascript link with an entity' => ['[Click](&#106;avascript:alert(1))', 'Click'],
    'a javascript link with an entity for the colon' => ['[Click](javascript&colon;alert(1))', 'Click'],
    'a javascript link split by a tab' => ['[Click](java&Tab;script:alert(1))', 'Click'],
    'a javascript link split by a line break' => ['[Click](java&NewLine;script:alert(1))', 'Click'],
    'a javascript link after a control character' => ['[Click](&#1;javascript:alert(1))', 'Click'],
    'a javascript link after a space' => ['[Click](<&#32;javascript:alert(1)>)', 'Click'],
    'a javascript link by reference' => ["[Click][1]\n\n[1]: javascript:alert(1)", 'Click'],
    'a javascript autolink' => ['<javascript:alert(1)>', 'javascript:alert(1)'],
    'a vbscript link' => ['[Click](vbscript:msgbox(1))', 'Click'],
    'a file link' => ['[Click](file:///etc/passwd)', 'Click'],
    'a data link' => ['[Click](data:text/html,<script>alert(1)</script>)', 'Click'],
    'a data link in base64' => ['[Click](data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==)', 'Click'],
    'a javascript image' => ['![Picture](javascript:alert(1))', 'Picture'],
    'an svg data image' => ['![Picture](data:image/svg+xml,%3Csvg%20onload=alert(1)%3E)', 'Picture'],
    'an address with a quote in it' => ['[Click](https://example.com/"onmouseover="alert(1))', 'Click'],
    'a link title with a quote in it' => ['[Click](https://example.com "a\" onmouseover=\"alert(1)")', 'Click'],
    'an image description with a quote and a tag in it' => ['![a" onerror="alert(1) <img src=x>](https://example.com/a.png)', 'onerror="alert(1)'],
    'an image title with a quote and a tag in it' => ['![Picture](/a.png "a\" onerror=\"alert(1)\"><script>")', ''],
    'a code language with a quote in it' => ["```\"onclick=\"alert(1)\"><script>\ncode\n```", 'code'],
    'HTML in code' => ['`<script>alert(1)</script>`', '<script>alert(1)</script>'],
    'HTML in a table' => ["| a |\n|---|\n| <script>alert(1)</script> |", 'alert(1)'],
]);

test('unsafe text runs nothing, and its words still show', function (string $markdown, string $words) {
    $page = renderedPage($markdown);

    expectSafe($page);
    expect($page->querySelectorAll('details'))->toHaveCount(0)
        ->and($page->body->textContent)->toContain($words);
})->with('unsafe text');

test('unsafe text in a collapsible section runs nothing, and its words still show', function (string $markdown, string $words) {
    $page = renderedPage("+++ Outer\n\n>>> Inner\n\n{$markdown}\n\n>>>\n\n+++\n\nAfter");

    expectSafe($page);
    expect($page->querySelectorAll('details'))->toHaveCount(2)
        ->and($page->querySelectorAll('details[open]'))->toHaveCount(0)
        ->and($page->querySelector('details details')->textContent)->toContain($words)
        ->and(textsOf($page, 'body > p'))->toBe(['After']);
})->with('unsafe text');

test("a section's title is escaped plain text", function (string $marker) {
    $title = '</summary></details><script>alert("1")</script> \'quoted\' **bold** &amp; [x](javascript:alert(1))';

    $page = renderedPage("{$marker} {$title}\n\nText\n\n{$marker}");

    expectSafe($page);
    expect(textsOf($page, 'details > summary'))->toBe([$title])
        ->and($page->querySelector('summary')->childElementCount)->toBe(0)
        ->and(textsOf($page, 'details > p'))->toBe(['Text']);
})->with(['>>>', '+++']);

test("Hub's own images show", function (string $address) {
    config(['app.url' => 'https://hub.example.com']);

    $image = renderedPage("![A picture]({$address})")->querySelector('img');

    expect($image->getAttribute('src'))->toBe($address)
        ->and($image->getAttribute('alt'))->toBe('A picture');
})->with(['/files/a.png', 'https://hub.example.com/files/a.png']);

test("another site's image is a link to it", function (string $address) {
    config(['app.url' => 'https://hub.example.com']);

    $page = renderedPage("Before ![A picture]({$address}) after");

    expect($page->querySelectorAll('img'))->toHaveCount(0)
        ->and(textsOf($page, 'a'))->toBe(['A picture'])
        ->and($page->querySelector('a')->getAttribute('href'))->toBe($address)
        ->and(textsOf($page, 'p'))->toBe(['Before A picture after']);
})->with([
    'https://example.com/a.png',
    'http://example.com/a.png?b=1&c=2',
    '//example.com/a.png',
    'https://hub.example.com.example.com/a.png',
    'https://hub.example.com@example.com/a.png',
    'http://hub.example.com/a.png',
    'a.png',
]);

test('an address a browser would read as another site is not shown as an image', function (string $address) {
    $page = renderedPage("![A picture]({$address})");

    foreach ($page->querySelectorAll('img') as $image) {
        // A backslash, tab or line break has to be encoded, or the browser would go to the other site.
        expect($image->getAttribute('src'))->toMatch('/^\/%(5C|09|0A)/i');
    }
    expect($page->body->textContent.$page->querySelector('img')?->getAttribute('alt'))->toContain('A picture');
})->with([
    'a backslash' => '/\\example.com/a.png',
    'an escaped backslash' => '/&#92;example.com/a.png',
    'a tab' => '/&Tab;/example.com/a.png',
    'a line break' => '/&NewLine;/example.com/a.png',
    'an entity for the slash' => '/&sol;example.com/a.png',
]);

test('no other site counts as Hub when APP_URL is blank', function () {
    config(['app.url' => '']);

    expect(renderedPage('![A picture](//example.com/a.png)')->querySelectorAll('img'))->toHaveCount(0);
});

test('an image with no description is called Image', function () {
    $page = renderedPage('![](https://example.com/a.png)');

    expect(textsOf($page, 'a[href="https://example.com/a.png"]'))->toBe(['Image']);
});

test('an image with an unsafe address is its description alone', function () {
    expect(renderMarkdown('![A picture](javascript:alert(1))'))->toBe("<p>A picture</p>\n");
});

test("another site's image in a link is the link's text", function () {
    $page = renderedPage('[![Build status](https://example.com/badge.png)](https://example.com/builds) ![Second](https://example.com/b.png)');

    expect(textsOf($page, 'a'))->toBe(['Build status', 'Second'])
        ->and($page->querySelector('a')->getAttribute('href'))->toBe('https://example.com/builds')
        ->and($page->querySelectorAll('img'))->toHaveCount(0);
});

test('an image tag in code stays as code', function () {
    expect(textsOf(renderedPage('`<img src="https://example.com/a.png" alt="A">`'), 'code'))
        ->toBe(['<img src="https://example.com/a.png" alt="A">']);
});

test('a collapsible section renders closed, with its title and its Markdown inside', function (string $open, string $close, string $title, string $newline) {
    $page = renderedPage(implode($newline, ['Before', '', $open, '', '* An **item**', '', $close, '', 'After']));

    expect($page->querySelectorAll('details'))->toHaveCount(1)
        ->and($page->querySelector('details')->hasAttribute('open'))->toBeFalse()
        ->and(textsOf($page, 'details > summary:first-child'))->toBe([$title])
        ->and(textsOf($page, 'details > ul > li'))->toBe(['An item'])
        ->and(textsOf($page, 'details strong'))->toBe(['item'])
        ->and(textsOf($page, 'body > p'))->toBe(['Before', 'After'])
        ->and($page->body->textContent)->not->toContain('>>>')->not->toContain('+++');
})->with([
    '>>>' => ['>>> Agent notes', '>>>', 'Agent notes'],
    '+++' => ['+++ Agent notes (from a capture)', '+++', 'Agent notes (from a capture)'],
    'spaces after the markers' => ['>>> Agent notes  ', '>>>  ', 'Agent notes'],
])->with([
    '\n' => ["\n"],
    '\r\n' => ["\r\n"],
    '\r' => ["\r"],
]);

test('a section works at the start and the end of the text, two in a row, and without blank lines', function (string $markdown) {
    $page = renderedPage($markdown);

    expect(textsOf($page, 'body > details > summary'))->toBe(['One', 'Two'])
        ->and(textsOf($page, 'details > p'))->toBe(['First', 'Second'])
        ->and($page->body->childElementCount)->toBe(2);
})->with([
    '>>> with blank lines' => ">>> One\n\nFirst\n\n>>>\n\n>>> Two\n\nSecond\n\n>>>",
    '>>> without' => ">>> One\nFirst\n>>>\n>>> Two\nSecond\n>>>",
    '+++ with blank lines' => "+++ One\n\nFirst\n\n+++\n\n+++ Two\n\nSecond\n\n+++\n",
    '+++ without' => "+++ One\nFirst\n+++\n+++ Two\nSecond\n+++",
    'one of each' => ">>> One\nFirst\n>>>\n+++ Two\nSecond\n+++",
]);

test('an empty +++ section shows its title', function () {
    expect(textsOf(renderedPage("+++ Nothing here\n+++"), 'details'))->toBe(['Nothing here']);
});

test('quotes stay quotes', function (string $markdown, array $words) {
    $page = renderedPage($markdown);

    expect($page->querySelectorAll('details'))->toHaveCount(0)
        ->and($page->querySelectorAll('blockquote blockquote blockquote'))->toHaveCount(1);

    foreach ($words as $word) {
        expect(textsOf($page, 'blockquote')[0])->toContain($word);
    }
})->with([
    'one line' => ['>>> a', ['a']],
    'lines in a row' => [">>> a\n>>> b", ['a', 'b']],
    'lines in a row, with a blank one between them' => [">>> a\n>>>\n>>> b", ['a', 'b']],
    'quotes that go deeper' => ["> a\n>> b\n>>> c", ['a', 'b', 'c']],
    'a line under a deeper one' => [">>> a\n> b", ['a', 'b']],
]);

test('markers in code stay as code', function (string $markdown, string $code) {
    $page = renderedPage($markdown);

    expect($page->querySelectorAll('details'))->toHaveCount(0)
        ->and(textsOf($page, 'pre > code'))->toBe([$code]);
})->with([
    'backticks' => ["```\n>>> A\n\ntext\n\n>>>\n```", ">>> A\n\ntext\n\n>>>"],
    'tildes' => ["~~~\n+++ A\n+++\n~~~", "+++ A\n+++"],
    'an info string' => ["```diff title\n+++ A\n+++\n```", "+++ A\n+++"],
    'an indented fence' => ["   ```\n+++ A\n+++\n   ```", "+++ A\n+++"],
    'a longer fence, with a shorter one in it' => ["````\n```\n+++ A\n```\n+++\n````", "```\n+++ A\n```\n+++"],
    'tildes, with backticks in them' => ["~~~\n```\n+++ A\n+++\n~~~", "```\n+++ A\n+++"],
    'a closing fence with text after it' => ["```\n+++ A\n``` no\n+++\n```", "+++ A\n``` no\n+++"],
    'an unclosed fence' => ["```\n+++ A\n+++", "+++ A\n+++"],
    'indented code' => ["    +++ A\n    +++", "+++ A\n+++"],
]);

test('backticks with a backtick after them do not start a fence', function () {
    $page = renderedPage("``` not ` a fence\n\n+++ A\n\ntext\n\n+++");

    expect(textsOf($page, 'details > summary'))->toBe(['A']);
});

/**
 * Whether the parser alone, with no collapsible sections, puts some words in a code block.
 */
function parserReadsAsCode(string $markdown, string $words): bool
{
    $page = HTMLDocument::createFromString('<!DOCTYPE html><body>'.Str::markdown($markdown, ['html_input' => 'escape']).'</body>', LIBXML_NOERROR);

    return str_contains(implode("\n", textsOf($page, 'pre > code')), $words);
}

test('a section after a fence in a list item is a section, unless the parser reads it as code', function (string $before, bool $isCode) {
    $markdown = "{$before}\n\n>>> Agent notes\n\nText\n\n>>>";

    $page = renderedPage($markdown);

    expect(parserReadsAsCode($markdown, '>>> Agent notes'))->toBe($isCode)
        ->and(textsOf($page, 'details > summary'))->toBe($isCode ? [] : ['Agent notes'])
        ->and(textsOf($page, 'details > p'))->toBe($isCode ? [] : ['Text']);

    preg_match_all('/\w+/', $before, $words);
    foreach (array_diff($words[0], ['bash', '1', '2', '3', '10']) as $word) {
        expect($page->body->textContent)->toContain($word);
    }
})->with([
    'a number' => ["1. ```bash\n   npm run build\n   ```", false],
    'a number with a bracket' => ["1) ```bash\n   npm run build\n   ```", false],
    'a dash' => ["- ```\n  npm run build\n  ```", false],
    'an asterisk' => ["* ```\n  npm run build\n  ```", false],
    'a plus' => ["+ ```\n  npm run build\n  ```", false],
    'tildes' => ["- ~~~\n  npm run build\n  ~~~", false],
    'a tab after the marker' => ["-\t```\n\tnpm run build\n\t```", false],
    'spaces before the marker' => [" - ```\n   npm run build\n   ```", false],
    'markers nested on one line' => ["- 1. ```\n     npm run build\n     ```", false],
    'a nested list' => ["- One\n  - ```\n    npm run build\n    ```", false],
    'several items' => ["1. ```bash\n   one\n   ```\n2. ```bash\n   two\n   ```\n3. Three", false],
    'a line between items that carries on the text above' => ["1. One\ncarries on\n2. ```bash\n   two\n   ```", false],
    'a fence on a later line' => ["- One\n\n  ```\n  npm run build\n  ```", false],
    'a fence on a later line, indented more than 3 spaces' => ["10. One\n\n    ```\n    npm run build\n    ```", false],
    'a blank line in the code' => ["- ```\n  one\n\n  two\n  ```", false],
    'a fence never closed, ended by the item' => ["1. ```bash\n   npm run build", false],
    'a later fence never closed, ended by the item' => ["- One\n\n  ```\n  npm run build", false],
    'a fence never closed, then text' => ["- ```\n  npm run build\n\nAfter", false],
    'no fence' => ["- One\n- Two\n  more", false],
    'no fence, then a fence of its own' => ["- One\n\n```\nnpm run build\n```", false],
    'a rule made of dashes, then an indented fence' => ["- - -\n  ```\n  npm run build", true],
    'a closing fence that is not indented starts another' => ["- ```\n  npm run build\n```", true],
    'a closing fence indented less than the content starts another' => ["10. ```\n    npm run build\n   ```", true],
    'an empty item ends at a blank line' => ["-\n\n  ```\n  npm run build", true],
    'a number that cannot interrupt a paragraph' => ["One\n2. ```bash\n   npm run build\n   ```", true],
    'a number under a heading' => ["## One\n2. ```bash\n   npm run build\n   ```", false],
    'the item ended by text before the fence' => ["- One\n\nTwo\n\n  ```\n  npm run build", true],
]);

test('a fence in a list item works in a section, and does not reach past its end', function () {
    $page = renderedPage("+++ One\n1. ```bash\n   npm run build\n   ```\n+++\n+++ Two\n- ```\n  open\n+++\n  ```\n  After\n  ```\n\n+++ Three\n+++");

    expect(textsOf($page, 'body > details > summary'))->toBe(['One', 'Two', 'Three'])
        ->and(textsOf($page, 'details li > pre > code'))->toBe(['npm run build', 'open'])
        ->and(textsOf($page, 'body > pre > code'))->toBe(['After']);
});

test('markers are code exactly where the parser reads them as code, for every short mix of lists and fences', function () {
    $lines = ['', 'text', '## Heading', '- text', '-', '- ```', '1. ```', '2. ```', '10. ```', '- - ```', '- - -', '```', '  ```', '   ```', '    ```', '  text'];
    $wrong = [];

    foreach ($lines as $first) {
        foreach ($lines as $second) {
            foreach ($lines as $third) {
                $markdown = "{$first}\n{$second}\n{$third}\n\n+++ Title\n\n+++";
                $sections = array_filter(app(SplitCollapsibleSections::class)->handle($markdown), is_array(...));

                if (($sections === []) !== str_contains(Str::markdown($markdown), "+++ Title\n\n+++\n</code>")) {
                    $wrong[] = $markdown;
                }
            }
        }
    }

    expect($wrong)->toBe([]);
});

test('a section that has markers in code closes at the right place', function (string $marker) {
    $page = renderedPage("{$marker} A\n\n```\n{$marker}\n{$marker} B\n```\n\nStill inside\n\n{$marker}\n\nAfter");

    expect(textsOf($page, 'details > summary'))->toBe(['A'])
        ->and(textsOf($page, 'details > pre > code'))->toBe(["{$marker}\n{$marker} B"])
        ->and(textsOf($page, 'details > p'))->toBe(['Still inside'])
        ->and(textsOf($page, 'body > p'))->toBe(['After']);
})->with(['>>>', '+++']);

test('sections nest', function (string $outer, string $inner) {
    $page = renderedPage("{$outer} Outer\n\nOne\n\n{$inner} Inner\n\nTwo\n\n{$inner}\n\nThree\n\n{$outer}\n\nFour");

    expect(textsOf($page, 'body > details > summary'))->toBe(['Outer'])
        ->and(textsOf($page, 'body > details > p'))->toBe(['One', 'Three'])
        ->and(textsOf($page, 'body > details > details > summary'))->toBe(['Inner'])
        ->and(textsOf($page, 'body > details > details > p'))->toBe(['Two'])
        ->and(textsOf($page, 'body > p'))->toBe(['Four']);
})->with([
    '+++ in >>>' => ['>>>', '+++'],
    '>>> in +++' => ['+++', '>>>'],
    '>>> in itself' => ['>>>', '>>>'],
    '+++ in itself' => ['+++', '+++'],
]);

test('only proper pairs become sections, and no words are lost', function (string $markdown, array $sections, array $words) {
    $page = renderedPage($markdown);

    expect(textsOf($page, 'details > summary'))->toBe($sections);

    foreach ($words as $word) {
        expect($page->body->textContent)->toContain($word);
    }
})->with([
    'an unclosed >>>' => [">>> Alpha\n\nBravo", [], ['Alpha', 'Bravo']],
    'an unclosed +++' => ["+++ Alpha\n\nBravo", [], ['+++ Alpha', 'Bravo']],
    'a stray >>>' => ["Alpha\n\n>>>\n\nBravo", [], ['Alpha', 'Bravo']],
    'a stray +++' => ["Alpha\n\n+++\n\nBravo", [], ['Alpha', '+++', 'Bravo']],
    'closed by the other marker' => [">>> Alpha\n\nBravo\n\n+++\n\nCharlie", [], ['Alpha', 'Bravo', '+++', 'Charlie']],
    'crossed' => [">>> Alpha\n\n+++ Bravo\n\nCharlie\n\n>>>\n\nDelta\n\n+++", ['Alpha'], ['+++ Bravo', 'Charlie', 'Delta']],
    'an unclosed one in a closed one' => ["+++ Alpha\n\n>>> Bravo\n\nCharlie\n\n+++\n\nDelta", ['Alpha'], ['Bravo', 'Charlie', 'Delta']],
    'a closed one after an unclosed one' => ["+++ Alpha\n\n>>> Bravo\n\nCharlie\n\n>>>\n\nDelta", ['Bravo'], ['+++ Alpha', 'Charlie', 'Delta']],
    'no space before the title' => ["+++Alpha\n\nBravo\n\n+++", [], ['+++Alpha', 'Bravo']],
    'four characters' => ["++++ Alpha\n\nBravo\n\n++++", [], ['++++ Alpha', 'Bravo']],
    'indented markers' => [" +++ Alpha\n\nBravo\n\n +++", [], ['+++ Alpha', 'Bravo']],
]);

test('text after an unclosed marker is outside its quote', function () {
    $page = renderedPage(">>> Alpha\n\nBravo");

    expect(textsOf($page, 'body > blockquote'))->toBe(['Alpha'])
        ->and(textsOf($page, 'body > p'))->toBe(['Bravo']);
});

test('sections nest to 10 levels, and anything deeper keeps its words', function () {
    $titles = array_map(fn (int $level): string => "Level {$level}", range(1, 11));
    $markdown = '+++ '.implode("\n\n+++ ", $titles)."\n\nDeepest".str_repeat("\n\n+++", 11);

    $page = renderedPage($markdown);

    expect(textsOf($page, 'summary'))->toBe(array_slice($titles, 0, SplitCollapsibleSections::MAX_DEPTH))
        ->and($page->body->textContent)->toContain('+++ Level 11')->toContain('Deepest');
});

/**
 * Render a text in a process of its own, with the memory a web request has. In the suite's process, the limit would also
 * have to hold everything the tests before it loaded. It gives the HTML.
 *
 * @param  list<string>  $options  for the fixture
 */
function renderedInAWebRequestsMemory(string $markdown, array $options = []): string
{
    $result = Process::input($markdown)->run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/render-markdown.php'), ...$options]);

    expect($result->successful())->toBeTrue(Str::limit($result->output().$result->errorOutput(), 1_000));

    return $result->output();
}

/**
 * Some of these are too long to be formatted on a page, so they're given to the parser all the same: its own limits, and
 * the splitter's, have to hold without that rule.
 */
test('hostile text renders without an error, in the memory a web request has', function (string $markdown) {
    expect(renderedInAWebRequestsMemory($markdown, ['--any-length']))->not->toBeEmpty()
        ->not->toContain('too long to format');
})->with([
    '5,000 levels of quote' => [str_repeat('>', 5_000).' a'],
    'a very long run of asterisks' => [str_repeat('*', 50_000).'a'],
    'asterisks that could each open or close' => [str_repeat('a**b*', 20_000)],
    'thousands of open brackets' => [str_repeat('[', 20_000)],
    'thousands of sections never closed' => [str_repeat("+++ A\n\n", 20_000)],
    'thousands of strays under an open section' => [str_repeat("+++ A\n\n", 10_000).str_repeat(">>>\n\n", 10_000)],
    'thousands of sections in a row' => [str_repeat("+++ A\ntext\n+++\n", 5_000)],
    'thousands of list markers on one line' => [str_repeat('- ', 50_000).'```'],
    'thousands of fences in list items, never closed' => [str_repeat("- ```\n", 5_000)],
    'a very long indent in a list item' => ["- a\n".str_repeat(' ', 50_000).'```'],
    'thousands of nested sections' => [str_repeat("+++ A\n", 10_000).str_repeat("+++\n", 10_000)],
]);

test('the densest text that is still formatted fits in the memory a web request has', function (string $unit) {
    $markdown = str_pad('', RenderMarkdown::MAX_BYTES, $unit);

    expect(renderedInAWebRequestsMemory($markdown))->not->toBeEmpty()
        ->not->toContain('too long to format');
})->with(['[', '![', '[a](', '*a', '<', '- ', '>', '|', "a\n\n", "- [ ] a\n", "|a|\n|-|\n"]);

test('text at the limit is formatted', function () {
    $markdown = str_pad('**Bold**', RenderMarkdown::MAX_BYTES, ' word');

    expect(strlen($markdown))->toBe(51_200)
        ->and(textsOf(renderedPage($markdown), 'p > strong'))->toBe(['Bold']);
});

test('text a byte over the limit is shown as written: escaped, whole, with its line breaks, and saying why', function () {
    $start = "**Bold** <script>alert(1)</script>\n\n>>> Notes\n  indented &amp; \"quoted\"\n>>>\n";
    $markdown = str_pad($start, RenderMarkdown::MAX_BYTES + 1 - strlen('the end'), 'word ').'the end';

    $page = renderedPage($markdown);

    expect(strlen($markdown))->toBe(RenderMarkdown::MAX_BYTES + 1)
        ->and($page->querySelector('.as-written')->textContent)->toBe($markdown)
        ->and(textsOf($page, 'body > p'))->toBe(["This text is too long to format, so it's shown as it was written."])
        ->and($page->querySelectorAll('script, strong, details'))->toHaveCount(0);
});

test('the limit counts bytes, not characters', function () {
    $atTheLimit = str_repeat('é', intdiv(RenderMarkdown::MAX_BYTES, 2));

    expect(renderMarkdown($atTheLimit))->toStartWith('<p>é')
        ->and(renderMarkdown($atTheLimit.'é'))->toContain('too long to format')
        ->and(mb_strlen($atTheLimit.'é'))->toBeLessThan(RenderMarkdown::MAX_BYTES);
});

test('text too long to format never reaches the parser', function () {
    expect(renderedInAWebRequestsMemory(str_repeat('[', 500_000)))->toContain('too long to format')
        ->toContain(str_repeat('[', 500_000));
});

test('sections leave little in memory for the garbage collector', function () {
    $markdown = str_repeat("+++ A\ntext\n+++\n", 200);
    renderMarkdown($markdown);
    gc_collect_cycles();
    gc_disable();

    try {
        $before = memory_get_usage();
        renderMarkdown($markdown);
        $left = memory_get_usage() - $before;
    } finally {
        gc_enable();
    }

    // A converter for each section would leave about 12 MB.
    expect($left)->toBeLessThan(3 * 1024 * 1024);
});

test('a link address given in one section is not used in the next, or in the next text', function () {
    $renderMarkdown = app(RenderMarkdown::class);

    $html = $renderMarkdown->handle("+++ One\n[Click][1]\n\n[1]: https://example.com/page\n+++\n+++ Two\n[Click][1]\n+++")->toHtml();

    expect(substr_count($html, '<a href="https://example.com/page">Click</a>'))->toBe(1)
        ->and($html)->toContain("<summary>Two</summary>\n<p>[Click][1]</p>")
        ->and($renderMarkdown->handle('[Click][1]')->toHtml())->toBe("<p>[Click][1]</p>\n");
});

test('nothing gives nothing', function (?string $markdown) {
    expect(renderMarkdown($markdown))->toBe('');
})->with([null, '', "  \n\t\n"]);

test('the component wraps rendered Markdown in .markdown and keeps extra classes', function () {
    $html = Blade::render('<x-markdown :content="$content" class="mt-8" id="description" />', ['content' => "**Bold**\n\n<script>alert(1)</script>"]);

    $page = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
    expect(textsOf($page, 'div#description.markdown.mt-8 > p > strong'))->toBe(['Bold'])
        ->and($page->querySelectorAll('script'))->toHaveCount(0);
});

test('the component can show a text as it was written, saying why', function () {
    $html = Blade::render('<x-markdown :content="$content" as-written />', ['content' => '**Bold** <script>alert(1)</script>']);

    $page = HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR);
    expect(textsOf($page, '.markdown > .as-written'))->toBe(['**Bold** <script>alert(1)</script>'])
        ->and(textsOf($page, '.markdown > p'))->toBe(["There's too much text on this page to format it all, so this is shown as it was written."])
        ->and($page->querySelectorAll('script, strong'))->toHaveCount(0);
});

test('nothing shown as written still gives nothing', function () {
    expect(app(RenderMarkdown::class)->handle(" \n", asWritten: true)->toHtml())->toBe('');
});

test('many of the densest texts, one after another, fit in the memory a web request has', function (int $bytes, int $times) {
    expect(renderedInAWebRequestsMemory(str_repeat('[', $bytes), ["--times={$times}"]))->not->toBeEmpty()
        ->not->toContain('too long to format');
})->with([
    'as long as is formatted' => [RenderMarkdown::MAX_BYTES, 50],
    'just too short to be freed at once' => [10 * 1024, 50],
]);

test('a full page of the longest comments that are formatted fits in the memory a web request has', function (string $text) {
    $result = Process::run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/render-comments.php'), DB::connection()->getDatabaseName(), $text]);

    expect($result->successful())->toBeTrue(Str::limit($result->output().$result->errorOutput(), 1_000))
        ->and($result->output())->toBe('10 formatted, 40 as written');
})->with(['of the densest text' => 'brackets', 'of different words' => 'words']);

test('a full page of comments made of ids fits in the memory a web request has, with 500 links in each formatted one', function () {
    $result = Process::run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/render-comments.php'), DB::connection()->getDatabaseName(), 'ids']);

    expect($result->successful())->toBeTrue(Str::limit($result->output().$result->errorOutput(), 1_000))
        ->and($result->output())->toBe('10 formatted, 40 as written, '.(10 * LinkIssueIdentifiers::MAX_LINKS).' issue links');
});

test('a page of many short comments made of ids fits in the memory a web request has, with 5,000 links in all', function (array $arguments, string $shown) {
    $result = Process::run([PHP_BINARY, '-d', 'memory_limit=128M', base_path('tests/Fixtures/render-comments.php'), DB::connection()->getDatabaseName(), 'short-ids', ...$arguments]);

    expect($result->successful())->toBeTrue(Str::limit($result->output().$result->errorOutput(), 1_000))
        ->and($result->output())->toBe($shown);
})->with([
    'the comments' => [[], '50 formatted, 0 as written, 5000 issue links'],
    // The description is formatted too, with its own 500.
    'the whole issue page' => [['page'], '51 formatted, 0 as written, 5500 issue links'],
]);

test('the sample shows both kinds of section', function () {
    $page = renderedPage(file_get_contents(base_path('tests/Fixtures/sample.md')));

    expect(textsOf($page, 'body > details > summary'))->toBe(['Agent notes', 'Agent notes (from a capture)']);
});

/**
 * An issue with the next number of its project, which is made when it's the first.
 *
 * @param  array<string, mixed>  $attributes
 */
function mentionable(string $key = 'HUB', array $attributes = [], IssueStatus $status = IssueStatus::Todo): Issue
{
    $project = Project::query()->where('key', $key)->first() ?? Project::factory()->create(['key' => $key]);

    return Issue::factory()->inProject($project)->withStatus($status)->create(['title' => 'Paint the gate', ...$attributes]);
}

/**
 * The text of each link to an issue.
 *
 * @return list<string>
 */
function issueLinks(?string $markdown): array
{
    return textsOf(renderedPage($markdown), 'a[href*="/issues/"][title]');
}

function queriesMade(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

describe('issue ids', function () {
    test('an id links to its issue, with its title and status, in this project and another', function () {
        mentionable();
        mentionable('SHED', ['title' => 'Oil the hinge'], IssueStatus::Done);

        $page = renderedPage('See HUB-1 and SHED-1.');
        [$first, $second] = iterator_to_array($page->querySelectorAll('a'), false);

        expect($first->getAttribute('href'))->toBe(route('issues.show', 'HUB-1'))
            ->and($first->getAttribute('title'))->toBe('Paint the gate (Todo)')
            ->and($first->hasAttribute('wire:navigate'))->toBeTrue()
            ->and($first->textContent)->toBe('HUB-1')
            ->and($second->getAttribute('href'))->toBe(route('issues.show', 'SHED-1'))
            ->and($second->getAttribute('title'))->toBe('Oil the hinge (Done)')
            ->and(trim($page->body->textContent))->toBe('See HUB-1 and SHED-1.');
    });

    test('an id links wherever there is text, whatever punctuation is around it', function (string $markdown, array $links = ['HUB-1']) {
        mentionable();
        mentionable();
        mentionable();

        $page = renderedPage($markdown);

        expect(textsOf($page, 'a'))->toBe($links)
            ->and(textsOf($page, 'a[href="'.route('issues.show', 'HUB-1').'"]'))->not->toBeEmpty();
    })->with([
        'a heading' => ['## Fix HUB-1'],
        'a list' => ["- one\n- HUB-1"],
        'a task' => ['- [ ] HUB-1'],
        'a quote' => ['> HUB-1'],
        'a table cell' => ["| a |\n|---|\n| HUB-1 |"],
        'bold' => ['**HUB-1**'],
        'italics' => ['_HUB-1_'],
        'bold with underscores' => ['__HUB-1__'],
        'struck through' => ['~~HUB-1~~'],
        'a section' => ["+++ Notes\n\nHUB-1\n\n+++"],
        'brackets' => ['(HUB-1)'],
        'square brackets' => ['[HUB-1]'],
        'a full stop' => ['It is HUB-1.'],
        'a full stop before another sentence' => ['See HUB-1. Then go.'],
        'an ellipsis' => ['...HUB-1...'],
        'a possessive' => ["HUB-1's gate"],
        'quotes' => ['"HUB-1"'],
        'a colon' => ['HUB-1:fixed'],
        'a line break' => ["one\nHUB-1\ntwo"],
        'a list of them' => ['HUB-1, HUB-2', ['HUB-1', 'HUB-2']],
        'a range' => ['HUB-1–HUB-3', ['HUB-1', 'HUB-3']],
        'an em dash' => ['HUB-1—done'],
        'a stray asterisk' => ['* * HUB-1*'],
        'a stray underscore before a space' => ['HUB-1 _ and _ HUB-2', ['HUB-1', 'HUB-2']],
        'an escaped dash' => ['HUB\-1'],
        'stray delimiters and brackets around' => ['[ *HUB-1* ![ HUB-2', ['HUB-1', 'HUB-2']],
    ]);

    test('an id is left alone in code, links, image descriptions and collapsible titles', function (string $markdown) {
        mentionable();

        expect(issueLinks($markdown))->toBe([]);
    })->with([
        'inline code' => ['`HUB-1`'],
        'fenced code' => ["```\nHUB-1\n```"],
        'indented code' => ['    HUB-1'],
        'the text of a link' => ['[see HUB-1 now](https://example.com/page)'],
        'the text of a link, in italics' => ['[see *HUB-1* now](/somewhere)'],
        'a bare address' => ['https://example.com/issue/HUB-1'],
        'a bare address with the id after =' => ['https://example.com/?issue=HUB-1'],
        'an address in angle brackets' => ['<https://example.com/?issue=HUB-1>'],
        'the description of an image of Hub\'s' => ['![HUB-1](/a.png)'],
        'the description of an image from elsewhere' => ['![the HUB-1 gate](https://example.com/a.png)'],
        'a collapsible title' => ["+++ HUB-1\n\ntext\n\n+++"],
    ]);

    // Ids are looked for one text node at a time, which misses one the parser leaves split between two.
    test('the parser leaves no two pieces of text next to each other', function (string $markdown) {
        $converter = new GithubFlavoredMarkdownConverter;
        $document = (new MarkdownParser($converter->getEnvironment()))->parse($markdown);
        $split = 0;

        foreach ($document->iterator() as $node) {
            $split += $node instanceof Text && $node->next() instanceof Text ? 1 : 0;
        }

        expect($split)->toBe(0);
    })->with([
        'an escaped dash' => ['HUB\-1'],
        'unmatched delimiters' => ['* * HUB-1* _ and _ ~HUB-1 [ *HUB-1* ![ HUB-2'],
        'unmatched delimiters inside emphasis' => ['*a [ HUB\-1 _b ![ ~~~ c* and **d *e HUB-1**'],
        'delimiters used in part' => ['***HUB-1** HUB-1* ~~a [HUB-1]~~'],
        'a table cell' => ["| a |\n|---|\n| *[ HUB\-1* |"],
    ]);

    test('links and images with nothing in them do not hide the ids after them, or those in them', function () {
        mentionable();

        expect(issueLinks('[](https://example.com) HUB-1 ![](/a.png) HUB-1 [![HUB-1](/a.png) HUB-1](/b) HUB-1'))->toBe(['HUB-1', 'HUB-1', 'HUB-1']);
    });

    test('text shown as written links nothing, and looks nothing up', function () {
        mentionable();
        $queries = queriesMade(fn () => expect(app(RenderMarkdown::class)->handle('HUB-1', asWritten: true)->toHtml())->not->toContain('<a'));

        expect($queries)->toBe(0)
            ->and(queriesMade(fn () => renderMarkdown(str_pad('HUB-1', RenderMarkdown::MAX_BYTES + 1, ' word'))))->toBe(0);
    });

    // The description's ids aren't links either way, but they mustn't count towards the limit.
    test('ids in an image description take none of a text\'s links', function () {
        mentionable();

        expect(issueLinks('!['.str_repeat('HUB-1 ', LinkIssueIdentifiers::MAX_LINKS).'](/a.png) HUB-1'))->toBe(['HUB-1']);
    });

    // The real id is what gets the ids looked up, so the pattern is tried on the other.
    test('what only looks like an id of an issue stays text', function (string $markdown) {
        mentionable();

        $page = renderedPage("{$markdown}\n\nHUB-1");

        expect($page->querySelectorAll('a[title]'))->toHaveCount(1);
    })->with([
        'a missing issue' => ['HUB-2'],
        'UTF-8' => ['UTF-8'],
        'an unknown key' => ['NOPE-1'],
        'lower case' => ['hub-1'],
        'mixed case' => ['Hub-1'],
        'a leading zero' => ['HUB-01'],
        'a number past the column\'s limit' => ['HUB-2147483648'],
        'a number past PHP\'s limit' => ['HUB-99999999999999999999'],
        'a branch name' => ['feature/HUB-1-gate'],
        'a file' => ['docs/HUB-1.md'],
        'after a letter' => ['XHUB-1'],
        'after a small letter' => ['xHUB-1'],
        'after an accented letter' => ['éHUB-1'],
        'after a digit' => ['2HUB-1'],
        'after an underscore' => ['a_HUB-1'],
        'after a dash' => ['P-HUB-1'],
        'after a slash' => ['/HUB-1'],
        'after a dot that ends a word' => ['v2.HUB-1'],
        'before a letter' => ['HUB-1a'],
        'before an accented letter' => ['HUB-1é'],
        'before an underscore' => ['HUB-1_b'],
        'before a dash and a word' => ['HUB-1-gate'],
        'before a slash and a word' => ['HUB-1/2'],
        'before a dot and a word' => ['HUB-1.md'],
        'between underscores in a word' => ['snake_HUB-1_case'],
    ]);

    test('a number over the limits is never asked of the database', function () {
        mentionable();

        DB::enableQueryLog();
        renderMarkdown('HUB-1 HUB-2147483648 HUB-99999999999999999999');

        expect(json_encode(DB::getQueryLog()))->not->toContain('2147483648')->not->toContain((string) PHP_INT_MAX);
    });

    test('a title is escaped', function () {
        mentionable(attributes: ['title' => 'A "><script>alert(1)</script> & more']);

        $page = renderedPage('HUB-1');

        expectSafe($page, ['wire:navigate']);
        expect($page->querySelector('a')->getAttribute('title'))->toBe('A "><script>alert(1)</script> & more (Todo)')
            ->and($page->querySelectorAll('script'))->toHaveCount(0);
    });

    test('a finished issue has a class that strikes its id through, and an open one has none', function (IssueStatus $status) {
        mentionable(status: $status);

        expect(renderedPage('HUB-1')->querySelector('a')->getAttribute('class'))->toBe($status->isClosed() ? 'closed-issue' : null);
    })->with(IssueStatus::cases());

    test('there are two queries however many ids, projects and sections there are, and none without ids', function () {
        foreach (['HUB', 'SHED', 'YARD'] as $key) {
            for ($number = 0; $number < 20; $number++) {
                mentionable($key);
            }
        }

        $two = "HUB-1 SHED-1\n\n+++ Notes\n\nHUB-1\n\n+++";
        $fifty = implode("\n\n+++ Notes\n\nHUB-1\n\n+++\n\n", array_map(
            fn (int $number): string => 'HUB-'.(intdiv($number, 3) + 1).' SHED-'.($number % 20 + 1).' YARD-'.($number % 20 + 1),
            range(0, 16),
        ));

        expect(queriesMade(fn () => renderMarkdown($two)))->toBe(2)
            ->and(queriesMade(fn () => renderMarkdown($fifty)))->toBe(2)
            ->and(count(issueLinks($fifty)))->toBeGreaterThan(50)
            ->and(queriesMade(fn () => renderMarkdown('No ids here, only words-and dashes.')))->toBe(0)
            ->and(queriesMade(fn () => renderMarkdown('NOPE-1')))->toBe(1);
    });

    test('a text links 500 ids at most, counting across its sections', function () {
        mentionable();

        $page = renderedPage(str_repeat('HUB-1 ', 300)."\n\n+++ Notes\n\n".str_repeat('HUB-1 ', 199)."**HUB-1** HUB-1\n\n+++\n\nHUB-1");

        expect($page->querySelectorAll('a'))->toHaveCount(LinkIssueIdentifiers::MAX_LINKS)
            ->and(textsOf($page, 'details strong > a'))->toBe(['HUB-1'])
            ->and(substr_count($page->body->textContent, 'HUB-1'))->toBe(502);
    });

    test('a text with more different ids than a query has bindings is looked up', function () {
        mentionable();
        $text = implode(' ', array_map(fn (int $number): string => "HUB-{$number}", range(1, 70_000)));

        expect(array_keys(app(FindMentionedIssues::class)->handle([$text])))->toBe(['HUB-1']);
    });

    test('an issue found has only what a link needs, and its project', function () {
        mentionable(attributes: ['description' => 'Long.']);

        $issue = app(FindMentionedIssues::class)->handle(['HUB-1'])['HUB-1'];

        expect(array_keys($issue->getAttributes()))->toBe(['id', 'project_id', 'number', 'title', 'status'])
            ->and(queriesMade(fn () => $issue->identifier()))->toBe(0);
    });
});
