<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\PaymentMethods\StorePlatformPaymentMethodRequest;
use App\Http\Requests\PaymentMethods\UpdatePlatformPaymentMethodRequest;
use App\Http\Resources\PlatformPaymentMethodResource;
use App\Http\Traits\ApiResponse;
use App\Models\PlatformPaymentMethod;
use App\Services\FileUploadService;
use App\Support\Compat\AdminView;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Manages platform-level payment methods that owners use to pay
 * subscription invoices. Only system admins can manage these.
 */
class PlatformPaymentMethodController extends Controller
{
    use ApiResponse;

    public function __construct(
        protected FileUploadService $fileUpload
    ) {}

    /**
     * List all platform payment methods.
     */
    public function index(): JsonResponse
    {
        $methods = PlatformPaymentMethod::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->successResponse(
            data: PlatformPaymentMethodResource::collection($methods),
            message: 'Platform payment methods retrieved.'
        );
    }

    /**
     * Create a new platform payment method.
     */
    public function store(StorePlatformPaymentMethodRequest $request): JsonResponse
    {
        $data = $request->validated();

        if ($request->hasFile('qr_image')) {
            $data['qr_image'] = $this->fileUpload->upload($request->file('qr_image'), 'platform-payment-methods');
        }

        $method = PlatformPaymentMethod::create($data);

        AdminView::writeAudit(
            action: 'platform_payment_method.created',
            summary: 'Added platform payment method: '.$method->name.' ('.$method->type->label().')',
            type: 'platform_payment_method',
            id: (int) $method->id,
            name: (string) $method->name,
            reason: null,
        );

        return $this->successResponse(
            data: new PlatformPaymentMethodResource($method),
            message: 'Platform payment method created successfully.',
            code: Response::HTTP_CREATED
        );
    }

    /**
     * Show a platform payment method.
     */
    public function show(PlatformPaymentMethod $paymentMethod): JsonResponse
    {
        return $this->successResponse(
            data: new PlatformPaymentMethodResource($paymentMethod),
            message: 'Platform payment method details retrieved.'
        );
    }

    /**
     * Update a platform payment method.
     */
    public function update(UpdatePlatformPaymentMethodRequest $request, PlatformPaymentMethod $paymentMethod): JsonResponse
    {
        $data = $request->validated();
        unset($data['qr_image']);

        if ($request->hasFile('qr_image')) {
            $this->fileUpload->delete($paymentMethod->qr_image);
            $data['qr_image'] = $this->fileUpload->upload($request->file('qr_image'), 'platform-payment-methods');
        }

        $old = ['name' => $paymentMethod->name, 'type' => $paymentMethod->type->value, 'is_active' => $paymentMethod->is_active];

        $paymentMethod->update($data);

        AdminView::writeAudit(
            action: 'platform_payment_method.updated',
            summary: 'Updated platform payment method: '.$paymentMethod->name,
            type: 'platform_payment_method',
            id: (int) $paymentMethod->id,
            name: (string) $paymentMethod->name,
            reason: null,
        );

        return $this->successResponse(
            data: new PlatformPaymentMethodResource($paymentMethod->refresh()),
            message: 'Platform payment method updated successfully.'
        );
    }

    /**
     * Delete a platform payment method.
     */
    public function destroy(PlatformPaymentMethod $paymentMethod): JsonResponse
    {
        $this->fileUpload->delete($paymentMethod->qr_image);
        $name = $paymentMethod->name;
        $paymentMethod->delete();

        AdminView::writeAudit(
            action: 'platform_payment_method.deleted',
            summary: 'Deleted platform payment method: '.$name,
            type: 'platform_payment_method',
            id: 0,
            name: $name,
            reason: null,
        );

        return $this->successResponse(message: 'Platform payment method deleted successfully.');
    }
}
