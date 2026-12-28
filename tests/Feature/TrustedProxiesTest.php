<?php

use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;

/** The visitor's address as the app sees it, using the setting from the Docker example file. */
function visitorAddressBehind(string $forwardedFor): ?string
{
    preg_match('/^TRUSTED_PROXIES=(.+)$/m', (string) file_get_contents(base_path('.env.docker.example')), $setting);
    config(['trustedproxy.proxies' => trim($setting[1])]);

    $request = Request::create('/', 'GET', server: [
        'REMOTE_ADDR' => '172.18.0.1',
        'HTTP_X_FORWARDED_FOR' => $forwardedFor,
    ]);

    return (new TrustProxies)->handle($request, fn (Request $request): ?string => $request->ip());
}

afterEach(fn () => Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR));

test('visitors keep their own address, so they do not share one rate limit', function (string $forwardedFor): void {
    expect(visitorAddressBehind($forwardedFor))->toBe('203.0.113.9');
})->with([
    'through one proxy' => '203.0.113.9, 172.18.0.1',
    'through two proxies' => '203.0.113.9, 172.20.0.5, 172.18.0.1',
    'with an address the visitor made up' => '1.2.3.4, 203.0.113.9, 172.20.0.5, 172.18.0.1',
]);
