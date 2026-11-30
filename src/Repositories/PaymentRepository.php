<?php

declare(strict_types=1);

namespace App\\Repositories;

use PDO;

final class PaymentRepository
{
    public function __construct(private readonly PDO $database)
    {
    }

    // TODO: add parameterized persistence methods and transaction-safe updates.
}
