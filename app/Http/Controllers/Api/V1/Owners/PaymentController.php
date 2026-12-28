<?php

namespace App\Http\Controllers\Api\V1\Owners;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Traits\ApiResponse;
use App\Models\Payment;
use App\Services\PaymentListService;
use App\Services\PaymentVerificationService;
use App\Services\TenantContextService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PaymentController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected TenantContextService $tenantContext,
        protected PaymentVerificationService $verificationService
    ) {}

    /**
     * List all facility payments: server-side search, filters, sorting and
     * pagination. Totals always cover the filtered set, not just the page.
     */
    public function index(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->getTenantId();

        $query = Payment::query()
            ->where('tenant_id', $tenantId);

        try {
            ['paginator' => $payments, 'summary' => $summary] = PaymentListService::paginate($request, $query);
        } catch (ValidationException $e) {
            return $this->errorResponse(
                message: 'The given data was invalid.',
                errors: $e->errors(),
                code: Response::HTTP_UNPROCESSABLE_ENTITY,
            );
        }

        return $this->successResponse(
            data: PaymentResource::collection($payments),
            meta: PaymentListService::meta($payments) + ['summary' => $summary],
        );
    }

    /**
     * Verify payment directly by Owner.
     */
    public function verify(Request $request, Payment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $this->tenantContext->getTenantId()) {
            return $this->errorResponse('Unauthorized payment access.', code: Response::HTTP_FORBIDDEN);
        }

        if (($refusal = $this->verificationService->refusal($payment)) !== null) {
            return $this->errorResponse($refusal, code: Response::HTTP_CONFLICT);
        }

        $validated = $request->validate([
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $this->verificationService->approve(
            $payment,
            $request->user(),
            $validated['notes'] ?? 'Approved by Owner'
        );

        return $this->successResponse(
            data: new PaymentResource($payment->fresh()),
            message: 'Payment has been successfully verified by facility owner.'
        );
    }
}
