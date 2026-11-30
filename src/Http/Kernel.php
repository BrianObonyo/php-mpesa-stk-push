<?php

declare(strict_types=1);

namespace App\\Http;

use App\\Http\\Controllers\\HealthController;
use App\\Http\\Controllers\\MpesaCallbackController;
use App\\Support\\JsonResponse;

final class Kernel
{
    public function handle(string $method, string $path): void
    {
        if ($method === 'GET' && ($path === '/' || $path === '/health')) {
            (new HealthController())->show();
            return;
        }

        if ($method === 'POST' && $path === '/api/v1/mpesa/callback') {
            (new MpesaCallbackController())->receive();
            return;
        }

        JsonResponse::send(['error' => 'Not found'], 404);
    }
}
