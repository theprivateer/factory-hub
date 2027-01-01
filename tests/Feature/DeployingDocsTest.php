<?php

test('the deploying guide names every setting in .env.example', function () {
    // Commented ones too.
    preg_match_all('/^(?:#\s*)?([A-Z][A-Z0-9_]*)=/m', (string) file_get_contents(base_path('.env.example')), $matches);
    $guide = (string) file_get_contents(base_path('docs/deploying.md'));

    $missing = array_values(array_filter(
        $matches[1],
        fn (string $name): bool => preg_match("/(?<![A-Z0-9_]){$name}(?![A-Z0-9_])/", $guide) !== 1,
    ));

    expect($matches[1])->toContain('APP_KEY', 'APP_MAINTENANCE_STORE', 'HUB_HEARTBEAT_URL')
        ->and($missing)->toBe([]);
});
