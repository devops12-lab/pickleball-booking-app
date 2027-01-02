<?php

namespace App\Exceptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

class SubscriptionLimitExceededException extends HttpException
{
    public function __construct(
        public readonly string $resourceType,
        public readonly int $currentCount,
        public readonly ?int $limit
    ) {
        $message = match (true) {
            $resourceType === 'staff' && ! $limit => 'Your plan doesn\'t include staff accounts right now. Choose or renew a plan first.',
            $resourceType === 'staff' => "Your plan allows {$limit} staff accounts, and you have {$currentCount}. Change plan or remove someone first.",
            default => "Your subscription plan allows a maximum of {$limit} {$resourceType}(s). You currently have {$currentCount}.",
        };

        parent::__construct(403, $message);
    }
}
