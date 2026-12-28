<?php

namespace App\Http\Middleware;

use App\Http\Traits\ApiResponse;
use App\Services\PermissionService;
use App\Services\TenantContextService;
use App\Support\PlainErrorMessage;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTenantAccess
{
    use ApiResponse;

    public function __construct(
        protected TenantContextService $tenantContext,
        protected PermissionService $permissionService
    ) {}

    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->errorResponse(
                message: PlainErrorMessage::SIGN_IN,
                code: Response::HTTP_UNAUTHORIZED
            );
        }

        $tenant = $this->tenantContext->getTenant();

        if (! $tenant) {
            return $this->errorResponse(
                message: 'Choose a venue first, then try again.',
                code: Response::HTTP_BAD_REQUEST
            );
        }

        if (! $this->permissionService->hasTenantAccess($user, $tenant->id)) {
            return $this->errorResponse(
                message: "You don't have access to this venue. Ask its owner to add you to the staff.",
                errors: [
                    'requested_tenant_id' => $tenant->id,
                    // Helps callers spot a stale X-Tenant-ID header quickly.
                    'member_tenant_ids' => $user->tenantUsers()
                        ->where('status', 'active')
                        ->pluck('tenant_id'),
                ],
                code: Response::HTTP_FORBIDDEN
            );
        }

        return $next($request);
    }
}
