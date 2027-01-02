<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureCompatAccountActive;
use App\Http\Middleware\EnsureFreshApiSessionResponses;
use App\Http\Middleware\EnsureOfflineHold;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\EnsureSysadmin;
use App\Http\Middleware\EnsureTenantAccess;
use App\Http\Middleware\IdentifyTenant;
use App\Http\Middleware\RecordLastActive;
use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\UseSysadminSession;
use App\Services\ErrorLogService;
use App\Support\OpenPlay\InvalidStateTransitionException;
use App\Support\PlainErrorMessage;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Isolate /sysadmin/* onto its own session cookie + path before StartSession runs
        // so sysadmin and SPA admin sessions never conflict in the same browser.
        $middleware->prepend(UseSysadminSession::class);
        // An id on every request, in the logs and the X-Request-Id header, for tracing reported failures.
        $middleware->prepend(AssignRequestId::class);

        // The browser SPA authenticates with Sanctum's session cookie, so the
        // API must accept stateful (cookie + CSRF) requests, not only tokens.
        $middleware->statefulApi();

        // Pre-authentication & public endpoints (login, registration, password
        // reset, guest booking) have no authenticated session to hijack via CSRF
        // and frequently fail in Messenger/Instagram/Safari in-app WebViews when
        // cross-subdomain XSRF cookies haven't persisted yet. All authenticated
        // state-changing endpoints still enforce full CSRF verification.
        $middleware->validateCsrfTokens(except: [
            'api/v1/auth/login',
            'api/v1/auth/google',
            'api/v1/auth/register',
            'api/v1/auth/register/*',
            'api/v1/auth/forgot-password',
            'api/v1/auth/reset-password',
            'api/v1/owner-signup',
            'api/v1/owner-signup/*',
            'api/v1/organizer-signup',
            'api/v1/organizer-signup/*',
            'api/v1/guest/*',
            // Frontend error ingestion: errors can fire before the SPA has fetched
            // a CSRF cookie (fresh visitor, hard crash on load), and the endpoint
            // only writes heavily-throttled log rows — never mutates state.
            'api/v1/errors',
        ]);

        // Prevent browsers, proxies, and CDNs from caching Sanctum CSRF or API
        // responses, and clear legacy host-only cookies that shadow shared ones.
        $middleware->append(EnsureFreshApiSessionResponses::class);
        $middleware->append(SecurityHeaders::class);
        // When each signed-in person was last active, for the Admin's user lists.
        $middleware->appendToGroup('api', RecordLastActive::class);

        // API clients should receive a JSON 401; browser requests to /sysadmin/*
        // redirect to the dedicated sysadmin login page.
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*')
                ? null
                : ($request->is('sysadmin*') ? route('sysadmin.panel.login') : '/login'),
        );

        // Refuse everyone but a sysadmin before looking up the record they asked for.
        $middleware->prependToPriorityList(before: SubstituteBindings::class, prepend: EnsureSysadmin::class);

        $middleware->alias([
            'role' => EnsureRole::class,
            'role.sysadmin' => EnsureSysadmin::class,
            'account.active' => EnsureAccountActive::class,
            'compat.active' => EnsureCompatAccountActive::class,
            'offline.hold' => EnsureOfflineHold::class,
            'tenant.context' => IdentifyTenant::class,
            'tenant.identify' => IdentifyTenant::class,
            'tenant.access' => EnsureTenantAccess::class,
            'staff.permission' => RequirePermission::class,
            'permission' => RequirePermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Persist every non-noise exception into the `error_logs` table so the
        // sysadmin panel can list, inspect, and purge errors with stable IDs.
        $exceptions->reportable(function (Throwable $exception): void {
            app(ErrorLogService::class)->captureException($exception, request());
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => 'The given data was invalid.',
                    'errors' => $e->errors(),
                ], 422);
            }
        });

        // The exception text names internal models and states, so users get a
        // plain sentence. The original still reaches the error log.
        $exceptions->render(function (InvalidStateTransitionException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => $e->userMessage(),
                    'errors' => [],
                ], 409);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::orDefault($e->getMessage(), PlainErrorMessage::SIGN_IN),
                    'errors' => [],
                ], 401);
            }
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::orDefault($e->getMessage(), PlainErrorMessage::FORBIDDEN),
                    'errors' => [],
                ], 403);
            }
        });

        $exceptions->render(function (AccessDeniedHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::orDefault($e->getMessage(), PlainErrorMessage::FORBIDDEN),
                    'errors' => [],
                ], 403);
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::NOT_FOUND,
                    'errors' => [],
                ], 404);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::notFound($e),
                    'errors' => [],
                ], 404);
            }
        });

        $exceptions->render(function (TooManyRequestsHttpException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::orDefault($e->getMessage(), PlainErrorMessage::TOO_MANY),
                    'errors' => [],
                ], 429, $e->getHeaders());
            }
        });

        $exceptions->render(function (TokenMismatchException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::SESSION_EXPIRED,
                    'errors' => [],
                ], 419);
            }
        });

        $exceptions->render(function (HttpException $e, Request $request) {
            if ($e->getStatusCode() === 419 && ($request->is('api/*') || $request->expectsJson())) {
                return response()->json([
                    'success' => false,
                    'message' => PlainErrorMessage::SESSION_EXPIRED,
                    'errors' => [],
                ], 419, $e->getHeaders());
            }
        });

        // Everything else. Our own abort() messages are kept, and unexpected
        // failures never describe what broke. Local debugging still sees it.
        $exceptions->render(function (Throwable $e, Request $request) {
            if (! ($request->is('api/*') || $request->expectsJson())
                || $e instanceof HttpResponseException) {
                return null;
            }

            $isHttp = $e instanceof HttpExceptionInterface;

            if (! $isHttp && config('app.debug')) {
                return null;
            }

            $status = $isHttp ? $e->getStatusCode() : 500;

            return response()->json([
                'success' => false,
                'message' => $isHttp && $e->getMessage() !== ''
                    ? $e->getMessage()
                    : PlainErrorMessage::forStatus($status),
                'errors' => [],
            ], $status, $isHttp ? $e->getHeaders() : []);
        });
    })->create();
