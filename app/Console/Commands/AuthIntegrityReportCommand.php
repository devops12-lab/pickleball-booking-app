<?php

namespace App\Console\Commands;

use App\Support\Compat\Contract;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Lists accounts that could have trouble signing up or signing in. It only
 * reads: nothing is changed, merged or deleted. Shows account ids, never
 * emails, password hashes or other personal details.
 *
 * Each finding names what a correction would be, so it can be reviewed and
 * approved before anyone changes production data.
 */
class AuthIntegrityReportCommand extends Command
{
    protected $signature = 'auth:integrity-report
        {--json : Print the findings as JSON}
        {--ids=10 : Account ids to show per finding}';

    protected $description = 'Read-only report of accounts with sign-up or sign-in data problems';

    /** @var list<string> */
    private const STATUSES = ['active', 'suspended', 'pending', 'deleted'];

    /** @var list<string> */
    private const STAFF_ROLES = ['manager', 'frontdesk', 'scorer'];

    public function handle(): int
    {
        $findings = collect([
            $this->finding('email_not_normalized', 'Email has capitals or spaces around it',
                'Store it trimmed and lower-case (after checking no other account has that address).',
                DB::table('users')->whereRaw($this->differsByCase())->pluck('id')),
            $this->finding('email_duplicate_ignoring_case', 'Two or more accounts share an email when case is ignored',
                'Decide which account is kept with the person; never merge automatically.',
                $this->duplicateEmails()),
            $this->finding('gender_unrecognized', 'Stored gender is not male or female (the apps read it as "not set")',
                'Ask the player to choose again, or set it from a value they gave.',
                DB::table('users')->whereNotNull('gender')->get(['id', 'gender'])
                    ->filter(fn (object $row): bool => $row->gender !== Contract::normalizeGender($row->gender))
                    ->pluck('id')),
            $this->finding('status_unrecognized', 'Account status is not active, suspended, pending or deleted',
                'Set the status the account should have.',
                DB::table('users')->whereNotIn('account_status', self::STATUSES)->pluck('id')),
            $this->finding('password_hash_unrecognized', 'Password is not stored as a bcrypt or Argon2 hash',
                'Send the person a reset link; never set a password for them.',
                DB::table('users')->where(fn ($q) => $q
                    ->whereNull('password')
                    ->orWhere(fn ($hash) => $hash
                        ->where('password', 'not like', '$2y$%')
                        ->where('password', 'not like', '$2b$%')
                        ->where('password', 'not like', '$argon2%')))
                    ->pluck('id')),
            $this->finding('staff_role_unrecognized', 'Venue staff role is not manager, front desk or scorer (they get front-desk access)',
                'Set the staff role the owner intended.',
                DB::table('tenant_users')
                    ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
                    ->where('roles.name', 'staff')
                    ->where(fn ($q) => $q->whereNull('tenant_users.staff_role')->orWhereNotIn('tenant_users.staff_role', self::STAFF_ROLES))
                    ->pluck('tenant_users.user_id')),
            $this->finding('player_without_profile', 'Active account with no role anywhere and no player profile',
                'The player app asks them to finish setting up; check the sign-up that made it.',
                DB::table('users')
                    ->where('account_status', 'active')
                    ->whereNull('organizer_status')
                    ->whereNotExists(fn ($q) => $q->from('tenant_users')->whereColumn('tenant_users.user_id', 'users.id'))
                    ->whereNotExists(fn ($q) => $q->from('player_profiles')->whereColumn('player_profiles.user_id', 'users.id'))
                    ->pluck('id')),
            $this->finding('owner_venue_without_plan', 'Venue owner whose venue has no subscription or trial',
                'The owner portal shows "no plan yet"; set one up if the venue should have it.',
                DB::table('tenant_users')
                    ->join('roles', 'roles.id', '=', 'tenant_users.role_id')
                    ->join('tenants', 'tenants.id', '=', 'tenant_users.tenant_id')
                    ->where('roles.name', 'owner')
                    ->where('tenants.slug', '<>', 'platform-admin')
                    ->whereNotExists(fn ($q) => $q->from('tenant_subscriptions')->whereColumn('tenant_subscriptions.tenant_id', 'tenants.id'))
                    ->pluck('tenant_users.user_id')),
            $this->finding('unverified_over_a_day', 'Email never verified, account older than a day',
                'Often a code that went to spam: resend from Admin → Users, or verify after checking.',
                DB::table('users')->whereNull('email_verified_at')->where('account_status', 'active')
                    ->where('created_at', '<', now()->subDay())->pluck('id')),
            $this->finding('organizer_waiting', 'Organizer application waiting for approval',
                'Review in Admin → Organizer requests; they cannot sign in until then.',
                DB::table('users')->where('organizer_status', 'pending')->pluck('id')),
        ]);

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'users' => DB::table('users')->count(),
                'findings' => $findings->values(),
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Sign-up and sign-in integrity report. Nothing was changed.');
        $this->line('Accounts: '.DB::table('users')->count());
        $this->newLine();
        $this->table(['Finding', 'Accounts', 'Example ids', 'What a correction would be'], $findings->map(fn (array $row): array => [
            $row['title'],
            $row['count'],
            implode(', ', $row['example_ids']) ?: '—',
            $row['correction'],
        ])->all());

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, mixed>  $ids
     * @return array{key: string, title: string, count: int, example_ids: list<int>, correction: string}
     */
    private function finding(string $key, string $title, string $correction, Collection $ids): array
    {
        $ids = $ids->map(fn (mixed $id): int => (int) $id)->unique()->values();

        return [
            'key' => $key,
            'title' => $title,
            'count' => $ids->count(),
            'example_ids' => $ids->take(max(0, (int) $this->option('ids')))->all(),
            'correction' => $correction,
        ];
    }

    /** MySQL compares text without case, so compare the bytes there. */
    private function differsByCase(): string
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)
            ? 'cast(email as binary) <> cast(lower(trim(email)) as binary)'
            : 'email <> lower(trim(email))';
    }

    /**
     * @return Collection<int, int>
     */
    private function duplicateEmails(): Collection
    {
        $groups = DB::table('users')
            ->selectRaw('lower(trim(email)) as normalized')
            ->groupByRaw('lower(trim(email))')
            ->havingRaw('count(*) > 1')
            ->pluck('normalized');

        return $groups->isEmpty()
            ? collect()
            : DB::table('users')->whereIn(DB::raw('lower(trim(email))'), $groups->all())->pluck('id');
    }
}
