<?php

use App\Actions\GitHub\ClearOldDeliveries;
use App\Models\GitHubDelivery;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

beforeEach(function () {
    $this->travelTo('2026-03-01 09:00:00');
});

function scheduledTask(string $name): Event
{
    return collect(app(Schedule::class)->events())->sole(fn (Event $event): bool => $event->description === $name);
}

test('a delivery is deleted 30 days after it came, handled or not, and a newer one is kept', function () {
    GitHubDelivery::factory()->create(['created_at' => now()->subDays(30)]);
    GitHubDelivery::factory()->handled()->create(['created_at' => now()->subDays(30)]);
    $kept = [
        GitHubDelivery::factory()->create(['created_at' => now()->subDays(30)->addSecond()])->id,
        GitHubDelivery::factory()->handled()->create(['created_at' => now()->subDays(30)->addSecond()])->id,
    ];

    app(ClearOldDeliveries::class)->handle();

    expect(GitHubDelivery::query()->pluck('id')->all())->toEqualCanonicalizing($kept);
});

test('the clearing is scheduled once a day', function () {
    $old = GitHubDelivery::factory()->create(['created_at' => now()->subDays(31)]);
    $task = scheduledTask('clear-old-github-deliveries');

    $task->run(app());

    expect($task->expression)->toBe('30 3 * * *')
        ->and($old->fresh())->toBeNull();
});

// Not run here: a scheduled command is a process of its own, which wouldn't use the test database.
test('failed jobs are pruned once a day, at the same age', function () {
    $task = scheduledTask('prune-failed-jobs');

    expect($task->expression)->toBe('45 3 * * *')
        ->and($task->command)->toContain('queue:prune-failed')
        ->and(preg_match("/--hours='?720'?$/", (string) $task->command))->toBe(1);
});
