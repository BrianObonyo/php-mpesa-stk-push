<?php

declare(strict_types=1);

namespace App\Auth;

/** An authenticated API client (a merchant / integrating application). */
final class ApiClient
{
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $keyPrefix,
    ) {}

    /** @param array<string, mixed> $payment a row from the payments table */
    public function owns(array $payment): bool
    {
        return (int) ($payment['client_id'] ?? 0) === $this->id;
    }
}
