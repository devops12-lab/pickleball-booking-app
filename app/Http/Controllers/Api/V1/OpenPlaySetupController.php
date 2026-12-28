<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\OpenPlay\CopyOpenPlaySessionRequest;
use App\Http\Requests\OpenPlay\StoreOpenPlaySessionRequest;
use App\Http\Traits\ApiResponse;
use App\Models\OpenPlaySession;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\OpenPlay\CoHosts;
use App\Services\OpenPlay\SessionCopies;
use App\Services\OpenPlay\SessionCovers;
use App\Services\Sync\OnlineActionReplayer;
use App\Support\Compat\Contract;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/** A session's cover photo, its co-hosts, and copies of it on other dates. */
class OpenPlaySetupController extends Controller
{
    use ApiResponse;

    public function __construct(
        private readonly SessionCovers $covers,
        private readonly CoHosts $coHosts,
        private readonly SessionCopies $copies,
        private readonly OnlineActionReplayer $actions,
        private readonly AuditLogService $auditLog,
    ) {}

    public function saveCover(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('update', $session);
        $request->validate([
            'image' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000'],
        ], [
            'image.uploaded' => 'That image is too large. Use one under 5 MB.',
            'image.max' => 'Keep the image under 5 MB.',
            'image.dimensions' => 'Use an image up to 6000 pixels wide and tall.',
            'image.*' => 'Use a JPG, PNG or WebP image.',
        ]);

        $this->covers->save($session, $request->file('image'));

        return $this->detail($request, $session, 'Cover saved.');
    }

    public function removeCover(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('update', $session);
        $this->covers->clear($session);

        return $this->detail($request, $session, 'Cover removed.');
    }

    public function addCoHost(Request $request, OpenPlaySession $session): JsonResponse
    {
        Gate::authorize('update', $session);
        $data = $request->validate(['user_id' => ['required', 'integer']]);

        if ($session->status->isTerminal()) {
            return $this->errorResponse('This session has already finished.', code: Response::HTTP_CONFLICT);
        }

        DB::transaction(function () use ($request, $session, $data): void {
            $locked = OpenPlaySession::query()->lockForUpdate()->findOrFail($session->id);
            $this->coHosts->add($locked, [(int) $data['user_id']], $request->user());
        });

        return $this->detail($request, $session, 'Co-host added.');
    }

    /** The host takes someone off, or a co-host steps down. */
    public function removeCoHost(Request $request, OpenPlaySession $session, User $user): JsonResponse
    {
        if (! $request->user()->is($user)) {
            Gate::authorize('update', $session);
        }

        $this->coHosts->remove($session, (int) $user->id, $request->user());

        return $this->successResponse(data: ['removed' => true], message: 'Co-host removed.');
    }

    /** Which of these dates the session's courts are free on. Saves nothing. */
    public function checkCopies(CopyOpenPlaySessionRequest $request, OpenPlaySession $session): JsonResponse
    {
        return $this->successResponse(data: array_map(fn (string $date): array => [
            'starts_at' => Carbon::parse($date)->toIso8601String(),
            'problem' => $this->copies->conflict($session, Carbon::parse($date)),
        ], $request->validated('dates')));
    }

    /**
     * Create the session again on each date. Every copy goes through the same checks as
     * a new session, and a date that fails is reported while the others are kept.
     */
    public function copy(CopyOpenPlaySessionRequest $request, OpenPlaySession $session): JsonResponse
    {
        $status = (string) $request->validated('status', 'draft');
        $seriesId = $request->boolean('repeats') ? ($session->series_id ?? (string) Str::uuid()) : null;
        $created = [];
        $failed = [];

        foreach ($request->validated('dates') as $date) {
            $startsAt = Carbon::parse($date);
            // A draft can wait for its courts: they're checked when it's published.
            $problem = $startsAt->isPast() || $status !== 'draft' ? $this->copies->conflict($session, $startsAt) : null;
            $response = null;

            if ($problem === null) {
                $response = $this->createCopy($request->user(), $session, $startsAt, $status, $seriesId);
                $problem = $response->getStatusCode() >= 400 ? $this->actions->message($response) : null;
            }

            if ($problem !== null) {
                $failed[] = ['starts_at' => $startsAt->toIso8601String(), 'problem' => $problem];

                continue;
            }

            $created[] = (int) $response->getData(true)['data']['id'];
        }

        if ($created === []) {
            return $this->errorResponse(
                message: count($failed) === 1 ? $failed[0]['problem'] : 'None of those dates work. '.$failed[0]['problem'],
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        if ($seriesId !== null && $session->series_id === null) {
            $session->update(['series_id' => $seriesId]);
        }

        $this->auditLog->log('open_play.session.copied', $session, (int) $session->tenant_id, $request->user(), null, ['copies' => $created]);

        return $this->successResponse(
            data: [
                'created' => OpenPlaySession::query()->whereKey($created)->orderBy('starts_at')->get()
                    ->map(fn (OpenPlaySession $copy): array => Contract::openPlaySession($copy, (int) $request->user()->id))
                    ->all(),
                'failed' => $failed,
            ],
            code: Response::HTTP_CREATED,
        );
    }

    private function createCopy(User $user, OpenPlaySession $session, Carbon $startsAt, string $status, ?string $seriesId): JsonResponse
    {
        return $this->actions->run($user, $this->copies->input($session, $startsAt, $status), function (Request $request) use ($session, $seriesId): JsonResponse {
            $response = app(OpenPlaySessionController::class)->store(
                $this->actions->validated(StoreOpenPlaySessionRequest::class, $request),
            );

            if ($response->getStatusCode() < 400) {
                $copy = OpenPlaySession::query()->findOrFail((int) $response->getData(true)['data']['id']);
                $this->copies->finish($copy, $session, $seriesId);
            }

            return $response;
        });
    }

    private function detail(Request $request, OpenPlaySession $session, string $message): JsonResponse
    {
        return $this->successResponse(
            data: Contract::openPlayDetail($session->fresh(), (int) $request->user()->id),
            message: $message,
        );
    }
}
