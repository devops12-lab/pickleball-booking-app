<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

it('applies defense-in-depth security headers to API responses', function (): void {
    $response = $this->getJson('/api/v1/sync/status');

    $response->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('X-Permitted-Cross-Domain-Policies', 'none')
        ->assertHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'");
});

it('enforces rate limiting on every api/v1 route', function (): void {
    $unthrottled = [];

    foreach (Route::getRoutes() as $route) {
        $uri = $route->uri();
        if (! str_starts_with($uri, 'api/v1/')) {
            continue;
        }

        $middleware = $route->gatherMiddleware();
        $hasThrottle = collect($middleware)->contains(
            static fn (mixed $item): bool => is_string($item) && str_contains($item, 'throttle')
        );

        if (! $hasThrottle) {
            $unthrottled[] = implode('|', $route->methods()).' '.$uri;
        }
    }

    expect($unthrottled)->toBe([]);
});

it('returns structured 401 JSON without leaking stack traces on protected endpoints', function (): void {
    $response = $this->getJson('/api/v1/sync/status');

    $response->assertUnauthorized()
        ->assertJsonStructure(['success', 'message'])
        ->assertJsonPath('success', false);

    expect($response->json())->not->toHaveKey('trace');
    expect($response->json())->not->toHaveKey('exception');
});
