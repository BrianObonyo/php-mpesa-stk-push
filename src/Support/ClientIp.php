<?php

declare(strict_types=1);

namespace App\Support;

final class ClientIp
{
    /**
     * @param array<string, mixed> $server usually $_SERVER
     *
     * RATE_LIMIT_TRUST_PROXY=true makes the LAST X-Forwarded-For entry the
     * client (the address your single trusted proxy saw). Only enable it when
     * exactly one proxy that appends to the header sits in front of the app;
     * otherwise clients can spoof their address.
     */
    public static function resolve(array $server): string
    {
        $remote = is_string($server['REMOTE_ADDR'] ?? null) ? $server['REMOTE_ADDR'] : '';

        if (Env::bool('RATE_LIMIT_TRUST_PROXY', false)) {
            $forwarded = $server['HTTP_X_FORWARDED_FOR'] ?? null;
            if (is_string($forwarded) && $forwarded !== '') {
                $parts = array_map('trim', explode(',', $forwarded));
                $candidate = end($parts);
                if ($candidate !== false && filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                    return $candidate;
                }
            }
        }

        return $remote !== '' ? $remote : 'unknown';
    }
}
