<?php

use Tests\TestCase;

test('the tests refuse a database that is not a Postgres one named for testing', function (string $driver, string $database) {
    expect(fn () => TestCase::ensureTestDatabase($driver, $database))
        ->toThrow(RuntimeException::class, 'only run on a Postgres database');
})->with([
    'the development database' => ['pgsql', 'factory_hub'],
    'another app' => ['pgsql', 'caitlin'],
    'testing in the middle of the name' => ['pgsql', 'factory_hub_testing_copy'],
    'a newline after the name' => ['pgsql', "factory_hub_testing\n"],
    'no name' => ['pgsql', ''],
    'SQLite' => ['sqlite', ':memory:'],
    'another driver' => ['mysql', 'factory_hub_testing'],
]);

test('the tests run on a database named for testing, or one of a parallel run', function (string $database) {
    TestCase::ensureTestDatabase('pgsql', $database);

    expect(true)->toBeTrue();
})->with(['factory_hub_testing', 'factory_hub_testing_test_3']);
