<?php

use App\Models\Issue;

$longTitle = 'A very long title that keeps going well past where the branch name must stop';
$longWord = str_repeat('abcdefghij', 5);

test('a branch name is made from the key, the number and the title, as Linear makes it', function (string $key, int $number, string $title, string $branchName) {
    expect(Issue::branchNameFor($key, $number, $title))->toBe($branchName)
        ->and(strlen($branchName))->toBeLessThanOrEqual(Issue::BRANCH_NAME_MAX);
})->with([
    'quotes and apostrophes are dropped' => ['HUB', 12, 'Fix the sign-in page\'s “Send link” button', 'feature/hub-12-fix-the-sign-in-pages-send-link-button'],
    'slashes are dropped, not made dashes' => ['HUB', 12, 'Show yes/no on bug/feature forms', 'feature/hub-12-show-yesno-on-bugfeature-forms'],
    'dots are dropped' => ['HUB', 12, 'Upgrade the widget to 2.4 on example.com', 'feature/hub-12-upgrade-the-widget-to-24-on-examplecom'],
    'underscores stay' => ['HUB', 12, 'save_widget_items: add several in one call', 'feature/hub-12-save_widget_items-add-several-in-one-call'],
    'symbols, arrows and brackets are dropped' => ['HUB', 12, 'Search: the ⌘K palette → results (draft)', 'feature/hub-12-search-the-k-palette-results-draft'],
    'a question mark at the end leaves no dash' => ['HUB', 12, 'Why does it fail?', 'feature/hub-12-why-does-it-fail'],
    'runs of spaces and dashes become one dash' => ['HUB', 12, 'Tidy  up -- the   list', 'feature/hub-12-tidy-up-the-list'],
    'accented letters become plain ones' => ['HUB', 12, 'Café menu for Zoë', 'feature/hub-12-cafe-menu-for-zoe'],
    'a title with nothing usable becomes issue' => ['HUB', 12, '?!', 'feature/hub-12-issue'],
    'a long title is cut between words' => ['HUB', 12, $longTitle, 'feature/hub-12-a-very-long-title-that-keeps-going-well-past'],
    'a longer prefix leaves less of the title' => ['ABCDE', 1234, $longTitle, 'feature/abcde-1234-a-very-long-title-that-keeps-going-well'],
    'a shorter prefix leaves more of it' => ['AB', 1, $longTitle, 'feature/ab-1-a-very-long-title-that-keeps-going-well-past'],
    'a name of exactly 60 is kept whole' => ['HUB', 12, 'One two three four five six seven eight tenth more', 'feature/hub-12-one-two-three-four-five-six-seven-eight-tenth'],
    'a first word that does not fit is cut at 60' => ['HUB', 12, $longWord, 'feature/hub-12-'.substr($longWord, 0, 45)],
]);

test('the cut cases are the lengths they should be', function () use ($longTitle, $longWord) {
    expect(strlen(Issue::branchNameFor('HUB', 12, $longTitle)))->toBe(59)
        ->and(strlen(Issue::branchNameFor('ABCDE', 1234, $longTitle)))->toBe(58)
        ->and(strlen(Issue::branchNameFor('AB', 1, $longTitle)))->toBe(57)
        ->and(strlen(Issue::branchNameFor('HUB', 12, 'One two three four five six seven eight tenth more')))->toBe(60)
        ->and(strlen(Issue::branchNameFor('HUB', 12, $longWord)))->toBe(60);
});

test('every branch name matches the factory\'s rule and is at most 60 characters', function () {
    for ($i = 0; $i < 50; $i++) {
        $key = fake()->regexify('[A-Z][A-Z0-9]{1,4}');
        $name = Issue::branchNameFor($key, fake()->numberBetween(1, 99999), fake()->sentence(fake()->numberBetween(1, 20)));

        expect($name)->toMatch('/^feature\/[a-z0-9]+-[0-9]+-[a-z0-9_-]+$/')
            ->and(strlen($name))->toBeLessThanOrEqual(Issue::BRANCH_NAME_MAX);
    }
});
