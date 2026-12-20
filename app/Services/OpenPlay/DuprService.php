<?php

namespace App\Services\OpenPlay;

use App\Models\OpenPlayDuprSubmission;
use App\Models\OpenPlayMatch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Handles DUPR (Dynamic Universal Pickleball Rating) eligibility checks
 * and match result submissions.
 */
class DuprService
{
    /**
     * Check if a match is eligible for DUPR submission.
     */
    public function isEligible(OpenPlayMatch $match): bool
    {
        if (! config('dupr.enabled', false)) {
            return false;
        }

        $session = $match->session;

        if (! $session->dupr_enabled) {
            return false;
        }

        // Must be a completed match with a winner
        if ($match->status->value !== 'completed' || $match->winner_side === null) {
            return false;
        }

        // Must be an eligible format
        $playMode = $session->play_mode ?? 'doubles';
        if (! in_array($playMode, config('dupr.eligible_formats', []), true)) {
            return false;
        }

        // All players must have DUPR IDs
        $allIds = array_merge($match->team_a ?? [], $match->team_b ?? []);
        $participants = $session->participants()
            ->whereIn('id', $allIds)
            ->with('user.playerProfile')
            ->get();

        foreach ($participants as $participant) {
            $duprId = $participant->user?->playerProfile?->dupr_id;
            if (! filled($duprId)) {
                return false;
            }
        }

        // Must not be already submitted
        return ! OpenPlayDuprSubmission::query()
            ->where('open_play_match_id', $match->id)
            ->whereNotIn('status', ['failed'])
            ->exists();
    }

    /**
     * Build the DUPR API payload for a match.
     *
     * @return array<string, mixed>
     */
    public function buildPayload(OpenPlayMatch $match): array
    {
        $session = $match->session;
        $session->loadMissing('participants.user.playerProfile');

        $participants = $session->participants->keyBy('id');

        $teamA = collect($match->team_a ?? [])
            ->map(fn ($id) => $this->playerPayload($participants->get((int) $id)))
            ->filter()
            ->values()
            ->all();

        $teamB = collect($match->team_b ?? [])
            ->map(fn ($id) => $this->playerPayload($participants->get((int) $id)))
            ->filter()
            ->values()
            ->all();

        return [
            'match_type' => $session->play_mode ?? 'doubles',
            'match_source' => 'courtflex',
            'event_name' => $session->title,
            'played_at' => $match->ended_at?->toIso8601String(),
            'team_1' => $teamA,
            'team_2' => $teamB,
            'score' => $match->score,
            'winner' => $match->winner_side === 0 ? 1 : 2,
        ];
    }

    /**
     * Submit a match result to DUPR.
     */
    public function submit(OpenPlayMatch $match): OpenPlayDuprSubmission
    {
        $apiKey = config('dupr.api_key');
        $apiUrl = config('dupr.api_url');

        if (empty($apiKey) || empty($apiUrl)) {
            throw new \RuntimeException('DUPR integration is not configured. Set DUPR_API_KEY and DUPR_API_URL.');
        }

        $submission = OpenPlayDuprSubmission::query()->updateOrCreate(
            ['open_play_match_id' => $match->id],
            [
                'game_match_id' => $match->match_id,
                'status' => 'queued',
                'payload' => $this->buildPayload($match),
            ],
        );

        try {
            $submission->status = 'submitting';
            $submission->attempts = $submission->attempts + 1;
            $submission->save();

            $response = Http::withToken($apiKey)
                ->timeout(30)
                ->post($apiUrl.'/matches', $submission->payload);

            if ($response->successful()) {
                $body = $response->json();
                $submission->status = 'submitted';
                $submission->dupr_match_id = $body['match_id'] ?? null;
                $submission->response = $body;
                $submission->submitted_at = now();
            } else {
                $submission->status = 'failed';
                $submission->last_error = $response->body();
                $submission->response = $response->json();
            }
        } catch (\Throwable $e) {
            $submission->status = 'failed';
            $submission->last_error = $e->getMessage();

            Log::warning('DuprService: Submission failed', [
                'match_id' => $match->id,
                'error' => $e->getMessage(),
            ]);
        }

        $submission->save();

        return $submission;
    }

    /**
     * Check the status of pending DUPR submissions.
     */
    public function checkPendingSubmissions(): int
    {
        $pending = OpenPlayDuprSubmission::query()
            ->where('status', 'submitted')
            ->whereNotNull('dupr_match_id')
            ->get();

        $updated = 0;

        foreach ($pending as $submission) {
            try {
                $response = Http::withToken(config('dupr.api_key'))
                    ->timeout(15)
                    ->get(config('dupr.api_url').'/matches/'.$submission->dupr_match_id);

                if ($response->successful()) {
                    $body = $response->json();
                    $status = $body['status'] ?? 'submitted';

                    if (in_array($status, ['accepted', 'rejected'], true)) {
                        $submission->status = $status;
                        $submission->response = $body;
                        $submission->save();
                        $updated++;
                    }
                }
            } catch (\Throwable $e) {
                Log::warning('DuprService: Status check failed', [
                    'submission_id' => $submission->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $updated;
    }

    /**
     * @return array{dupr_id: string, name: string}|null
     */
    private function playerPayload($participant): ?array
    {
        if ($participant === null) {
            return null;
        }

        $profile = $participant->user?->playerProfile;

        return [
            'dupr_id' => $profile?->dupr_id ?? '',
            'name' => (string) ($participant->user?->name ?? 'Player'),
        ];
    }
}
