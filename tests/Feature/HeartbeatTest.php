<?php

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;

const HEARTBEAT_TEST_URL = 'https://monitor.example.com/heartbeat/made-up';

beforeEach(function () {
    $this->pings = [];

    // So that no ping leaves the tests.
    $handler = HandlerStack::create(new MockHandler([new Response]));
    $handler->push(Middleware::history($this->pings));
    app()->instance(ClientInterface::class, new Client(['handler' => $handler]));
});

/**
 * Every task routes/console.php schedules with this heartbeat address.
 *
 * @return list<Event>
 */
function scheduleWithHeartbeatAt(?string $url): array
{
    // With a backup disk, so that the heartbeat has every other task to come after.
    config(['hub.heartbeat_url' => $url, 'backup.backup.destination.disks' => ['backups_test']]);

    app()->instance(Schedule::class, $schedule = new Schedule);
    ScheduleFacade::clearResolvedInstance(Schedule::class);

    require base_path('routes/console.php');

    return $schedule->events();
}

/**
 * @param  list<Event>  $events
 */
function heartbeatIn(array $events): ?Event
{
    return collect($events)->first(fn (Event $event): bool => $event->description === 'heartbeat');
}

test('the heartbeat\'s address comes from HUB_HEARTBEAT_URL', function () {
    expect(configFileWith('hub.php', ['HUB_HEARTBEAT_URL' => HEARTBEAT_TEST_URL])['heartbeat_url'])->toBe(HEARTBEAT_TEST_URL);
});

test('with no address, no heartbeat is scheduled', function (?string $url) {
    expect(heartbeatIn(scheduleWithHeartbeatAt($url)))->toBeNull();
})->with(['unset' => [null], 'empty' => ['']]);

test('with an address, the heartbeat runs every minute, after the other tasks, and pings it', function () {
    $events = scheduleWithHeartbeatAt(HEARTBEAT_TEST_URL);
    $heartbeat = heartbeatIn($events);

    expect($heartbeat)->not->toBeNull()
        ->and($heartbeat->expression)->toBe('* * * * *')
        ->and(collect($events)->last())->toBe($heartbeat);

    $heartbeat->run(app());

    expect($this->pings)->toHaveCount(1)
        ->and((string) $this->pings[0]['request']->getUri())->toBe(HEARTBEAT_TEST_URL);
});

test('the heartbeat does not ping when the database does not answer', function () {
    $heartbeat = heartbeatIn(scheduleWithHeartbeatAt(HEARTBEAT_TEST_URL));

    DB::connection()->beforeExecuting(function (string $query): void {
        if ($query === 'select 1') {
            throw new RuntimeException('The database is away.');
        }
    });

    expect(fn () => $heartbeat->run(app()))->toThrow('The database is away.')
        ->and($this->pings)->toBe([]);
});
