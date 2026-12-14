<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Support\JsonResponse;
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

            unset($payment['id']);
            JsonResponse::send($payment);
        } catch (Throwable $exception) {
            JsonResponse::send(['error' => 'Unable to retrieve payment'], 500);
        }
    }
}
