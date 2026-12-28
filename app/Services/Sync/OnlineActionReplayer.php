<?php

namespace App\Services\Sync;

use App\Models\User;
use App\Support\OpenPlay\InvalidStateTransitionException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs a change that was queued offline through the same endpoint code the app
 * uses online, so permissions, limits and state rules exist in one place.
 */
class OnlineActionReplayer
{
    /**
     * @param  array<string, mixed>  $input
     * @param  callable(Request): JsonResponse  $action
     */
    public function run(User $user, array $input, callable $action): JsonResponse
    {
        $request = Request::create('/', 'POST', $input);
        $request->setUserResolver(fn (): User => $user);
        // Sync already checked who holds the event offline before replaying this.
        $request->attributes->set('sync_replay', true);

        try {
            // The endpoint changes more rows than the queued one, so let the
            // observer log them for the other devices.
            Context::addHidden('sync_replay', true);

            return SyncChangeTracker::withAutoTracking(fn (): JsonResponse => DB::transaction(fn (): JsonResponse => $action($request)));
        } catch (ValidationException $e) {
            return $this->refusal($e->validator->errors()->first(), Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (AuthorizationException) {
            return $this->refusal("You don't have permission to make this change.", Response::HTTP_FORBIDDEN);
        } catch (InvalidStateTransitionException) {
            return $this->refusal("That step isn't available anymore. Refresh to see the latest status.", Response::HTTP_CONFLICT);
        } finally {
            Context::forgetHidden('sync_replay');
        }
    }

    /**
     * Validate the replayed input with an endpoint's own form request.
     *
     * @template T of FormRequest
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public function validated(string $class, Request $request): FormRequest
    {
        $form = $class::createFrom($request);
        $form->setContainer(app())->setRedirector(app('redirect'));
        $form->validateResolved();

        return $form;
    }

    /**
     * The first thing the endpoint said was wrong, in the words the app shows.
     */
    public function message(JsonResponse $response): string
    {
        $body = $response->getData(true);
        $errors = is_array($body['errors'] ?? null) ? $body['errors'] : [];
        $first = reset($errors);

        if (is_array($first)) {
            $first = reset($first);
        }

        return is_string($first) && $first !== '' ? $first : (string) ($body['message'] ?? 'This change could not be saved.');
    }

    /** A refusal in the same shape the endpoints use, for a check sync makes itself. */
    public function refusalResponse(string $message, int $code): JsonResponse
    {
        return $this->refusal($message, $code);
    }

    private function refusal(string $message, int $code): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message, 'errors' => []], $code);
    }
}
