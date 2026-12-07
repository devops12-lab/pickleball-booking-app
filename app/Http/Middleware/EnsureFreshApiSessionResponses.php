<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Prevents browsers, reverse proxies, and CDNs from caching Sanctum CSRF
 * handshakes or API responses, and expires legacy host-only cookies when
 * the application uses a shared parent session domain (e.g. .courtflex.online).
 */
class EnsureFreshApiSessionResponses
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $request->is('api/*', 'sanctum/csrf-cookie')) {
            return $response;
        }

        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        $this->appendVaryHeaders($response, ['Origin', 'Cookie']);

        if ($request->is('sanctum/csrf-cookie', 'api/v1/auth/logout')) {
            $this->expireShadowedHostCookies($request, $response);
        }

        return $response;
    }

    /**
     * Append header names to the Vary response header without duplicating existing values.
     *
     * @param  list<string>  $headers
     */
    private function appendVaryHeaders(Response $response, array $headers): void
    {
        $existing = array_values(array_filter(array_map(
            static fn (string $value): string => trim($value),
            explode(',', (string) $response->headers->get('Vary', '')),
        )));

        $lowerExisting = array_map('strtolower', $existing);

        foreach ($headers as $header) {
            if (! in_array(strtolower($header), $lowerExisting, true)) {
                $existing[] = $header;
                $lowerExisting[] = strtolower($header);
            }
        }

        $response->headers->set('Vary', implode(', ', $existing));
    }

    /**
     * When sessions use a shared parent domain (e.g. .courtflex.online) while the API
     * is served on a subdomain (e.g. api.courtflex.online), expire any legacy host-only
     * XSRF-TOKEN or session cookies that would otherwise shadow the shared-domain cookies.
     */
    private function expireShadowedHostCookies(Request $request, Response $response): void
    {
        $sessionDomain = config('session.domain');

        if (! is_string($sessionDomain)) {
            return;
        }

        $normalizedDomain = ltrim(strtolower(trim($sessionDomain)), '.');
        $requestHost = strtolower($request->getHost());

        if (
            $normalizedDomain === ''
            || $requestHost === $normalizedDomain
            || ! str_ends_with($requestHost, '.'.$normalizedDomain)
        ) {
            return;
        }

        $path = (string) config('session.path', '/');
        $secure = (bool) config('session.secure', false);
        $sameSite = config('session.same_site', 'lax');
        $sameSiteValue = is_string($sameSite) && $sameSite !== '' ? $sameSite : null;
        $sessionCookieName = (string) config('session.cookie', 'laravel-session');

        $response->headers->setCookie(new Cookie(
            name: 'XSRF-TOKEN',
            value: '',
            expire: 1,
            path: $path,
            domain: null,
            secure: $secure,
            httpOnly: false,
            raw: false,
            sameSite: $sameSiteValue,
        ));

        $response->headers->setCookie(new Cookie(
            name: $sessionCookieName,
            value: '',
            expire: 1,
            path: $path,
            domain: null,
            secure: $secure,
            httpOnly: (bool) config('session.http_only', true),
            raw: false,
            sameSite: $sameSiteValue,
        ));
    }
}
