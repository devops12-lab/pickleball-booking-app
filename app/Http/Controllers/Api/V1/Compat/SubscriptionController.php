<?php

namespace App\Http\Controllers\Api\V1\Compat;

use App\Enums\PlatformPaymentMethodType;
use App\Http\Controllers\Api\V1\Compat\Concerns\AuthorizesClub;
use App\Http\Controllers\Controller;
use App\Http\Resources\PlatformPaymentMethodResource;
use App\Http\Traits\ApiResponse;
use App\Models\PlatformPaymentMethod;
use App\Models\SubscriptionInvoice;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Support\Compat\AdminView;
use App\Support\Compat\BillingView;
use App\Support\Compat\Contract;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The owner's subscription: GET /api/v1/clubs/{club}/subscription, the plans
 * they can choose, and paying for a plan by GCash, Maya or cash.
 */
class SubscriptionController extends Controller
{
    use ApiResponse, AuthorizesClub;

    public function show(Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessMember($club)) {
            return $denied;
        }

        $subscription = $club->subscription()->with(['plan', 'invoices'])->first();

        if (! $subscription) {
            return $this->errorResponse(
                'This club has no subscription yet.',
                code: Response::HTTP_NOT_FOUND
            );
        }

        return $this->successResponse(data: Contract::subscription($club, $subscription));
    }

    /** The plans an owner can choose, with this venue's usage beside each limit. */
    public function plans(Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessBillingManager($club)) {
            return $denied;
        }

        $plans = SubscriptionPlan::query()
            ->where('is_active', true)
            ->orderBy('price')
            ->get()
            ->map(fn (SubscriptionPlan $plan): array => Contract::planOption($club, $plan))
            ->values()
            ->all();

        return $this->successResponse(data: $plans);
    }

    /** Choose a plan and say how it will be paid. The plan starts once CourtFlex records the payment. */
    public function subscribe(Request $request, Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessBillingManager($club)) {
            return $denied;
        }

        $subscription = $club->subscription()->with(['plan', 'invoices'])->first();

        if (! $subscription) {
            return $this->errorResponse('This club has no subscription yet.', code: Response::HTTP_NOT_FOUND);
        }

        if (BillingView::subscriptionStatus($subscription->status) === 'active') {
            return $this->errorResponse(
                'This plan is already active. Ask CourtFlex to change it.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $code = trim((string) $request->input('plan_code', ''));
        $plan = SubscriptionPlan::query()
            ->where('slug', $code)
            ->where('is_active', true)
            ->first();

        if ($plan === null) {
            return $this->validationError(['plan_code' => ["Choose a plan that's offered."]]);
        }

        [$term, $termErrors] = $this->termInput($request, $plan);

        if ($termErrors !== []) {
            return $this->validationError($termErrors);
        }

        [$method, $reference, $methodLabel, $errors] = $this->paymentInput($request);

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $over = $this->limitsOver($club, $plan);

        if ($over !== []) {
            return $this->errorResponse(
                $club->name.' has '.implode(' and ', $over).'. Choose a bigger plan.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $now = CarbonImmutable::now();
        $amount = $this->termAmount($plan, $term);
        $invoice = null;

        DB::transaction(function () use ($club, $subscription, $plan, $term, $amount, $method, $reference, $now, &$invoice): void {
            // One open invoice at a time: choosing again replaces the unpaid one.
            $subscription->invoices()
                ->whereIn('status', ['pending', 'failed', 'issued', 'overdue'])
                ->update([
                    'status' => 'void',
                    'void_reason' => 'Replaced by a new plan choice.',
                    'updated_at' => $now,
                ]);

            $subscription->update([
                'subscription_plan_id' => $plan->id,
                'billing_interval' => $term,
            ]);
            $club->update(['subscription_plan_id' => $plan->id]);

            if ($amount <= 0) {
                // A free plan needs no payment, so it starts straight away.
                $subscription->update([
                    'status' => 'active',
                    'starts_at' => $now,
                    'ends_at' => $this->periodEnd($now, $term),
                    'trial_ends_at' => null,
                ]);

                return;
            }

            $invoice = SubscriptionInvoice::query()->create([
                'tenant_id' => (int) $club->id,
                'tenant_subscription_id' => (int) $subscription->id,
                'invoice_number' => $this->nextInvoiceNumber((int) $club->id, $now->format('Ym')),
                'amount' => $amount,
                'billing_interval' => $term,
                'status' => 'pending',
                'payment_method' => $method,
                'payment_reference' => $reference !== '' ? $reference : null,
                'due_at' => $now->addDays(7),
            ]);
        });

        AdminView::writeAudit(
            action: 'subscription.plan_selected',
            summary: $club->name.' chose '.$plan->name.' billed '.$this->termLabel($term)
                .($invoice !== null ? '; invoice '.$invoice->invoice_number.' awaiting payment' : '; free plan, active now'),
            type: 'venue',
            id: (int) $club->id,
            name: (string) $club->name,
            reason: null,
            tenantId: (int) $club->id,
        );

        return $this->successResponse(
            data: $this->subscriptionPayload($club),
            message: $invoice !== null
                ? 'Plan chosen. CourtFlex starts it once your '.$methodLabel.' payment is confirmed.'
                : 'Plan started.',
        );
    }

    /** Renew an active plan for another month or year. The new term starts when CourtFlex confirms payment. */
    public function renew(Request $request, Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessBillingManager($club)) {
            return $denied;
        }

        $subscription = $club->subscription()->with(['plan', 'invoices'])->first();

        if (! $subscription) {
            return $this->errorResponse('This club has no subscription yet.', code: Response::HTTP_NOT_FOUND);
        }

        if (BillingView::subscriptionStatus($subscription->status) !== 'active') {
            return $this->errorResponse(
                'This plan is not active yet. Choose a plan instead of renewing.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $plan = $subscription->plan;

        if ($plan === null) {
            return $this->errorResponse(
                'This plan is no longer available. Ask CourtFlex for help.',
                code: Response::HTTP_CONFLICT,
            );
        }

        [$term, $termErrors] = $this->termInput($request, $plan, $subscription->billing_interval);

        if ($termErrors !== []) {
            return $this->validationError($termErrors);
        }

        [$method, $reference, $methodLabel, $errors] = $this->paymentInput($request);

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $open = $subscription->invoices
            ->first(fn (SubscriptionInvoice $invoice): bool => in_array(
                BillingView::invoiceStatus($invoice->status),
                ['issued', 'overdue'],
                true,
            ));

        if ($open !== null) {
            return $this->errorResponse(
                $open->invoice_number.' is already waiting for payment. CourtFlex will confirm that one first.',
                code: Response::HTTP_CONFLICT,
            );
        }

        $now = CarbonImmutable::now();
        $amount = $this->termAmount($plan, $term);
        $invoice = null;

        DB::transaction(function () use ($club, $subscription, $term, $amount, $method, $reference, $now, &$invoice): void {
            if ($amount <= 0) {
                // A free plan needs no payment, so its next term starts now.
                $subscription->update([
                    'billing_interval' => $term,
                    'ends_at' => $this->periodEnd($this->nextTermStart($subscription, $now), $term),
                ]);

                return;
            }

            $invoice = SubscriptionInvoice::query()->create([
                'tenant_id' => (int) $club->id,
                'tenant_subscription_id' => (int) $subscription->id,
                'invoice_number' => $this->nextInvoiceNumber((int) $club->id, $now->format('Ym')),
                'amount' => $amount,
                'billing_interval' => $term,
                'status' => 'pending',
                'payment_method' => $method,
                'payment_reference' => $reference !== '' ? $reference : null,
                'due_at' => $now->addDays(7),
            ]);
        });

        AdminView::writeAudit(
            action: 'subscription.renewal_selected',
            summary: $club->name.' renewed '.$plan->name.' '.$this->termLabel($term)
                .($invoice !== null ? '; invoice '.$invoice->invoice_number.' awaiting payment' : '; free plan, renewed now'),
            type: 'venue',
            id: (int) $club->id,
            name: (string) $club->name,
            reason: null,
            tenantId: (int) $club->id,
        );

        return $this->successResponse(
            data: $this->subscriptionPayload($club),
            message: $invoice !== null
                ? 'Renewal sent. CourtFlex adds the new term once your '.$methodLabel.' payment is confirmed.'
                : 'Plan renewed.',
        );
    }

    /** Say how an unpaid invoice was paid (or will be, for cash). The plan starts when CourtFlex confirms it. */
    public function payInvoice(Request $request, Tenant $club, string $invoice): JsonResponse
    {
        if ($denied = $this->denyUnlessBillingManager($club)) {
            return $denied;
        }

        $subscription = $club->subscription()->first();

        if (! $subscription) {
            return $this->errorResponse('This club has no subscription yet.', code: Response::HTTP_NOT_FOUND);
        }

        $row = SubscriptionInvoice::query()
            ->where('tenant_subscription_id', $subscription->id)
            ->find($invoice);

        if ($row === null) {
            return $this->errorResponse("This invoice doesn't exist.", code: Response::HTTP_NOT_FOUND);
        }

        $status = BillingView::invoiceStatus($row->status);

        if (! in_array($status, ['issued', 'overdue'], true)) {
            return $this->errorResponse(
                $row->invoice_number.' is '.$status.", so it can't be paid.",
                code: Response::HTTP_CONFLICT,
            );
        }

        [$method, $reference, $methodLabel, $errors] = $this->paymentInput($request);

        if ($errors !== []) {
            return $this->validationError($errors);
        }

        $row->update([
            'payment_method' => $method,
            'payment_reference' => $reference !== '' ? $reference : null,
        ]);

        AdminView::writeAudit(
            action: 'invoice.payment_submitted',
            summary: $club->name.' sent '.Contract::money($row->amount).' '.$methodLabel
                .' payment for '.$row->invoice_number,
            type: 'venue',
            id: (int) $club->id,
            name: (string) $club->name,
            reason: null,
            tenantId: (int) $club->id,
        );

        return $this->successResponse(
            data: $this->subscriptionPayload($club),
            message: $method === 'cash'
                ? 'Cash noted. CourtFlex starts the plan once the payment is recorded.'
                : 'Payment sent. CourtFlex checks it and starts the plan.',
        );
    }

    /**
     * Read the chosen billing term. A yearly-only plan cannot be bought monthly.
     *
     * @return array{0: string, 1: array<string, array<int, string>>}
     */
    private function termInput(Request $request, SubscriptionPlan $plan, ?string $fallback = null): array
    {
        $default = $plan->billing_interval === 'yearly'
            ? 'year'
            : (in_array($fallback, ['month', 'year'], true) ? $fallback : 'month');
        $term = trim((string) $request->input('billing_interval', $default));

        if (! in_array($term, ['month', 'year'], true)) {
            return ['month', ['billing_interval' => ['Choose monthly or yearly billing.']]];
        }

        if ($plan->billing_interval === 'yearly' && $term !== 'year') {
            return [$term, ['billing_interval' => ['This plan is billed yearly only.']]];
        }

        return [$term, []];
    }

    /** A monthly plan paid yearly costs twelve months at its monthly price. */
    private function termAmount(SubscriptionPlan $plan, string $term): float
    {
        if ($plan->billing_interval === 'yearly') {
            return round((float) $plan->price, 2);
        }

        return $term === 'year'
            ? round((float) $plan->price * 12, 2)
            : round((float) $plan->price, 2);
    }

    private function periodEnd(CarbonImmutable $start, string $term): CarbonImmutable
    {
        return $term === 'year'
            ? $start->addMonthsNoOverflow(12)
            : $start->addMonthNoOverflow();
    }

    /** Renewals extend from the paid-up end when there is still time left. */
    private function nextTermStart(TenantSubscription $subscription, CarbonImmutable $now): CarbonImmutable
    {
        $endsAt = $subscription->ends_at;

        return $endsAt !== null && $endsAt->greaterThan($now)
            ? CarbonImmutable::instance($endsAt)
            : $now;
    }

    private function termLabel(string $term): string
    {
        return $term === 'year' ? 'yearly' : 'monthly';
    }

    private function denyUnlessBillingManager(Tenant $club): ?JsonResponse
    {
        if ($denied = $this->denyUnlessMember($club)) {
            return $denied;
        }

        $user = request()->user();

        if ($user === null) {
            return $this->errorResponse('Unauthenticated.', code: Response::HTTP_UNAUTHORIZED);
        }

        // The SPA's owner role is this backend's "owner" tenant role (see MePayload).
        $isOwner = $user->isSystemAdmin()
            || TenantUser::query()
                ->where('tenant_id', $club->id)
                ->where('user_id', $user->id)
                ->where('status', 'active')
                ->whereHas('role', fn ($query) => $query->where('name', 'owner'))
                ->exists();

        if (! $isOwner) {
            return $this->errorResponse(
                'Only the venue owner can change its plan and billing.',
                code: Response::HTTP_FORBIDDEN,
            );
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, array<int, string>>}
     */
    private function paymentInput(Request $request): array
    {
        $method = trim((string) $request->input('payment_method', ''));
        $reference = trim((string) $request->input('reference', ''));
        $channels = $this->activeChannelLabels();
        $errors = [];

        // Cash is always offered; every other method must match a channel the
        // admin has turned on, so owners can't pick a channel that was switched off.
        if ($method !== 'cash' && ! array_key_exists($method, $channels)) {
            $errors['payment_method'] = ['Choose one of the payment channels CourtFlex offers, or cash.'];
        }
        if ($method !== 'cash' && mb_strlen($reference) < 4) {
            $errors['reference'] = ['Enter the reference number from your receipt.'];
        }

        $label = $method === 'cash' ? 'Cash' : ($channels[$method] ?? ucfirst($method));

        return [$method, $reference, $label, $errors];
    }

    /**
     * The active channels, keyed by type, using the admin's channel names.
     *
     * @return array<string, string>
     */
    private function activeChannelLabels(): array
    {
        return PlatformPaymentMethod::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->mapWithKeys(fn (PlatformPaymentMethod $method): array => [
                ($method->type instanceof PlatformPaymentMethodType ? $method->type->value : (string) $method->type) => $method->name,
            ])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function limitsOver(Tenant $club, SubscriptionPlan $plan): array
    {
        $over = [];
        $courts = $club->courts()->count();
        $staff = $club->tenantUsers()->where('status', 'active')->count();

        if ($plan->max_courts !== null && $courts > (int) $plan->max_courts) {
            $over[] = $courts.' courts ('.$plan->name.' allows '.$plan->max_courts.')';
        }
        if ($plan->max_staff !== null && $staff > (int) $plan->max_staff) {
            $over[] = $staff.' staff accounts ('.$plan->name.' allows '.$plan->max_staff.')';
        }

        return $over;
    }

    /** The channels owners can pay through, in the admin's display order. */
    public function paymentMethods(Tenant $club): JsonResponse
    {
        if ($denied = $this->denyUnlessBillingManager($club)) {
            return $denied;
        }

        $methods = PlatformPaymentMethod::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        return $this->successResponse(
            data: PlatformPaymentMethodResource::collection($methods),
            message: 'Subscription payment channels retrieved.'
        );
    }

    private function subscriptionPayload(Tenant $club): array
    {
        $subscription = $club->subscription()->with(['plan', 'invoices'])->firstOrFail();

        return Contract::subscription($club, $subscription);
    }

    /** A readable, unique invoice number for the month, e.g. CF-INV-202611-0002. */
    private function nextInvoiceNumber(int $tenantId, string $month): string
    {
        $base = 'CF-INV-'.$month.'-'.str_pad((string) $tenantId, 4, '0', STR_PAD_LEFT);
        $number = $base;
        $suffix = 2;

        while (SubscriptionInvoice::query()->where('invoice_number', $number)->exists()) {
            $number = $base.'-'.$suffix++;
        }

        return $number;
    }
}
