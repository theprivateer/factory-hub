<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\ParallelTesting;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    /**
     * The lock on the test database, held from the first test until the process ends.
     *
     * @var resource|null
     */
    private static $databaseLock = null;

    /**
     * Before RefreshDatabase can empty anything: check that this is a database made for tests, and wait for any other
     * run that's using it.
     */
    protected function refreshApplication()
    {
        parent::refreshApplication();

        $database = (string) DB::connection()->getDatabaseName();

        self::ensureTestDatabase(DB::connection()->getDriverName(), $database);
        self::lockTestDatabase($database);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // No test may ask anything of a real service through Laravel's client: a request with no fake fails.
        Http::preventStrayRequests();

        $this->ensurePassportKeys();
    }

    /**
     * The tests empty their database, so refuse any but their own on Postgres. A cached config, an exported DB_DATABASE
     * or a DB_URL would otherwise point them at the development database, or at another on the server.
     */
    public static function ensureTestDatabase(string $driver, string $database): void
    {
        if ($driver !== 'pgsql' || preg_match('/\Afactory_hub_testing(_test_\d+)?\z/', $database) !== 1) {
            throw new RuntimeException("The tests empty their database, so they only run on a Postgres database named factory_hub_testing, not on the {$driver} database \"{$database}\". Check for a cached config (php artisan config:clear) and for DB_* variables in the environment.");
        }
    }

    /**
     * Two runs on one database would drop each other's tables, so the second waits. Child processes don't inherit the
     * handle (`e`), so one that outlives its run doesn't hold the lock.
     */
    private static function lockTestDatabase(string $database): void
    {
        if (self::$databaseLock !== null) {
            return;
        }

        $name = implode('-', array_filter(['factory-hub-tests', $database, (string) ParallelTesting::token()]));
        $handle = fopen(sys_get_temp_dir()."/{$name}.lock", 'ce');

        if ($handle === false) {
            throw new RuntimeException("Couldn't open the lock file for the test database.");
        }

        if (! flock($handle, LOCK_EX | LOCK_NB)) {
            fwrite(STDERR, "Waiting for another test run on {$database} to finish.".PHP_EOL);
            flock($handle, LOCK_EX);
        }

        self::$databaseLock = $handle;
    }

    /**
     * Passport signs tokens with a key pair that's never committed, so a fresh checkout has none: make them once.
     */
    protected function ensurePassportKeys(): void
    {
        if (! file_exists(storage_path('oauth-private.key'))) {
            Artisan::call('passport:keys', ['--no-interaction' => true]);
        }
    }
}
