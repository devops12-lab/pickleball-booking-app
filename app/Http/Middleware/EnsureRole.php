<?php

namespace App\Http\Middleware;

use App\Http\Traits\ApiResponse;
use App\Services\TenantContextService;
use App\Support\PlainErrorMessage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRole
{
    use ApiResponse;

    public function __construct(
        protected TenantContextService $tenantContext
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        $user = $request->user();

        if (! $user) {
            if ($this->isSysadminPanelPageRequest($request)) {
                return redirect()->guest(route('sysadmin.panel.login'));
            }

            return $this->errorResponse(
                message: PlainErrorMessage::SIGN_IN,
                code: Response::HTTP_UNAUTHORIZED
            );
        }

        $tenantId = $this->tenantContext->getTenantId();

        $hasRequiredRole = false;
        foreach ($roles as $role) {
            if ($user->hasRole($role, $tenantId)) {
                $hasRequiredRole = true;
                break;
            }
        }

        if (! $hasRequiredRole) {
            if ($this->isSysadminPanelPageRequest($request)) {
                return redirect()
                    ->route('sysadmin.panel.login')
                    ->withErrors(['email' => 'Please sign in with a System Operations Administrator (sysadmin) account.']);
            }

            return $this->errorResponse(
                message: "Your account doesn't have access to this area.",
                code: Response::HTTP_FORBIDDEN
            );
        }

        return $next($request);
    }

    /**
     * Browser (non-JSON) page requests to the Blade sysadmin panel should be
     * redirected to /sysadmin/login instead of receiving a JSON error payload.
     */
    private function isSysadminPanelPageRequest(Request $request): bool
    {
        return $request->is('sysadmin', 'sysadmin/*')
            && ! $request->is('sysadmin/panel/api', 'sysadmin/panel/api/*')
            && ! $request->expectsJson();
    }
}
