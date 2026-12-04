<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Throwable;

/** Raised when Daraja answers with a non-2xx HTTP status. */
final class DarajaException extends RuntimeException
{
    public function __construct(
        string $message,
        private readonly int $httpStatus,
        private readonly ?string $errorCode = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    /** Daraja answers an STK Query with an error while the customer is still deciding. */
    public function isTransactionStillProcessing(): bool
    {
        return stripos($this->getMessage(), 'being processed') !== false;
    }
}
