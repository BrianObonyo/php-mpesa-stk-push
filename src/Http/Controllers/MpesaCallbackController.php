<?php

declare(strict_types=1);

namespace App\\Http\\Controllers;

use App\\Support\\JsonResponse;

final class MpesaCallbackController
{
    public function receive(): void
    {
        // TODO: parse, validate, correlate, and idempotently persist Daraja callback.
        // Do not trust callback fields until the transaction correlation rules exist.
        JsonResponse::send([
            'message' => 'Callback handler scaffold; processing is not implemented.',
        ], 501);
    }
}
