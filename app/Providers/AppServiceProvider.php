<?php

namespace App\Providers;

use App\Services\Mail\MailDeliveryLogger;
use App\Services\Mail\MailProviderConfigValidator;
use App\Services\Mail\MailProviderHealthMonitor;
use App\Services\Mail\ResilientFailoverTransport;
use App\Services\Mail\SmtpErrorClassifier;
use App\Services\Sysadmin\SystemConfigService;
use App\Services\TenantContextService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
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
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Model::shouldBeStrict(! $this->app->isProduction());

        $this->app->make(SystemConfigService::class)->applyRuntimeOverrides();

        $this->configureProductionUrl();
        $this->configureRateLimiting();
        $this->configureMailFailoverTransport();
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
        // General API Rate Limiter: 120/min authenticated, 60/min unauthenticated
        RateLimiter::for('api', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(120)->by((string) $request->user()->id)
                : Limit::perMinute(60)->by($request->ip());
        });

        // Public API Rate Limiter: 60 requests/minute
        RateLimiter::for('public-api', function (Request $request) {
            return Limit::perMinute(60)->by($request->ip());
        });

        // Auth Login: 5 attempts/minute per email & IP
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Auth Registration: 5 requests/minute per IP
        RateLimiter::for('register', function (Request $request) {
            return Limit::perMinute(5)->by($request->ip());
        });

        // Forgot Password: 3 requests/minute per email & IP
        RateLimiter::for('forgot-password', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(3)->by($email.'|'.$request->ip());
        });

        // Password Reset: 5 requests/minute per email & IP
        RateLimiter::for('password-reset', function (Request $request) {
            $email = strtolower((string) $request->input('email', ''));

            return Limit::perMinute(5)->by($email.'|'.$request->ip());
        });

        // Email Verification: 5 requests/minute per user or IP
        RateLimiter::for('email-verification', function (Request $request) {
            return Limit::perMinute(5)->by($request->user()?->id ? (string) $request->user()->id : $request->ip());
        });

        // Resource Creation: 30 requests/minute authenticated, 10 requests/minute unauthenticated
        RateLimiter::for('resource-creation', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(30)->by((string) $request->user()->id)
                : Limit::perMinute(10)->by($request->ip());
        });

        // Sensitive Operations: 10 requests/minute authenticated, 5 requests/minute unauthenticated
        RateLimiter::for('sensitive', function (Request $request) {
            return $request->user()
                ? Limit::perMinute(10)->by((string) $request->user()->id)
                : Limit::perMinute(5)->by($request->ip());
        });
    }
}
