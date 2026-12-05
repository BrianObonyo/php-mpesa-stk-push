<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\AuthenticationException;
use App\Config\Database;
use App\Http\RequestGuard;
use App\Repositories\PaymentRepository;
use App\Support\JsonResponse;
use App\Support\Logger;
use App\Support\RateLimitExceededException;
use Throwable;

final class PaymentController
{
    public function show(string $publicId): void
    {
        try {
            $database = Database::connection();
            $client = (new RequestGuard($database))->protect();

            $payment = (new PaymentRepository($database))->findByPublicId($publicId);
            // A client only ever sees its own payments. Someone else's payment answers
            // exactly like a payment that does not exist.
            if ($payment === null || ($client !== null && !$client->owns($payment))) {
                JsonResponse::send(['error' => 'Payment not found'], 404);
                return;
            }

            unset($payment['id'], $payment['client_id'], $payment['idempotency_key'], $payment['idempotency_scope'], $payment['request_fingerprint']);
            JsonResponse::send($payment);
        } catch (RateLimitExceededException | AuthenticationException $failure) {
            RequestGuard::respond($failure);
        } catch (Throwable $exception) {
            Logger::error('Payment lookup failed', $exception);
            JsonResponse::send(['error' => 'Unable to retrieve payment'], 500);
        }
    }
}
