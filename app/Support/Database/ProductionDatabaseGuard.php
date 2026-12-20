<?php

namespace App\Support\Database;

use RuntimeException;

/**
 * Stops a production boot on SQLite.
 *
 * SQLite is only for local development and tests. A production deployment
 * must use a server database (MySQL) so concurrent requests do not lock the
 * single SQLite file and so the database lives outside the release container.
 */
final class ProductionDatabaseGuard
{
    private const SERVER_DRIVERS = ['mysql', 'mariadb', 'pgsql', 'sqlsrv'];

    /**
     * @throws RuntimeException when production is configured with SQLite
     */
    public static function assertSafe(string $environment, ?string $driver): void
    {
        if ($environment !== 'production') {
            return;
        }

        if ($driver !== null && in_array($driver, self::SERVER_DRIVERS, true)) {
            return;
        }

        throw new RuntimeException(
            'Production must not run on SQLite. Set DB_CONNECTION=mysql and the DB_HOST, DB_PORT, DB_DATABASE, DB_USERNAME and DB_PASSWORD values.'
        );
    }
}
