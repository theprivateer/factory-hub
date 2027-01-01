<?php

use App\Models\Project;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\Artisan;

function deployingGuide(): string
{
    return (string) file_get_contents(base_path('docs/deploying.md'));
}

test('the deploying guide names every setting in .env.example', function () {
    // Commented ones too.
    preg_match_all('/^(?:#\s*)?([A-Z][A-Z0-9_]*)=/m', (string) file_get_contents(base_path('.env.example')), $matches);
    $guide = deployingGuide();

    $missing = array_values(array_filter(
        $matches[1],
        fn (string $name): bool => preg_match("/(?<![A-Z0-9_]){$name}(?![A-Z0-9_])/", $guide) !== 1,
    ));

    expect($matches[1])->toContain('APP_KEY', 'APP_MAINTENANCE_STORE', 'HUB_HEARTBEAT_URL')
        ->and($missing)->toBe([]);
});

// A shell that stops on errors carries on past a command that fails on the left of `&&`.
test('the deploy script joins no commands, so that a failed one stops the deploy', function () {
    preg_match('/^```bash\n(\$CREATE_RELEASE\(\).*?)^```$/ms', deployingGuide(), $matches);

    expect($matches[1] ?? '')->toContain("\nnpm ci\nnpm run build\n")
        ->not->toContain('&&');
});

test('the command for the test project makes it, and only once', function () {
    expect(preg_match("/tinker --execute '([^']*CreateProject[^']*)'/", deployingGuide(), $matches))->toBe(1);

    expect(Artisan::call('tinker', ['--execute' => $matches[1]]))->toBe(0)
        ->and(Artisan::output())->toContain('CHECK')
        ->and(Project::query()->where('key', 'CHECK')->sole()->name)->toBe('Deployment check');

    expect(Artisan::call('tinker', ['--execute' => $matches[1]]))->toBe(1)
        ->and(Artisan::output())->toContain('The key has already been taken')
        ->and(Project::query()->where('key', 'CHECK')->count())->toBe(1);
});

test('the guide\'s way of writing a value with a single quote reads back as the value', function () {
    expect(preg_match('/So `([^`]+)` is written `([^`]+)`\./', deployingGuide(), $matches))->toBe(1);
    [, $value, $written] = $matches;

    expect($value)->toContain("'")
        ->and(Dotenv::parse("A_SECRET={$written}")['A_SECRET'])->toBe($value);
});
