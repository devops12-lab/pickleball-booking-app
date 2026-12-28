<?php

namespace App\Support;

use App\Support\OpenPlay\InvalidStateTransitionException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

/**
 * Turns failures into sentences people can act on. The original exception
 * still goes to the error log.
 */
class PlainErrorMessage
{
    public const string FORBIDDEN = "You don't have permission to do this. Ask the owner or organizer if you think you should.";

    public const string SIGN_IN = 'Sign in to continue.';

    public const string SESSION_EXPIRED = 'Your session has expired. Refresh the page and try again.';

    public const string NOT_FOUND = "We couldn't find that. It may have been moved or removed.";

    public const string TOO_MANY = 'Too many tries. Wait a minute, then try again.';

    public const string UNEXPECTED = 'Something went wrong on our side. Try again in a moment, and contact support if it keeps happening.';

    /** @var array<string, string> */
    private const array THINGS = [
        'Advertisement' => 'advertisement',
        'Announcement' => 'announcement',
        'Booking' => 'booking',
        'Club' => 'club',
        'Court' => 'court',
        'Facility' => 'venue',
        'GameMatch' => 'match',
        'Invoice' => 'invoice',
        'OpenPlayMatch' => 'match',
        'OpenPlayParticipant' => 'player',
        'OpenPlaySession' => 'session',
        'Payment' => 'payment',
        'Plan' => 'plan',
        'Tenant' => 'venue',
        'Tournament' => 'tournament',
        'TournamentParticipant' => 'entry',
        'User' => 'person',
    ];

    /**
     * The exception's own words when our code wrote them for people, or null
     * when they came from the framework, the database or a state machine.
     */
    public static function fromApp(Throwable $exception): ?string
    {
        if ($exception instanceof InvalidStateTransitionException) {
            return $exception->userMessage();
        }

        $writtenHere = str_starts_with($exception->getFile(), app_path().DIRECTORY_SEPARATOR);

        return $writtenHere && $exception->getMessage() !== '' ? $exception->getMessage() : null;
    }

    public static function notFound(NotFoundHttpException $exception): string
    {
        $previous = $exception->getPrevious();

        if ($previous instanceof ModelNotFoundException) {
            $thing = self::THINGS[class_basename((string) $previous->getModel())] ?? null;

            return $thing === null ? self::NOT_FOUND : "We couldn't find that {$thing}. The link may be old, or it was removed.";
        }

        // The router's own message names the address that was asked for.
        $isMissingRoute = $exception->getMessage() === '' || str_starts_with($exception->getMessage(), 'The route ');

        return $isMissingRoute ? self::NOT_FOUND : $exception->getMessage();
    }

    /**
     * Framework defaults such as "This action is unauthorized." become the
     * given sentence. Messages our own code chose are kept.
     */
    public static function orDefault(string $message, string $default): string
    {
        $frameworkDefaults = [
            '',
            'Unauthenticated.',
            'This action is unauthorized.',
            'Access Denied.',
            'Too Many Attempts.',
        ];

        return in_array($message, $frameworkDefaults, true) ? $default : $message;
    }

    public static function forStatus(int $status): string
    {
        return match ($status) {
            Response::HTTP_UNAUTHORIZED => self::SIGN_IN,
            Response::HTTP_FORBIDDEN => self::FORBIDDEN,
            Response::HTTP_NOT_FOUND, Response::HTTP_GONE => self::NOT_FOUND,
            Response::HTTP_CONFLICT => 'Something changed since you opened this page. Refresh and try again.',
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE => 'That file is too large. Choose a smaller one.',
            419 => self::SESSION_EXPIRED,
            Response::HTTP_TOO_MANY_REQUESTS => self::TOO_MANY,
            Response::HTTP_SERVICE_UNAVAILABLE => 'CourtFlex is being updated. Try again in a few minutes.',
            default => $status >= 500 ? self::UNEXPECTED : "That didn't work. Refresh the page and try again.",
        };
    }
}
