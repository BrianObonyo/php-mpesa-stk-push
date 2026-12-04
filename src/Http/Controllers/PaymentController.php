<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Support\JsonResponse;
use App\Support\Logger;
use Throwable;

final class PaymentController
{
    public function show(string $publicId): void
    {
        try {
            $repository = new PaymentRepository(Database::connection());
            $payment = $repository->findByPublicId($publicId);
            if ($payment === null) {
                JsonResponse::send(['error' => 'Payment not found'], 404);
                return;
            }

            unset($payment['id'], $payment['idempotency_key'], $payment['request_fingerprint']);
            JsonResponse::send($payment);
        } catch (Throwable $exception) {
            Logger::error('Payment lookup failed', $exception);
            JsonResponse::send(['error' => 'Unable to retrieve payment'], 500);
        }
    }
}
