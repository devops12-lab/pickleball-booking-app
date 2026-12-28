<?php

namespace App\Services\Sync;

use RuntimeException;

/** A reviewed change that CourtFlex still won't accept; its attempt is rolled back. */
class RetryRefused extends RuntimeException {}
