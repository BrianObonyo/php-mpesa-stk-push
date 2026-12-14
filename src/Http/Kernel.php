<?php

declare(strict_types=1);

namespace App\Http;

use App\Http\Controllers\HealthController;
use App\Http\Controllers\MpesaCallbackController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\StkPushController;
use App\Support\JsonResponse;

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

        if ($method === 'POST' && $path === '/api/v1/payments/stk-push') {
            (new StkPushController())->receive();
            return;
        }

        if ($method === 'GET' && str_starts_with($path, '/api/v1/payments/')) {
            $publicId = rawurldecode(substr($path, strlen('/api/v1/payments/')));
            if ($publicId !== '' && !str_contains($publicId, '/')) {
                (new PaymentController())->show($publicId);
                return;
            }
        }

        JsonResponse::send(['error' => 'Not found'], 404);
    }
}
