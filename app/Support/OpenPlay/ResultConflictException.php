<?php

namespace App\Support\OpenPlay;

use RuntimeException;

/**
 * A result was sent for a match that already has a different final result,
 * or can no longer have one. The message is safe to show to users.
 */
class ResultConflictException extends RuntimeException {}
