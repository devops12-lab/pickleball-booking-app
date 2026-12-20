<?php

use App\Support\Database\ProductionDatabaseGuard;

test('production accepts MySQL', function (): void {
    ProductionDatabaseGuard::assertSafe('production', 'mysql');

    expect(true)->toBeTrue();
});

test('production accepts the other server drivers', function (string $driver): void {
    ProductionDatabaseGuard::assertSafe('production', $driver);

    expect(true)->toBeTrue();
})->with(['mariadb', 'pgsql', 'sqlsrv']);

test('production rejects SQLite', function (): void {
    ProductionDatabaseGuard::assertSafe('production', 'sqlite');
})->throws(RuntimeException::class, 'Production must not run on SQLite');

test('production rejects a missing or unknown driver', function (?string $driver): void {
    ProductionDatabaseGuard::assertSafe('production', $driver);
})->with([null, ''])->throws(RuntimeException::class, 'Production must not run on SQLite');

test('local and testing environments accept SQLite', function (string $environment): void {
    ProductionDatabaseGuard::assertSafe($environment, 'sqlite');

    expect(true)->toBeTrue();
})->with(['local', 'testing', 'staging']);
