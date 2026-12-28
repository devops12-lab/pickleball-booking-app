<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // `payments.user_id` holds the player on some rows and the staff member
        // on others, so who paid and who recorded it get their own columns.
        Schema::table('payments', function (Blueprint $table) {
            $table->foreignId('payer_id')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->after('payer_id')->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable();
            $table->index(['booking_id', 'idempotency_key']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->index();
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->string('beneficiary_type', 20)->nullable()->after('payer_id'); // venue | community | personal
            $table->unsignedBigInteger('beneficiary_id')->nullable()->after('beneficiary_type');
            $table->char('currency', 3)->default('PHP')->after('amount');
            $table->string('idempotency_key', 64)->nullable();
            $table->index(['beneficiary_type', 'beneficiary_id', 'received_at'], 'open_play_fee_payments_beneficiary_index');
            $table->index(['open_play_session_id', 'idempotency_key'], 'open_play_fee_payments_idempotency_index');
        });

        Schema::table('open_play_fee_refunds', function (Blueprint $table) {
            $table->string('idempotency_key', 64)->nullable()->index();
        });

        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->decimal('fee_due', 10, 2)->nullable()->after('status');
        });

        Schema::create('tournament_fee_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_id')->constrained('tournaments')->cascadeOnDelete();
            $table->foreignId('tournament_participant_id')->nullable()->constrained('tournament_participants')->nullOnDelete();
            $table->foreignId('payer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('beneficiary_type', 20)->nullable(); // venue | community | personal
            $table->unsignedBigInteger('beneficiary_id')->nullable();
            $table->decimal('amount', 10, 2);
            $table->char('currency', 3)->default('PHP');
            $table->string('method');
            $table->string('status')->default('confirmed'); // pending | confirmed | rejected
            $table->string('reference_number')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at');
            $table->string('idempotency_key', 64)->nullable();
            $table->timestamps();

            $table->index(['beneficiary_type', 'beneficiary_id', 'received_at'], 'tournament_fee_payments_beneficiary_index');
            $table->index(['tournament_participant_id', 'status']);
            $table->index(['tournament_id', 'idempotency_key']);
        });

        Schema::create('tournament_fee_refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tournament_fee_payment_id')->constrained('tournament_fee_payments')->cascadeOnDelete();
            $table->decimal('amount', 10, 2);
            $table->string('reason');
            $table->foreignId('refunded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key', 64)->nullable()->index();
            $table->timestamps();
        });

        $this->fillBookingPayments();
        $this->fillSessionFees();
        $this->fillTournamentFees();
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tournament_fee_refunds');
        Schema::dropIfExists('tournament_fee_payments');

        Schema::table('tournament_participants', function (Blueprint $table) {
            $table->dropColumn('fee_due');
        });

        Schema::table('open_play_fee_refunds', function (Blueprint $table) {
            $table->dropIndex(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });

        Schema::table('open_play_fee_payments', function (Blueprint $table) {
            $table->dropIndex('open_play_fee_payments_beneficiary_index');
            $table->dropIndex('open_play_fee_payments_idempotency_index');
            $table->dropColumn(['beneficiary_type', 'beneficiary_id', 'currency', 'idempotency_key']);
        });

        Schema::table('refunds', function (Blueprint $table) {
            $table->dropIndex(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });

        // MySQL keeps `booking_id`'s foreign key on this index, so make sure it
        // has another one before dropping it.
        if (! Schema::hasIndex('payments', ['booking_id'])) {
            Schema::table('payments', function (Blueprint $table) {
                $table->index('booking_id');
            });
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex(['booking_id', 'idempotency_key']);
            $table->dropConstrainedForeignId('recorded_by');
            $table->dropConstrainedForeignId('payer_id');
            $table->dropColumn('idempotency_key');
        });
    }

    /**
     * The booking says who paid. A different person on the payment recorded it.
     * Whole-table updates, so years of payments take seconds and not minutes.
     */
    private function fillBookingPayments(): void
    {
        $booker = DB::table('bookings')->select('user_id')->whereColumn('bookings.id', 'payments.booking_id');
        $verifier = DB::table('payment_verifications')
            ->select('verified_by')
            ->whereColumn('payment_verifications.payment_id', 'payments.id')
            ->orderByDesc('payment_verifications.id')
            ->limit(1);

        DB::table('payments')->update([
            'payer_id' => DB::raw('user_id'),
            'recorded_by' => $verifier,
        ]);

        DB::table('payments')
            ->whereNotNull('booking_id')
            ->whereNotExists(fn (Builder $query) => $query
                ->from('bookings')
                ->whereColumn('bookings.id', 'payments.booking_id')
                ->whereColumn('bookings.user_id', 'payments.user_id'))
            ->update([
                'payer_id' => $booker,
                'recorded_by' => DB::raw('user_id'),
            ]);
    }

    /** Court fees go to the venue and session fees to whoever hosted the session. */
    private function fillSessionFees(): void
    {
        $fromSession = fn (string $column): Builder => DB::table('open_play_sessions')
            ->select($column)
            ->whereColumn('open_play_sessions.id', 'open_play_fee_payments.open_play_session_id');

        DB::table('open_play_fee_payments')->where('kind', 'court_fee')->update([
            'beneficiary_type' => 'venue',
            'beneficiary_id' => $fromSession('tenant_id'),
        ]);

        // A session without a host on record keeps an empty owner instead of a
        // guessed one.
        DB::table('open_play_fee_payments')
            ->where('kind', '!=', 'court_fee')
            ->whereExists(fn (Builder $query) => $query
                ->from('open_play_sessions')
                ->whereColumn('open_play_sessions.id', 'open_play_fee_payments.open_play_session_id')
                ->whereNotNull('organizer_type')
                ->whereNotNull('organizer_id'))
            ->update([
                'beneficiary_type' => $fromSession('organizer_type'),
                'beneficiary_id' => $fromSession('organizer_id'),
            ]);
    }

    /**
     * Entries paid through a channel had no ledger row. The amount was never
     * stored, so the tournament's own entry fee is used.
     */
    private function fillTournamentFees(): void
    {
        DB::table('tournament_participants')
            ->join('tournaments', 'tournaments.id', '=', 'tournament_participants.tournament_id')
            ->whereIn('tournament_participants.payment_status', ['pending', 'paid'])
            ->where('tournaments.entry_fee', '>', 0)
            ->select([
                'tournament_participants.id',
                'tournament_participants.user_id',
                'tournament_participants.tournament_id',
                'tournament_participants.payment_method',
                'tournament_participants.payment_reference',
                'tournament_participants.payment_status',
                'tournament_participants.created_at',
                'tournaments.entry_fee',
                'tournaments.host_type',
                'tournaments.host_id',
                'tournaments.tenant_id',
            ])
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    DB::table('tournament_participants')->where('id', $row->id)->update(['fee_due' => $row->entry_fee]);
                    DB::table('tournament_fee_payments')->insert([
                        'tournament_id' => $row->tournament_id,
                        'tournament_participant_id' => $row->id,
                        'payer_id' => $row->user_id,
                        'beneficiary_type' => $row->host_type ?: 'venue',
                        'beneficiary_id' => $row->host_id ?? $row->tenant_id,
                        'amount' => $row->entry_fee,
                        'method' => $row->payment_method ?: 'other',
                        'status' => $row->payment_status === 'paid' ? 'confirmed' : 'pending',
                        'reference_number' => $row->payment_reference,
                        'received_at' => $row->created_at ?? now(),
                        'created_at' => $row->created_at ?? now(),
                        'updated_at' => now(),
                    ]);
                }
            }, 'tournament_participants.id', 'id');
    }
};
