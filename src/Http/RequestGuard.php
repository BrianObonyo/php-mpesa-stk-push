<?php

declare(strict_types=1);

namespace App\Http;

use App\Auth\ApiAuthenticator;
use App\Auth\ApiClient;
use App\Auth\AuthenticationException;
use App\Repositories\ApiClientRepository;
use App\Support\ClientIp;
use App\Support\Env;
use App\Support\JsonResponse;
use App\Support\RateLimiter;
use App\Support\RateLimitExceededException;
use PDO;

/**
 * Everything an API request must pass before reaching its controller:
 * per-IP rate limit, API key authentication, per-client rate limit.
 */
final class RequestGuard
{
    private readonly RateLimiter $rateLimiter;

    public function __construct(private readonly PDO $database)
    {
        $this->rateLimiter = new RateLimiter($database);
    }

    public function limiter(): RateLimiter
    {
        return $this->rateLimiter;
    }

    /**
     * @return ApiClient|null null only when API_AUTH_REQUIRED=false
     * @throws RateLimitExceededException
     * @throws AuthenticationException
     */
    public function protect(): ?ApiClient
    {
        $limited = Env::bool('RATE_LIMIT_ENABLED', true);

        if ($limited) {
            $this->rateLimiter->enforce(
                'ip',
                ClientIp::resolve($_SERVER),
                Env::int('RATE_LIMIT_IP_MAX', 10),
                Env::int('RATE_LIMIT_IP_WINDOW', 60),
            );
        }

        $client = (new ApiAuthenticator(new ApiClientRepository($this->database), $this->rateLimiter))
            ->authenticate($_SERVER);

        if ($client !== null && $limited) {
            $this->rateLimiter->enforce(
                'client',
                (string) $client->id,
                Env::int('RATE_LIMIT_CLIENT_MAX', 60),
                Env::int('RATE_LIMIT_CLIENT_WINDOW', 60),
            );
        }

        return $client;
    }

    /** Sends the 401 / 429 response for a guard failure. */
    public static function respond(RateLimitExceededException|AuthenticationException $failure): void
    {
        if ($failure instanceof RateLimitExceededException) {
            JsonResponse::send(
                ['error' => 'Too many requests. Please try again later.', 'retry_after' => $failure->retryAfterSeconds()],
                429,
                ['Retry-After' => (string) $failure->retryAfterSeconds()],
            );

            return;
        }

        JsonResponse::send(
            ['error' => 'Unauthorized. Send a valid API key as "Authorization: Bearer <key>".'],
            401,
            ['WWW-Authenticate' => 'Bearer'],
        );
    }
}
