<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;

/** A request cannot be (re)played; carries the HTTP status to answer with. */
final class IdempotencyException extends RuntimeException
{
    public function __construct(string $message, private readonly int $httpStatus)
    {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }
}
