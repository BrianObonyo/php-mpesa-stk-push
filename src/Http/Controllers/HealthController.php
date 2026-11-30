<?php

declare(strict_types=1);

namespace App\\Http\\Controllers;

use App\\Support\\JsonResponse;

final class HealthController
{
    public function show(): void
    {
        JsonResponse::send([
            'status' => 'ok',
            'application' => $_ENV['APP_NAME'] ?? 'PHP M-Pesa STK Push',
            'environment' => $_ENV['APP_ENV'] ?? 'local',
        ]);
    }
}
