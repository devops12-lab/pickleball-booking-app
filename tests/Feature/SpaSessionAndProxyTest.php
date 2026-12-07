<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Config::set('cors.allowed_origins', [
        'https://courtflex.online',
        'https://www.courtflex.online',
        'https://api.courtflex.online',
    ]);
    Config::set('cors.supports_credentials', true);
    Config::set('sanctum.stateful', [
        'courtflex.online',
        'www.courtflex.online',
        'api.courtflex.online',
    ]);
});

describe('SPA Session, Cache-Control, and Proxy Hardening', function (): void {
    test('sanctum csrf-cookie endpoint returns strict no-store and Vary headers', function (): void {
        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Accept' => 'application/json',
        ])->get('/sanctum/csrf-cookie');

        $response->assertNoContent()
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0')
            ->assertHeader('Access-Control-Allow-Origin', 'https://courtflex.online')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        expect($cacheControl)
            ->toContain('no-store')
            ->toContain('no-cache')
            ->toContain('must-revalidate')
            ->toContain('private');

        $vary = strtolower((string) $response->headers->get('Vary'));
        expect($vary)
            ->toContain('origin')
            ->toContain('cookie');
    });

    test('API responses return strict no-store and Vary headers', function (): void {
        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Accept' => 'application/json',
        ])->getJson('/api/v1/public/facilities');

        $response->assertOk()
            ->assertHeader('Pragma', 'no-cache')
            ->assertHeader('Expires', '0');

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control'));
        expect($cacheControl)
            ->toContain('no-store')
            ->toContain('private');

        $vary = strtolower((string) $response->headers->get('Vary'));
        expect($vary)
            ->toContain('origin')
            ->toContain('cookie');
    });

    test('sanctum csrf-cookie expires legacy host-only cookies when a shared parent session domain is configured', function (): void {
        Config::set('session.domain', '.courtflex.online');
        Config::set('session.cookie', 'courtflex-session');
        Config::set('session.secure', true);
        Config::set('session.same_site', 'lax');

        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Accept' => 'application/json',
        ])->get('https://api.courtflex.online/sanctum/csrf-cookie');

        $response->assertNoContent();

        $cookies = $response->headers->getCookies();

        $sharedXsrf = collect($cookies)->first(
            fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN' && $cookie->getDomain() === '.courtflex.online'
        );
        $expiredHostXsrf = collect($cookies)->first(
            fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN' && $cookie->getDomain() === null
        );
        $sharedSession = collect($cookies)->first(
            fn ($cookie): bool => $cookie->getName() === 'courtflex-session' && $cookie->getDomain() === '.courtflex.online'
        );
        $expiredHostSession = collect($cookies)->first(
            fn ($cookie): bool => $cookie->getName() === 'courtflex-session' && $cookie->getDomain() === null
        );

        expect($sharedXsrf)->not->toBeNull()
            ->and($sharedXsrf->getValue())->not->toBeEmpty()
            ->and($expiredHostXsrf)->not->toBeNull()
            ->and($expiredHostXsrf->getExpiresTime())->toBeLessThanOrEqual(1)
            ->and($sharedSession)->not->toBeNull()
            ->and($expiredHostSession)->not->toBeNull()
            ->and($expiredHostSession->getExpiresTime())->toBeLessThanOrEqual(1);
    });

    test('sanctum csrf-cookie does not emit host-only cleanup cookies when session domain is null', function (): void {
        Config::set('session.domain', null);
        Config::set('session.cookie', 'courtflex-session');

        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Accept' => 'application/json',
        ])->get('https://api.courtflex.online/sanctum/csrf-cookie');

        $response->assertNoContent();

        $xsrfCookies = collect($response->headers->getCookies())
            ->filter(fn ($cookie): bool => $cookie->getName() === 'XSRF-TOKEN');

        expect($xsrfCookies)->toHaveCount(1)
            ->and($xsrfCookies->first()->getValue())->not->toBeEmpty();
    });

    test('trusted proxy configuration resolves forwarded HTTPS scheme and client IP', function (): void {
        Config::set('trustedproxy.proxies', '*');

        Route::middleware('api')->get('/api/v1/_test-proxy-check', function (Request $request) {
            return response()->json([
                'secure' => $request->isSecure(),
                'ip' => $request->ip(),
            ]);
        });

        $response = $this->withServerVariables([
            'REMOTE_ADDR' => '172.18.0.5',
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.42',
        ])->getJson('/api/v1/_test-proxy-check');

        $response->assertOk()
            ->assertJson([
                'secure' => true,
                'ip' => '203.0.113.42',
            ]);
    });

    test('CSRF token mismatch on API routes returns standard 419 JSON envelope with CORS headers', function (): void {
        Route::middleware('api')->post('/api/v1/_test-csrf-mismatch', function (): void {
            throw new TokenMismatchException('CSRF token mismatch.');
        });

        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Accept' => 'application/json',
        ])->postJson('/api/v1/_test-csrf-mismatch');

        $response->assertStatus(419)
            ->assertHeader('Access-Control-Allow-Origin', 'https://courtflex.online')
            ->assertHeader('Access-Control-Allow-Credentials', 'true')
            ->assertJson([
                'success' => false,
                'errors' => [],
            ])
            ->assertJsonStructure(['success', 'message', 'errors']);
    });

    test('pre-auth registration check-email works from stateful origin without a prior CSRF cookie (e.g. Messenger WebView)', function (): void {
        $response = $this->withHeaders([
            'Origin' => 'https://courtflex.online',
            'Referer' => 'https://courtflex.online/register',
            'Accept' => 'application/json',
        ])->postJson('/api/v1/auth/register/check-email', [
            'email' => 'new.messenger.player@example.com',
        ]);

        expect($response->getStatusCode())->not->toBe(419);
    });
});
