<?php

declare(strict_types=1);

namespace App\Auth;

use RuntimeException;

/** Deliberately vague: callers must not learn why authentication failed. */
final class AuthenticationException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Unauthorized');
    }
}
