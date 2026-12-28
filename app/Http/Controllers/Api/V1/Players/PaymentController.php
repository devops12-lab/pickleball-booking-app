<?php

namespace App\Http\Controllers\Api\V1\Players;

use App\Http\Controllers\Controller;
use App\Http\Requests\Uploads\UploadPaymentProofRequest;
use App\Http\Resources\PaymentResource;
use App\Http\Resources\TenantPaymentMethodResource;
use App\Http\Traits\ApiResponse;
use App\Models\Payment;
use App\Models\Tenant;
use App\Models\TenantPaymentMethod;
use App\Services\FileUploadService;
use App\Services\PaymentListService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class PaymentController extends Controller
{
    use ApiResponse;

    /**
     * View personal payment history: server-side search, filters, sorting and
     * pagination over the signed-in player's own payments only.
     */
    public function history(Request $request): JsonResponse
    {
        $query = Payment::query()
            ->where(fn ($own) => $own
                ->where('payer_id', $request->user()->id)
                ->orWhere(fn ($older) => $older
                    ->whereNull('payer_id')
                    ->whereNull('recorded_by')
                    ->where('user_id', $request->user()->id)));

        try {
            ['paginator' => $payments, 'summary' => $summary] = PaymentListService::paginate($request, $query, 15);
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
     * Upload proof of payment for a booking payment.
     */
    public function uploadProof(UploadPaymentProofRequest $request, Payment $payment, FileUploadService $fileUploadService): JsonResponse
    {
        if ($payment->user_id !== $request->user()->id) {
            return $this->errorResponse('Unauthorized payment access.', code: Response::HTTP_FORBIDDEN);
        }

        if ($payment->status === 'verified') {
            return $this->errorResponse('Payment has already been verified.', code: Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($payment->proof_attachment) {
            $fileUploadService->deleteFromUrl($payment->proof_attachment);
        }

        $path = $fileUploadService->upload($request->file('proof'), 'receipts');

        $updates = [
            'proof_attachment' => $fileUploadService->url($path),
        ];
        if ($request->filled('transaction_reference')) {
            $updates['transaction_reference'] = $request->validated('transaction_reference');
        }

        // The chosen channel must be one the facility actually accepts; the
        // FormRequest validated it against the tenant's active methods.
        if ($request->filled('payment_method')) {
            $updates['payment_method'] = $request->validated('payment_method');
        }

        $payment->update($updates);

        return $this->successResponse(
            data: new PaymentResource($payment->fresh()),
            message: 'Payment proof uploaded successfully. Awaiting verification.'
        );
    }

    /**
     * List the active payment channels of a facility for reservation checkout.
     */
    public function tenantMethods(Request $request, Tenant $tenant): JsonResponse
    {
        $methods = TenantPaymentMethod::query()
            ->where('tenant_id', $tenant->id)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->successResponse(
            data: TenantPaymentMethodResource::collection($methods),
            message: 'Accepted payment methods retrieved.'
        );
    }
}
