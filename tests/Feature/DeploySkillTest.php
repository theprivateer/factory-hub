<?php

use Illuminate\Support\Facades\Process;

/**
 * The repository is public, so the real server's values stay in a file git ignores, and the skill only shows made-up
 * ones. The failure messages don't repeat what was found, as test output gets copied about.
 */
function isIgnoredByGit(string $path): bool
{
    $exitCode = Process::path(base_path())->run(['git', 'check-ignore', '--no-index', '-q', $path])->exitCode();

    expect($exitCode)->toBeIn([0, 1]);

    return $exitCode === 0;
}

test('only the deploy skill is tracked, and the file of real values is not', function () {
    expect(isIgnoredByGit('.claude/skills/deploy-website/SKILL.md'))->toBeFalse()
        ->and(isIgnoredByGit('.claude/deploy-website.local'))->toBeTrue()
        ->and(isIgnoredByGit('.claude/skills/livewire-development/SKILL.md'))->toBeTrue();
});

test('the deploy skill names no real server', function () {
    $skill = (string) file_get_contents(base_path('.claude/skills/deploy-website/SKILL.md'));

    preg_match_all('/(?<![\d.])(?:\d{1,3}\.){3}\d{1,3}(?!\d)/', $skill, $addresses);
    preg_match_all('/(?<![a-z0-9.-])(?:[a-z0-9-]+\.)+(?:com|net|org|au|nz|uk|us|io|dev|app|co|me|ai|sh|info|cloud|xyz|test)(?![a-z0-9-]|\.[a-z0-9])/i', $skill, $hosts);
    preg_match_all('/\d{6,}/', $skill, $numbers);

    $realAddresses = array_filter($addresses[0], fn (string $address): bool => ! str_starts_with($address, '203.0.113.'));
    $realHosts = array_filter($hosts[0], fn (string $host): bool => preg_match('/^(?:[a-z0-9-]+\.)*example\.com$/i', $host) !== 1);
    $realNumbers = array_filter($numbers[0], fn (string $number): bool => $number !== '1234567');

    expect($realAddresses === [])->toBeTrue('The skill has an IP address outside 203.0.113.0/24.')
        ->and($realHosts === [])->toBeTrue('The skill has a host that is not under example.com.')
        ->and($realNumbers === [])->toBeTrue('The skill has a long number other than 1234567, such as a real Forge id.')
        ->and(preg_match('#/(?:Users|home)/#', $skill) === 0)->toBeTrue('The skill has a path from a real computer.');
});
