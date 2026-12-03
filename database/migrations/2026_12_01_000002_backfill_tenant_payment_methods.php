<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Court bookings and open play now read one list of payment channels
     * (tenant_payment_methods). Venues that only had the older
     * settings.booking_payments wallets get matching channels here so their
     * checkout keeps working.
     */
    public function up(): void
    {
        $tenantIds = DB::table('tenants')
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('tenant_payment_methods')
                    ->whereColumn('tenant_payment_methods.tenant_id', 'tenants.id');
            })
            ->pluck('id');

        foreach ($tenantIds as $tenantId) {
            $settings = DB::table('venue_profiles')
                ->where('tenant_id', $tenantId)
                ->value('settings');

            if (is_string($settings)) {
                $settings = json_decode($settings, true);
            }

            $payments = is_array($settings) && is_array($settings['booking_payments'] ?? null)
                ? $settings['booking_payments']
                : [];

            $rows = [];

            $requirePrepayment = (bool) ($payments['require_prepayment'] ?? false);

            if (! $requirePrepayment && (bool) ($payments['pay_at_court'] ?? false)) {
                $rows[] = [
                    'name' => 'Cash at the desk',
                    'type' => 'cash',
                    'account_name' => null,
                    'account_number' => null,
                ];
            }

            foreach (['gcash' => 'GCash', 'maya' => 'Maya'] as $type => $label) {
                $wallet = $payments[$type] ?? null;

                if (! is_array($wallet)) {
                    continue;
                }

                $number = trim((string) ($wallet['account_number'] ?? $wallet['number'] ?? ''));

                if ($number === '') {
                    continue;
                }

                $rows[] = [
                    'name' => $label,
                    'type' => $type,
                    'account_name' => (string) ($wallet['account_name'] ?? $wallet['name'] ?? ''),
                    'account_number' => $number,
                ];
            }

            foreach ($rows as $index => $row) {
                DB::table('tenant_payment_methods')->insert([
                    'tenant_id' => $tenantId,
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'account_name' => $row['account_name'] !== '' ? $row['account_name'] : null,
                    'account_number' => $row['account_number'],
                    'is_active' => true,
                    'sort_order' => $index + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * The channels stay: they are the venue's own list now.
     */
    public function down(): void
    {
        //
    }
};
