<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

test('trusted proxies resolve forwarded client ip and scheme when configured', function () {
    Route::get('/_test/proxy-inspect', function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]);
    });

    config(['trustedproxy.proxies' => '*']);

    $response = $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.5',
    ])->withHeaders([
        'X-Forwarded-For' => '203.0.113.42',
        'X-Forwarded-Proto' => 'https',
    ])->get('/_test/proxy-inspect');

    $response->assertOk()->assertExactJson([
        'ip' => '203.0.113.42',
        'secure' => true,
    ]);
});

test('forwarded headers are ignored when trusted proxies are not configured', function () {
    Route::get('/_test/proxy-inspect-untrusted', function (Request $request) {
        return response()->json([
            'ip' => $request->ip(),
            'secure' => $request->isSecure(),
        ]);
    });

    config(['trustedproxy.proxies' => null]);

    $response = $this->withServerVariables([
        'REMOTE_ADDR' => '172.18.0.5',
    ])->withHeaders([
        'X-Forwarded-For' => '203.0.113.42',
        'X-Forwarded-Proto' => 'https',
    ])->get('/_test/proxy-inspect-untrusted');

    $response->assertOk()->assertExactJson([
        'ip' => '172.18.0.5',
        'secure' => false,
    ]);
});
