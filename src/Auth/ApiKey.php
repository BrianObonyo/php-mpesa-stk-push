<?php

declare(strict_types=1);

namespace App\Auth;

/**
 * API keys look like  mpk_<8 hex>_<48 hex>.
 *
 * The 8-hex part is a non-secret identifier used to find the client; the
 * rest is 192 bits of randomness. Only a SHA-256 hash of the whole key is
 * stored. A fast hash is appropriate here because the key is random and
 * high-entropy (unlike a human-chosen password).
 */
final class ApiKey
{
    private const PATTERN = '/^mpk_([0-9a-f]{8})_([0-9a-f]{48})$/D';

    /** @return array{key: string, prefix: string, hash: string} */
    public static function generate(): array
    {
        $prefix = bin2hex(random_bytes(4));
        $key = 'mpk_' . $prefix . '_' . bin2hex(random_bytes(24));

        return ['key' => $key, 'prefix' => $prefix, 'hash' => self::hash($key)];
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** Returns the identifier part of a well-formed key, or null. */
    public static function prefixOf(string $key): ?string
    {
        return preg_match(self::PATTERN, $key, $matches) === 1 ? $matches[1] : null;
    }
}
