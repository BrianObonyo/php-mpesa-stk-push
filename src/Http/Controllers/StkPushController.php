<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\AuthenticationException;
use App\Config\Database;
use App\Http\RequestGuard;
use App\Repositories\PaymentRepository;
use App\Services\IdempotencyException;
use App\Services\StkPushService;
use App\Support\JsonResponse;
use App\Support\Logger;
use App\Support\RateLimitExceededException;
use InvalidArgumentException;
use JsonException;
use Throwable;

final class StkPushController
{
    public function receive(): void
    {
        try {
            $database = Database::connection();
            $guard = new RequestGuard($database);
            $client = $guard->protect();

            $rawBody = file_get_contents('php://input');
            $input = $rawBody === false || trim($rawBody) === ''
                ? []
                : json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new InvalidArgumentException('A JSON object is required.');
            }

            $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
            $service = new StkPushService(null, new PaymentRepository($database), null, $guard->limiter());
            $result = $service->initiate($input, is_string($key) ? trim($key) : null, $client?->id);

            if (($result['idempotent_replay'] ?? false) === true) {
                JsonResponse::send($result, 200, ['Idempotent-Replayed' => 'true']);
                return;
            }
            JsonResponse::send($result, 202);
        } catch (RateLimitExceededException | AuthenticationException $failure) {
            RequestGuard::respond($failure);
        } catch (IdempotencyException $exception) {
            JsonResponse::send(['error' => $exception->getMessage()], $exception->httpStatus());
        } catch (InvalidArgumentException | JsonException $exception) {
            JsonResponse::send(['error' => $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Request body must be valid JSON.'], 422);
        } catch (Throwable $exception) {
            Logger::error('STK Push initiation failed', $exception);
            JsonResponse::send(['error' => 'Unable to initiate payment'], 502);
        }
    }
}
