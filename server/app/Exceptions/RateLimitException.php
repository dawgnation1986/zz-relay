<?php

namespace App\Exceptions;

class RateLimitException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $retryAfter = 60,
        public readonly string $limitType = 'rpm'
    ) {
        parent::__construct($message);
    }
}
