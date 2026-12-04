<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Services\IdempotencyException;
use App\Services\StkPushService;
use App\Support\ClientIp;
use App\Support\Env;
use App\Support\JsonResponse;
use App\Support\Logger;
use App\Support\RateLimiter;
use App\Support\RateLimitExceededException;
use InvalidArgumentException;
use Throwable;

final class StkPushController
{
    public function receive(): void
    {
        try {
            $database = Database::connection();
            $rateLimiter = new RateLimiter($database);

            if (Env::bool('RATE_LIMIT_ENABLED', true)) {
                $rateLimiter->enforce(
                    'ip',
                    ClientIp::resolve($_SERVER),
                    Env::int('RATE_LIMIT_IP_MAX', 10),
                    Env::int('RATE_LIMIT_IP_WINDOW', 60),
                );
            }

            $rawBody = file_get_contents('php://input');
            $input = $rawBody === false || trim($rawBody) === ''
                ? []
                : json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($input)) {
                throw new InvalidArgumentException('A JSON object is required.');
            }

            $key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? null;
            $service = new StkPushService(null, new PaymentRepository($database), null, $rateLimiter);
            $result = $service->initiate($input, is_string($key) ? trim($key) : null);

            if (($result['idempotent_replay'] ?? false) === true) {
                JsonResponse::send($result, 200, ['Idempotent-Replayed' => 'true']);
                return;
            }
            JsonResponse::send($result, 202);
        } catch (RateLimitExceededException $exception) {
            JsonResponse::send(
                ['error' => 'Too many requests. Please try again later.', 'retry_after' => $exception->retryAfterSeconds()],
                429,
                ['Retry-After' => (string) $exception->retryAfterSeconds()],
            );
        } catch (IdempotencyException $exception) {
            JsonResponse::send(['error' => $exception->getMessage()], $exception->httpStatus());
        } catch (InvalidArgumentException | \JsonException $exception) {
            JsonResponse::send(['error' => $exception instanceof InvalidArgumentException
                ? $exception->getMessage()
                : 'Request body must be valid JSON.'], 422);
        } catch (Throwable $exception) {
            Logger::error('STK Push initiation failed', $exception);
            JsonResponse::send(['error' => 'Unable to initiate payment'], 502);
        }
    }
}
