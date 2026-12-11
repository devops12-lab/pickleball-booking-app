<?php

namespace App\Services;

use App\Models\ErrorLog;
use App\Models\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Central capture pipeline for every error the platform records:
 *
 *  - Backend exceptions, wired through the exception handler `reportable()` hook.
 *  - Backend log writes at error severity or above, wired through `Log::listen()`.
 *  - Frontend (CourtFlex SPA) errors, reported through the public ingestion API.
 *
 * Every capture is best-effort: a failure while recording an error must never
 * mask the original error or create an infinite capture loop, so all writes
 * are wrapped and repeated fingerprints are simply stored as new occurrences.
 */
class ErrorLogService
{
    /** Maximum stored length for messages, stack traces, and user agents. */
    private const MAX_MESSAGE_LENGTH = 2000;

    private const MAX_STACK_LENGTH = 20000;

    private const MAX_CONTEXT_DEPTH = 4;

    /**
     * Re-entrancy guard: recording a capture must never trigger another
     * capture (log listener -> record -> logger error -> listener ...).
     */
    private static bool $capturing = false;

    /**
     * Exception types that describe expected client behaviour rather than
     * platform faults. Recording them would flood the log with scanner 404s,
     * expired sessions, and validation noise.
     *
     * @var list<class-string<Throwable>>
     */
    private const IGNORED_EXCEPTIONS = [
        AuthenticationException::class,
        ValidationException::class,
        TokenMismatchException::class,
        ModelNotFoundException::class,
        NotFoundHttpException::class,
        AccessDeniedHttpException::class,
        TooManyRequestsHttpException::class,
        ThrottleRequestsException::class,
    ];

    /**
     * Log levels from the logging channel that deserve an ErrorLog row.
     *
     * @var list<string>
     */
    private const CAPTURED_LOG_LEVELS = ['error', 'critical', 'alert', 'emergency'];

    /**
     * Capture a backend exception through the exception handler hook.
     */
    public function captureException(Throwable $exception, ?Request $request = null): ?ErrorLog
    {
        foreach (self::IGNORED_EXCEPTIONS as $ignored) {
            if ($exception instanceof $ignored) {
                return null;
            }
        }

        if ($exception instanceof HttpException
            && $exception->getStatusCode() < 500) {
            return null;
        }

        return $this->record([
            'source' => ErrorLog::SOURCE_BACKEND,
            'level' => $this->levelForException($exception),
            'message' => $exception->getMessage() !== '' ? $exception->getMessage() : '(no message)',
            'exception_class' => $exception::class,
            'file' => $exception->getFile(),
            'line' => $exception->getLine(),
            'stack_trace' => (string) $exception,
            'url' => $request?->fullUrl(),
            'http_method' => $request?->method(),
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent(),
            'user_id' => $request?->user()?->id,
            'request_id' => $request?->attributes->get('request_id') ?? (request()->header('X-Request-Id') ?: null),
            'context' => null,
        ]);
    }

    /**
     * Capture a log write at error severity or above.
     */
    public function captureLogEntry(MessageLogged $event): ?ErrorLog
    {
        if (! in_array($event->level, self::CAPTURED_LOG_LEVELS, true)) {
            return null;
        }

        $exception = $event->context['exception'] ?? null;

        if ($exception instanceof Throwable) {
            // The handler already reported (and captured) the exception itself;
            // capturing again would duplicate every logged exception.
            return null;
        }

        return $this->record([
            'source' => ErrorLog::SOURCE_BACKEND,
            'level' => $event->level,
            'message' => is_string($event->message) ? $event->message : json_encode($event->message),
            'exception_class' => null,
            'file' => null,
            'line' => null,
            'stack_trace' => null,
            'url' => request()?->fullUrl(),
            'http_method' => request()?->method(),
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
            'user_id' => request()?->user()?->id,
            'request_id' => request()?->header('X-Request-Id') ?: null,
            'context' => $event->context,
        ]);
    }

