<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Services\StkPushService;
use App\Support\JsonResponse;
use App\Support\Logger;
use InvalidArgumentException;
use Throwable;

final class StkPushController
{
    public function receive(): void
    {
        $rawBody = file_get_contents('php://input');
        try {
            $input = $rawBody === false || trim($rawBody) === ''
                ? []
                : json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new InvalidArgumentException('A JSON object is required.');
            }

            $repository = new PaymentRepository(Database::connection());
            $service = new StkPushService(null, $repository);
            JsonResponse::send($service->initiate($input), 202);
        } catch (InvalidArgumentException $exception) {
            JsonResponse::send(['error' => $exception->getMessage()], 422);
        } catch (Throwable $exception) {
            Logger::error('STK Push initiation failed', $exception);
            JsonResponse::send(['error' => 'Unable to initiate payment'], 502);
        }
    }
}
