<?php

use Dom\Element;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportTesting\Testable;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Keep files on the R2 disk, with made-up settings. Signing a URL needs no network; give a handler to answer requests.
 */
function useR2Disk(?callable $handler = null): void
{
    config([
        'filesystems.files.disk' => 'files_r2',
        'filesystems.disks.files_r2.key' => 'test-key',
        'filesystems.disks.files_r2.secret' => 'test-secret',
        'filesystems.disks.files_r2.bucket' => 'test-bucket',
        'filesystems.disks.files_r2.endpoint' => 'https://example.r2.cloudflarestorage.com',
        'filesystems.disks.files_r2.handler' => $handler ?? fn () => throw new RuntimeException('A test made a request to R2.'),
    ]);
    Storage::forgetDisk('files_r2');
}

/**
 * The titles in a page's list, in order.
 *
 * @return list<string>
 */
function listedTitles(Testable|string $page): array
{
    $html = $page instanceof Testable ? $page->html() : $page;
    $document = HTMLDocument::createFromString($html, LIBXML_NOERROR);

    return array_map(
        fn (Element $link): string => trim($link->textContent),
        iterator_to_array($document->querySelectorAll('[data-flux-row] a'), false),
    );
}

/**
 * A page as a browser would read it.
 */
function issueDocument(Testable|string $page): HTMLDocument
{
    return HTMLDocument::createFromString('<!DOCTYPE html>'.($page instanceof Testable ? $page->html() : $page), LIBXML_NOERROR);
}

/**
 * The text of each element a selector matches, with its white space tidied.
 *
 * @return list<string>
 */
function shownTexts(Testable|string $page, string $selector): array
{
    return array_map(
        fn (Element $element): string => trim(preg_replace('/\s+/', ' ', $element->textContent)),
        iterator_to_array(issueDocument($page)->querySelectorAll($selector), false),
    );
}

/**
 * Expect a component to have asked for a toast with this text.
 */
function expectToast(Testable $page, string $text): void
{
    $page->assertDispatched('toast-show', fn (string $name, array $params): bool => $params['slots']['text'] === $text);
}

/**
 * The error messages, by field, that an action refuses with.
 *
 * @return array<string, list<string>>
 */
function refusal(Closure $attempt): array
{
    try {
        $attempt();
    } catch (ValidationException $exception) {
        return $exception->errors();
    }

    return [];
}