    /**
     * Capture an error reported by a CourtFlex frontend app through the
     * public ingestion endpoint.
     *
     * @param  array<string, mixed>  $payload
     */
    public function captureFrontend(array $payload, Request $request): ErrorLog
    {
        $user = $request->user();

        return $this->record([
            'source' => ErrorLog::SOURCE_FRONTEND,
            'level' => $this->normalizeFrontendLevel((string) ($payload['level'] ?? 'error')),
            'message' => (string) ($payload['message'] ?? '(no message)'),
            'exception_class' => isset($payload['exception_class']) ? mb_substr((string) $payload['exception_class'], 0, 255) : null,
            'file' => isset($payload['file']) ? mb_substr((string) $payload['file'], 0, 500) : null,
            'line' => is_numeric($payload['line'] ?? null) ? (int) $payload['line'] : null,
            'stack_trace' => isset($payload['stack']) ? $this->redact(mb_substr((string) $payload['stack'], 0, self::MAX_STACK_LENGTH)) : null,
            'url' => isset($payload['url']) ? mb_substr((string) $payload['url'], 0, 2000) : null,
            'http_method' => null,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000) ?: null,
            'user_id' => $user?->id,
            'tenant_id' => null,
            'request_id' => is_string($payload['request_id'] ?? null) ? mb_substr($payload['request_id'], 0, 64) : null,
            'context' => isset($payload['context']) && is_array($payload['context']) ? $this->sanitizeContext($payload['context']) : null,
        ]);
    }

    /**
     * Aggregate counts used by the panel header: total rows, last 24 hours,
     * and breakdown per source and level.
     *
     * @return array<string, int|array<string, int>>
     */
    public function stats(): array
    {
        $byLevel = ErrorLog::query()
            ->selectRaw('source, level, COUNT(*) as aggregate')
            ->from('error_logs')
            ->where('occurred_at', '>=', now()->subDay())
            ->groupBy('source', 'level')
            ->get();

        $summary = [
            'total' => ErrorLog::query()->count(),
            'last_24h' => $byLevel->sum('aggregate'),
            'backend' => ['total' => 0, 'last_24h' => 0],
            'frontend' => ['total' => 0, 'last_24h' => 0],
        ];

        foreach ($byLevel as $row) {
            $source = $row->source === ErrorLog::SOURCE_FRONTEND ? ErrorLog::SOURCE_FRONTEND : ErrorLog::SOURCE_BACKEND;
            $summary[$source]['last_24h'] += (int) $row->aggregate;
        }

        $summary['backend']['total'] = ErrorLog::query()->source(ErrorLog::SOURCE_BACKEND)->count();
        $summary['frontend']['total'] = ErrorLog::query()->source(ErrorLog::SOURCE_FRONTEND)->count();

        return $summary;
    }

    /**
     * Delete rows matching the panel "clear" filters and report how many went.
     */
    public function clear(array $filters = []): int
    {
        return $this->applyFilters(ErrorLog::query(), $filters)->delete();
    }

    /**
     * Apply the shared list/clear filters to a query.
     *
     * @param  Builder<ErrorLog>  $query
     * @param  array<string, mixed>  $filters
     * @return Builder<ErrorLog>
     */
    public function applyFilters(Builder $query, array $filters): Builder
    {
        return $query
            ->when(isset($filters['source']) && $filters['source'] !== '', fn ($q) => $q->source((string) $filters['source']))
            ->when(isset($filters['level']) && $filters['level'] !== '', fn ($q) => $q->level((string) $filters['level']))
            ->when(isset($filters['search']) && $filters['search'] !== '', fn ($q) => $q->search((string) $filters['search']))
            ->when(isset($filters['from']) && $filters['from'] !== '', fn ($q) => $q->where('occurred_at', '>=', (string) $filters['from']))
            ->when(isset($filters['to']) && $filters['to'] !== '', fn ($q) => $q->where('occurred_at', '<=', (string) $filters['to']));
    }

    /**
     * Persist one capture attempt. Failures are swallowed so that error
     * recording can never take the application down with it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function record(array $attributes): ?ErrorLog
    {
        if (self::$capturing) {
            return null;
        }

        self::$capturing = true;

        try {
            return DB::transaction(function () use ($attributes): ErrorLog {
                $message = $this->redact(mb_substr((string) $attributes['message'], 0, self::MAX_MESSAGE_LENGTH));
                $fingerprint = hash('sha256', implode('|', [
                    $attributes['source'],
                    (string) ($attributes['exception_class'] ?? ''),
                    (string) ($attributes['file'] ?? ''),
                    (string) ($attributes['line'] ?? ''),
                    $message,
                ]));

                return ErrorLog::create([
                    ...$attributes,
                    'message' => $message,
                    'stack_trace' => isset($attributes['stack_trace'])
                        ? $this->redact(mb_substr((string) $attributes['stack_trace'], 0, self::MAX_STACK_LENGTH))
                        : null,
                    'user_agent' => isset($attributes['user_agent']) ? mb_substr((string) $attributes['user_agent'], 0, 1000) : null,
                    'file' => isset($attributes['file']) ? mb_substr((string) $attributes['file'], 0, 500) : null,
                    'fingerprint' => $fingerprint,
                    'context' => isset($attributes['context']) && is_array($attributes['context'])
                        ? $this->sanitizeContext($attributes['context'])
                        : null,
                ]);
            });
        } catch (Throwable $captureFailure) {
            // Refuse to loop: swallow, but leave a breadcrumb on the default logger
            // only if this is not itself a failure of the error_logs storage.
            if (! str_contains($captureFailure->getMessage(), 'error_logs')) {
                logger()->error('Failed to record error log capture: '.$captureFailure->getMessage());
            }

            return null;
        } finally {
            self::$capturing = false;
        }
    }

    /**
     * Map exception type/severity to a coarse level bucket.
     */
    private function levelForException(Throwable $exception): string
    {
        if ($exception instanceof HttpExceptionInterface) {
            return $exception->getStatusCode() >= 500 ? 'critical' : 'error';
        }

        return 'error';
    }

    /**
     * Frontend reporters send coarse levels; clamp them to known buckets.
     */
    private function normalizeFrontendLevel(string $level): string
    {
        $level = strtolower(trim($level));

        return in_array($level, ['error', 'critical', 'warning', 'info'], true) ? $level : 'error';
    }

    /**
     * Redact obvious secrets before anything reaches storage, mirroring the
     * panel application-log viewer rules.
     */
    private function redact(string $text): string
    {
        $patterns = [
            '/(Bearer\s+)[A-Za-z0-9|._\-]{12,}/i' => '$1[REDACTED]',
            '/((?:password|passwd|secret|token|api_key|app_key)\s*[=:]\s*)["\']?[^\s"\',;]+["\']?/i' => '$1[REDACTED]',
            '/(base64:)[A-Za-z0-9+\/=]{16,}/' => '$1[REDACTED]',
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }

    /**
     * Keep report context small, scalar-friendly, and secret-free.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        $flattened = [];

        foreach (array_slice($context, 0, 25, true) as $key => $value) {
            $key = mb_substr((string) $key, 0, 64);

            if (preg_match('/(password|passwd|secret|token|api_key|app_key|authorization|cookie)/i', $key) === 1) {
                $flattened[$key] = '[REDACTED]';

                continue;
            }

            $flattened[$key] = $this->scalarize($value, 0);
        }

        return $flattened;
    }

    private function scalarize(mixed $value, int $depth): mixed
    {
        if ($value === null || is_scalar($value)) {
            return is_string($value) ? mb_substr($value, 0, 500) : $value;
        }

        if ($depth >= self::MAX_CONTEXT_DEPTH) {
            return '[truncated]';
        }

        if (is_array($value)) {
            $out = [];

            foreach (array_slice($value, 0, 15, true) as $key => $child) {
                $out[mb_substr((string) $key, 0, 64)] = $this->scalarize($child, $depth + 1);
            }

            return $out;
        }

        if ($value instanceof User) {
            return $value->only(['id', 'name', 'email']);
        }

        if (is_object($value) && method_exists($value, '__toString')) {
            return mb_substr((string) $value, 0, 500);
        }

        return '[unserializable:'.get_debug_type($value).']';
    }
}
