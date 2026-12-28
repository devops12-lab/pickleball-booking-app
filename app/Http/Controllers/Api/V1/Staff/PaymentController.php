<?php

namespace App\Http\Controllers\Api\V1\Staff;

use App\Http\Controllers\Controller;
use App\Http\Resources\PaymentResource;
use App\Http\Traits\ApiResponse;
use App\Models\Payment;
use App\Services\PaymentListService;
use App\Services\PaymentVerificationService;
use App\Services\TenantContextService;
use App\Support\EventMoneyAccess;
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
     * List pending payments waiting for staff verification: paginated and
     * searchable so a busy front desk never loads the whole queue.
     */
    public function pending(Request $request): JsonResponse
    {
        $tenantId = $this->tenantContext->getTenantId();

        $query = Payment::query()
            ->where('tenant_id', $tenantId)
            ->where('status', 'pending');

        try {
            ['paginator' => $payments, 'summary' => $summary] = PaymentListService::paginate($request, $query, 25);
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
            message: 'Pending payments retrieved.'
        );
    }

    /**
     * Verify payment proof.
     */
    public function verify(Request $request, Payment $payment): JsonResponse
    {
        if ($payment->tenant_id !== $this->tenantContext->getTenantId()) {
            return $this->errorResponse('Unauthorized payment access.', code: Response::HTTP_FORBIDDEN);
        }

        if (! EventMoneyAccess::hasVenueRole((int) $payment->tenant_id, (int) $request->user()->id, ['manager', 'frontdesk'])) {
            return $this->errorResponse('Only the venue owner, manager, or front desk staff can verify payments.', code: Response::HTTP_FORBIDDEN);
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
            $validated['notes'] ?? 'Verified by staff'
        );

        return $this->successResponse(
            data: new PaymentResource($payment->fresh()),
            message: 'Payment verified and booking confirmed.'
        );
    }
}
