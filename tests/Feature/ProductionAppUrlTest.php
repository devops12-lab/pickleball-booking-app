<?php

use App\Providers\AppServiceProvider;
use Illuminate\Support\Facades\URL;

test('production environment enforces APP_URL as the base url and https scheme', function (): void {
    $originalEnv = app()->environment();
    $originalUrl = config('app.url');
    $originalConnection = config('database.default');

    try {
        app()->detectEnvironment(fn (): string => 'production');
        config([
            'app.url' => 'https://api.courtflex.com/',
            // Production refuses to start on SQLite, which the tests use.
            'database.default' => 'mysql',
            'api-docs.enabled' => true,
            'api-docs.base_url' => null,
            'api-docs.cache.enabled' => false,
        ]);

        (new AppServiceProvider(app()))->boot();
        config(['database.default' => $originalConnection]);

        expect(url('/api/v1/public/app-config'))->toBe('https://api.courtflex.com/api/v1/public/app-config')
            ->and(route('api-docs'))->toBe('https://api.courtflex.com/docs-api-endpoints');

        $this->get('/docs-api-endpoints')
            ->assertOk()
            ->assertSee('https://api.courtflex.com/api/v1');
    } finally {
        URL::forceRootUrl(null);
        URL::forceScheme(null);
        app()->detectEnvironment(fn (): string => $originalEnv);
        config(['app.url' => $originalUrl, 'database.default' => $originalConnection]);
    }
});

test('non-production environments do not force APP_URL over the incoming request host', function (): void {
    config([
        'app.url' => 'https://api.courtflex.com',
        'api-docs.enabled' => true,
        'api-docs.base_url' => null,
        'api-docs.cache.enabled' => false,
    ]);

    (new AppServiceProvider(app()))->boot();

    $this->get('http://local-dev.test:9000/docs-api-endpoints')
        ->assertOk()
        ->assertSee('http://local-dev.test:9000/api/v1');
});
