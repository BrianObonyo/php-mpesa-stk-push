<?php

declare(strict_types=1);

namespace App\Auth;

use App\Repositories\ApiClientRepository;
use App\Support\ClientIp;
use App\Support\Env;
use App\Support\Logger;
use App\Support\RateLimiter;

/** Authenticates `Authorization: Bearer mpk_...` requests. */
final class ApiAuthenticator
{
    public function __construct(
        private readonly ApiClientRepository $clients,
        private readonly ?RateLimiter $rateLimiter = null,
    ) {}

    public static function required(): bool
    {
        return Env::bool('API_AUTH_REQUIRED', true);
    }

    /**
     * @param array<string, mixed> $server usually $_SERVER
     * @return ApiClient|null null only when authentication is switched off
     * @throws AuthenticationException when the key is missing, malformed, unknown or revoked
     * @throws \App\Support\RateLimitExceededException after too many failed attempts from one IP
     */
    public function authenticate(array $server): ?ApiClient
    {
        if (!self::required()) {
            return null;
        }

        $token = $this->bearerToken($server);
        $client = $token === null ? null : $this->lookup($token);
        if ($client !== null) {
            return $client;
        }

        $prefix = $token === null ? null : ApiKey::prefixOf($token);
        Logger::warning('API authentication failed' . ($prefix === null ? '' : ' (key prefix ' . $prefix . ')'));

        // Throttle repeated failures per IP; this throws once the limit is exceeded.
        if ($this->rateLimiter !== null && Env::bool('RATE_LIMIT_ENABLED', true)) {
            $this->rateLimiter->enforce(
                'authfail',
                ClientIp::resolve($server),
                Env::int('RATE_LIMIT_AUTHFAIL_MAX', 10),
                Env::int('RATE_LIMIT_AUTHFAIL_WINDOW', 300),
            );
        }

        throw new AuthenticationException();
    }

    private function lookup(string $token): ?ApiClient
    {
        $prefix = ApiKey::prefixOf($token);
        $row = $prefix === null ? null : $this->clients->findByPrefix($prefix);

        // Always hash and compare, so a wrong prefix costs about the same as a wrong secret.
        $expected = is_array($row) ? (string) $row['key_hash'] : str_repeat('0', 64);
        $matches = hash_equals($expected, ApiKey::hash($token));

        if ($row === null || !$matches || $row['status'] !== 'active') {
            return null;
        }

        $this->clients->touchLastUsed((int) $row['id']);

        return new ApiClient((int) $row['id'], (string) $row['name'], (string) $row['key_prefix']);
    }

    /** @param array<string, mixed> $server */
    private function bearerToken(array $server): ?string
    {
        // Apache may expose the header as REDIRECT_HTTP_AUTHORIZATION after a rewrite.
        $header = $server['HTTP_AUTHORIZATION'] ?? $server['REDIRECT_HTTP_AUTHORIZATION'] ?? null;
        if (!is_string($header) || strlen($header) > 200) {
            return null;
        }
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($header), $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }
}
