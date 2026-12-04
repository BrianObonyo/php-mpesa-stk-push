<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

final class RateLimitExceededException extends RuntimeException
{
    public function __construct(private readonly int $retryAfterSeconds)
    {
        parent::__construct('Too many requests.');
    }

    public function retryAfterSeconds(): int
    {
        return $this->retryAfterSeconds;
    }
}
