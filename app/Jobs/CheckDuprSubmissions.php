<?php

namespace App\Jobs;

use App\Services\OpenPlay\DuprService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class CheckDuprSubmissions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct()
    {
        $this->queue = 'dupr';
    }

    public function handle(DuprService $service): void
    {
        if (! config('dupr.enabled', false)) {
            return;
        }

        $updated = $service->checkPendingSubmissions();

        if ($updated > 0) {
            Log::info("CheckDuprSubmissions: {$updated} submission(s) updated.");
        }
    }
}
