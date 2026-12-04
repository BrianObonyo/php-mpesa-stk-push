<?php

declare(strict_types=1);

namespace App\Repositories;

use RuntimeException;

/** Another request already stored a payment under the same idempotency key. */
final class DuplicateIdempotencyKeyException extends RuntimeException {}
