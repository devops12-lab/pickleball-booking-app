<?php

namespace App\Support\OpenPlay;

use Closure;
use Illuminate\Support\Facades\DB;
use Throwable;

trait RetriesTransactions
{
    /**
     * Run a database transaction and retry with a short backoff when SQLite
     * reports a transient lock or file-open error (common on Windows).
     *
     * Retries happen only at the outermost level so nested work is rolled back
     * and replayed as one unit.
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    protected function transaction(Closure $callback, int $attempts = 15): mixed
    {
        if (DB::transactionLevel() > 0) {
            return DB::transaction($callback);
        }

        for ($attempt = 1; ; $attempt++) {
            try {
                return DB::transaction($callback);
            } catch (Throwable $e) {
                if ($attempt >= $attempts || ! $this->isRetryableDatabaseError($e)) {
                    throw $e;
                }

                $delayMs = min(50 * (2 ** ($attempt - 1)), 500) + random_int(0, 100);

                usleep($delayMs * 1000);
            }
        }
    }

    private function isRetryableDatabaseError(Throwable $e): bool
    {
        $message = $e->getMessage();

        return str_contains($message, 'unable to open database file')
            || str_contains($message, 'database is locked')
            || str_contains($message, 'database table is locked');
    }
}
