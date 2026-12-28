<?php

namespace App\Providers;

use App\Models\Booking;
use App\Models\Club;
use App\Models\Court;
use App\Models\GameMatch;
use App\Models\NotificationPreference;
use App\Models\OpenPlayMatch;
use App\Models\OpenPlayParticipant;
use App\Models\OpenPlayQualificationSnapshot;
use App\Models\OpenPlaySession;
use App\Models\OpenPlayTeam;
use App\Models\PlayerProfile;
use App\Models\SubscriptionInvoice;
use App\Models\TenantSubscription;
use App\Models\Tournament;
use App\Models\TournamentMatch;
use App\Models\User;
use App\Models\UserSuspension;
use App\Observers\AccountEmailObserver;
use App\Observers\BookingObserver;
use App\Observers\EventNoticeObserver;
use App\Observers\SyncModelObserver;
use App\Observers\UmpireEventObserver;
use App\Services\ErrorLogService;
use App\Services\Mail\MailDeliveryLogger;
use App\Services\Mail\MailProviderConfigValidator;
use App\Services\Mail\MailProviderHealthMonitor;
use App\Services\Mail\ResilientFailoverTransport;
use App\Services\Mail\SmtpErrorClassifier;
use App\Services\Sysadmin\SystemConfigService;
use App\Services\TenantContextService;
use App\Support\Database\ProductionDatabaseGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Database\ConcurrencyErrorDetector as ConcurrencyErrorDetectorContract;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Translation\Translator;
use Symfony\Component\Mailer\Transport\TransportInterface;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(TenantContextService::class, function () {
            return new TenantContextService;
        });

        // SQLite on Windows reports a short file lock as "unable to open
        // database file". Treat it as a concurrency error so transactions retry.
        $this->app->bind(ConcurrencyErrorDetectorContract::class, function () {
            return new class extends ConcurrencyErrorDetector
            {
                public function causedByConcurrencyError(\Throwable $e): bool
                {
                    return parent::causedByConcurrencyError($e)
                        || str_contains($e->getMessage(), 'unable to open database file');
                }
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->assertProductionUsesServerDatabase();

        $this->app->make(SystemConfigService::class)->applyRuntimeOverrides();

        $this->configureProductionUrl();
        $this->configureSqliteRuntimePragmas();
        $this->configureRateLimiting();
        $this->configureMailFailoverTransport();
        $this->configureErrorLogCapture();
        $this->configureSyncChangeTracking();
        $this->configureUmpireAssignments();
        $this->configureEventBookings();
        $this->configurePlainValidationMessages();
    }

    /**
     * Laravel's "The selected x is invalid." doesn't say what to do next.
     * The framework's own lines load first, so only these ones change.
     */
    protected function configurePlainValidationMessages(): void
    {
        $this->app->afterResolving('translator', function (Translator $translator): void {
            $translator->load('*', 'validation', 'en');
            $translator->addLines([
                'validation.exists' => 'That :attribute is no longer available. Choose another one.',
                'validation.in' => 'Choose one of the listed options for :attribute.',
                'validation.enum' => 'Choose one of the listed options for :attribute.',
                'validation.regex' => "Check the :attribute. It isn't in the right format.",
                'validation.uuid' => "Check the :attribute. It isn't in the right format.",
                'validation.date_format' => "Check the :attribute. It isn't in the right format.",
                'validation.uploaded' => "The :attribute couldn't be uploaded. It may be too large. Try a smaller file.",
            ], 'en');
        });
    }

    /**
     * On Windows SQLite (local dev only), file-backed temp/savepoint journals
     * can fail with SQLITE_CANTOPEN (error 14) during nested transactions.
     * Keep temp_store in memory so savepoints never touch disk temp files.
     */
    protected function configureSqliteRuntimePragmas(): void
    {
        if (config('database.default') !== 'sqlite') {
            return;
        }

        try {
            $connection = DB::connection('sqlite');
            if ($connection->getDriverName() === 'sqlite') {
                $connection->statement('PRAGMA temp_store = MEMORY');
                $connection->statement('PRAGMA busy_timeout = 15000');
            }
        } catch (\Throwable) {
            // Skip during build/package discovery when DB is not initialized yet.
        }
    }

    /**
     * Observe synchronizable domain models so online write paths append to
     * `sync_change_logs` whenever `COURTFLEX_SYNC_TRACKING_ENABLED` is true.
     */
    protected function configureSyncChangeTracking(): void
    {
        $models = [
            Booking::class,
            GameMatch::class,
            OpenPlaySession::class,
            OpenPlayParticipant::class,
            OpenPlayMatch::class,
            OpenPlayTeam::class,
            Tournament::class,
            TournamentMatch::class,
            Court::class,
            Club::class,
            PlayerProfile::class,
            NotificationPreference::class,
        ];

        foreach ($models as $modelClass) {
            $modelClass::observe(SyncModelObserver::class);
        }
    }

    /**
     * Umpire assignments end with their event and follow its schedule.
     */
    protected function configureUmpireAssignments(): void
    {
        OpenPlaySession::observe(UmpireEventObserver::class);
        Tournament::observe(UmpireEventObserver::class);

        foreach ([OpenPlaySession::class, Tournament::class, OpenPlayMatch::class, OpenPlayQualificationSnapshot::class] as $modelClass) {
            $modelClass::observe(EventNoticeObserver::class);
        }
    }

    /**
     * An organizer's event follows the court bookings it is played on.
     */
    protected function configureEventBookings(): void
    {
        Booking::observe(BookingObserver::class);

        // Account emails: welcome, password changed, suspension and the venue's subscription.
        foreach ([User::class, PlayerProfile::class, UserSuspension::class, TenantSubscription::class, SubscriptionInvoice::class] as $modelClass) {
            $modelClass::observe(AccountEmailObserver::class);
        }
    }

    /**
     * SQLite is for local development only. A production boot must point at a
     * server database so a stray .env copy cannot silently lose data.
     */
    protected function assertProductionUsesServerDatabase(): void
    {
        $argv = $_SERVER['argv'] ?? [];

        // A Docker build runs Composer, which boots `artisan package:discover`
        // before the container has its DB_* values and with SQLite by default.
        // That step never opens the database, so the check waits for the real
        // boot instead of failing the image build.
        if (is_array($argv) && ProductionDatabaseGuard::isComposerAutoloadStep($argv)) {
            return;
        }

        $connection = (string) config('database.default');
        $driver = config("database.connections.{$connection}.driver");

        ProductionDatabaseGuard::assertSafe(
            (string) $this->app->environment(),
            is_string($driver) ? $driver : null,
        );
    }

    /**
     * Feed error-severity log writes (Log::error and above) into the unified
     * `error_logs` store alongside captured exceptions and frontend reports.
     */
    protected function configureErrorLogCapture(): void
    {
        Log::listen(function (MessageLogged $event): void {
            app(ErrorLogService::class)->captureLogEntry($event);
        });
    }

    /**
     * Register the resilient SMTP failover transport (Mailtrap -> Mailjet) with
     * config validation, error classification, health monitoring, and logging.
     */
    protected function configureMailFailoverTransport(): void
    {
        Mail::extend('failover', function (array $config): ResilientFailoverTransport {
            /** @var list<string> $mailers */
            $mailers = array_values(array_filter(
                array_map(
                    static fn (mixed $name): string => is_string($name) ? trim($name) : '',
                    (array) ($config['mailers'] ?? []),
                ),
                static fn (string $name): bool => $name !== '',
            ));

            /** @var MailManager $mailManager */
            $mailManager = $this->app->make('mail.manager');

            return new ResilientFailoverTransport(
                mailerNames: $mailers,
                transportResolver: function (string $mailerName) use ($mailManager): TransportInterface {
                    $mailerConfig = config("mail.mailers.{$mailerName}");

                    if (! is_array($mailerConfig)) {
                        throw new \InvalidArgumentException("Mailer [{$mailerName}] is not configured.");
                    }

                    return $mailManager->createSymfonyTransport($mailerConfig);
                },
                validator: $this->app->make(MailProviderConfigValidator::class),
                classifier: $this->app->make(SmtpErrorClassifier::class),
                healthMonitor: $this->app->make(MailProviderHealthMonitor::class),
                logger: $this->app->make(MailDeliveryLogger::class),
                failoverOnAmbiguousTimeout: (bool) config('mail.failover_monitoring.failover_on_ambiguous_timeout', false),
            );
        });
    }

    /**
     * Enforce APP_URL as the canonical base URL (and HTTPS scheme when configured)
     * in production so HTTP requests, reverse proxies, docs portals, and CLI jobs
     * generate consistent URLs.
     */
    protected function configureProductionUrl(): void
    {
        if (! $this->app->isProduction()) {
            return;
        }

        $appUrl = rtrim((string) config('app.url', ''), '/');

        if ($appUrl === '') {
            return;
        }

        URL::forceRootUrl($appUrl);

        if (str_starts_with($appUrl, 'https://')) {
            URL::forceScheme('https');
        }
    }

    /**
     * Configure rate limiters for the API endpoints.
     */
    protected function configureRateLimiting(): void
    {
        // General API Rate Limiter: 240/min authenticated, 180/min per IP unauthenticated
        // (supports multiple concurrent users sharing venue/event Wi-Fi NAT IPs).
        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(240)->by((string) $request->user()->id)
                : Limit::perMinute(180)->by($request->ip());
        });

        // Public API Rate Limiter: 180 requests/minute per IP
        // Live pages refresh by themselves, and everyone at a venue shares one
        // address on its Wi-Fi.
        RateLimiter::for('live-board', function (Request $request) {
            return Limit::perMinute(1200)->by('live:'.$request->ip());
        });

        RateLimiter::for('public-api', function (Request $request) {
            return Limit::perMinute(180)->by($request->ip());
        });

        // Auth Login: 10 attempts/minute per email & IP
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(10)->by($email.'|'.$request->ip()),
                Limit::perMinute(60)->by('login-ip|'.$request->ip()),
            ];
        });

        // Auth Registration: 10 requests/minute per email & IP + 60/min burst per IP
        // so multi-step signups from several players on shared venue Wi-Fi never collide.
        RateLimiter::for('register', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(10)->by($email.'|'.$request->ip()),
                Limit::perMinute(60)->by('register-ip|'.$request->ip()),
            ];
        });

        // Forgot Password: 5 requests/minute per email & IP
        RateLimiter::for('forgot-password', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perMinute(30)->by('forgot-ip|'.$request->ip()),
            ];
        });

        // Password Reset: 10 requests/minute per email & IP
        RateLimiter::for('password-reset', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(10)->by($email.'|'.$request->ip());
        });

        // Email Verification: 15 requests/minute per user or email+IP + 60/min per IP
        RateLimiter::for('email-verification', function (Request $request) {
            if ($request->user()?->id) {
                return Limit::perMinute(15)->by((string) $request->user()->id);
            }

            $identifier = strtolower((string) ($request->input('email') ?? $request->input('verification_id') ?? $request->input('token') ?? ''));

            return [
                Limit::perMinute(15)->by($identifier.'|'.$request->ip()),
                Limit::perMinute(60)->by('verify-ip|'.$request->ip()),
            ];
        });

        // Resource Creation: 60 requests/minute authenticated, 30 requests/minute unauthenticated
        RateLimiter::for('resource-creation', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(60)->by((string) $request->user()->id)
                : Limit::perMinute(30)->by($request->ip());
        });

        // Community feed: slow enough to stop floods, loose enough for real use.
        RateLimiter::for('feed-post', fn (Request $request): array => [
            Limit::perMinute(3)->by('feed-post|'.$request->user()?->id),
            Limit::perDay(20)->by('feed-post-day|'.$request->user()?->id),
        ]);
        RateLimiter::for('feed-comment', fn (Request $request): array => [
            Limit::perMinute(10)->by('feed-comment|'.$request->user()?->id),
            Limit::perHour(100)->by('feed-comment-hour|'.$request->user()?->id),
        ]);
        RateLimiter::for('feed-reaction', fn (Request $request): Limit => Limit::perMinute(60)->by('feed-reaction|'.$request->user()?->id));
        RateLimiter::for('feed-report', fn (Request $request): array => [
            Limit::perMinute(5)->by('feed-report|'.$request->user()?->id),
            Limit::perDay(50)->by('feed-report-day|'.$request->user()?->id),
        ]);

        // Private feedback: enough for real reports, not enough to flood the inbox.
        RateLimiter::for('feedback', fn (Request $request): array => [
            Limit::perHour(5)->by('feedback|'.$request->user()?->id),
            Limit::perDay(15)->by('feedback-day|'.$request->user()?->id),
        ]);

        // Sensitive Operations: 15 requests/minute authenticated, 10 requests/minute unauthenticated
        RateLimiter::for('sensitive', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(15)->by((string) $request->user()->id)
                : Limit::perMinute(10)->by($request->ip());
        });

        // Frontend error ingestion: 20 reports/minute per IP so a crashing
        // client cannot flood the error store, but a burst during a failure
        // storm still gets through.
        RateLimiter::for('error-reporting', function (Request $request) {
            return Limit::perMinute(20)->by($request->ip());
        });

        // Offline synchronization endpoints: 120 requests/minute per authenticated user
        RateLimiter::for('sync', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(120)->by('sync|'.$request->user()->id)
                : Limit::perMinute(30)->by('sync-ip|'.$request->ip());
        });
    }
}
