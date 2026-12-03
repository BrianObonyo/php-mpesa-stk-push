<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Support\JsonResponse;
use App\Support\Logger;
use Throwable;

final class MpesaCallbackController
{
    public function __construct(private readonly ?PaymentRepository $repository = null) {}

    public function receive(): void
    {
        $rawBody = file_get_contents('php://input');
        if (!is_string($rawBody) || trim($rawBody) === '') {
            JsonResponse::send(['ResultCode' => 1, 'ResultDesc' => 'Empty callback body'], 400);
            return;
        }

        try {
            $payload = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload) || !isset($payload['Body']['stkCallback'])) {
                JsonResponse::send(['ResultCode' => 1, 'ResultDesc' => 'Invalid callback structure'], 400);
                return;
            }
            $repository = $this->repository ?? new PaymentRepository(Database::connection());
            $accepted = $repository->processCallback(hash('sha256', $rawBody), $payload);
            JsonResponse::send([
                'ResultCode' => 0,
                'ResultDesc' => $accepted
                    ? 'Callback processed successfully'
                    : 'Callback already processed or transaction not found',
            ]);
        } catch (Throwable $exception) {
            Logger::error('M-Pesa callback processing failed', $exception);
            JsonResponse::send([
                'ResultCode' => 1,
                'ResultDesc' => 'Unable to process callback',
            ], 500);
        }
    }
}
