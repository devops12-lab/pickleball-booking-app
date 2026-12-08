<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Isolates the backend Blade Sysadmin Panel (/sysadmin/*) onto its own session
 * cookie and cookie path so signing in or out of /sysadmin never collides with
 * or logs out an Admin (or any other user) signed into the CourtFlex SPA.
 *
 * Must be prepended ahead of StartSession and EncryptCookies in bootstrap/app.php.
 */
class UseSysadminSession
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('sysadmin', 'sysadmin/*')) {
            $sysadminCookie = (string) config('session.sysadmin_cookie', 'courtflex-sysadmin-session');
            if (config('session.cookie') !== $sysadminCookie || config('session.path') !== '/sysadmin') {
                config([
                    'session.cookie' => $sysadminCookie,
                    'session.path' => '/sysadmin',
                ]);
                if (app()->resolved('session')) {
                    app('session')->forgetDrivers();
                }
            }
        }

        return $next($request);
    }
}
