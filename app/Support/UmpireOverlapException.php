<?php

namespace App\Support;

use RuntimeException;

/**
 * The umpire already has a court at that time. The host can confirm and assign
 * them anyway. The message is safe to show to users.
 */
class UmpireOverlapException extends RuntimeException {}
