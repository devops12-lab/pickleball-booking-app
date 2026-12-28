<?php

namespace App\Console\Commands;

use App\Models\OpenPlaySession;
use App\Services\OpenPlay\Registrations;
use Illuminate\Console\Command;
use Throwable;

/**
 * Waitlist offers nobody answered and spots nobody paid for in time go to the
 * next player in line.
 */
class ReleaseLapsedSpotsCommand extends Command
{
    protected $signature = 'open-play:release-spots';

    protected $description = 'Give unanswered and unpaid open play spots to the next player waiting';

    public function handle(Registrations $registrations): int
    {
        $sessions = OpenPlaySession::query()->whereKey($registrations->sessionsWithLapses())->get();

        foreach ($sessions as $session) {
            try {
                $registrations->releaseLapsed($session);
            } catch (Throwable $e) {
                // One broken session must not hold up the others.
                report($e);
            }
        }

        $this->info("Checked {$sessions->count()} session(s).");

        return self::SUCCESS;
    }
}
