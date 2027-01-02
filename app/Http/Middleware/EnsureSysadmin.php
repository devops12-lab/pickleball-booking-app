<?php

namespace App\Http\Middleware;

/**
 * The sysadmin role check, run before route records are looked up (see the
 * priority in bootstrap/app.php) so nobody else learns which records exist.
 */
class EnsureSysadmin extends EnsureRole {}
