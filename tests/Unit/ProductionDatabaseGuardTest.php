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

test('the composer autoload step is recognised', function (array $argv, bool $expected): void {
    expect(ProductionDatabaseGuard::isComposerAutoloadStep($argv))->toBe($expected);
})->with([
    'composer dump-autoload' => [['artisan', 'package:discover', '--ansi'], true],
    'migrate' => [['artisan', 'migrate', '--force'], false],
    'no arguments' => [[], false],
    'other artisan command' => [['artisan', 'optimize'], false],
]);

test('local and testing environments accept SQLite', function (string $environment): void {
    ProductionDatabaseGuard::assertSafe($environment, 'sqlite');

    expect(true)->toBeTrue();
})->with(['local', 'testing', 'staging']);
