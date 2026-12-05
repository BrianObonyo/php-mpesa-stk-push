<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Safaricom does not sign STK callbacks, so the callback URL itself carries a
 * secret path segment: /api/v1/mpesa/callback/{secret}. Only Daraja (which was
 * given that URL) can call it.
 */
final class CallbackSecret
{
    public const MIN_LENGTH = 24;

    public static function configured(): ?string
    {
        $secret = Env::string('DARAJA_CALLBACK_SECRET');

        return $secret === '' ? null : $secret;
    }

    /** Throws when a configured secret is too weak or not URL-safe. */
    public static function assertValid(): void
    {
        $secret = self::configured();
        if ($secret === null) {
            return;
        }
        if (strlen($secret) < self::MIN_LENGTH || preg_match('/^[A-Za-z0-9_-]+$/D', $secret) !== 1) {
            throw new RuntimeException(
                'DARAJA_CALLBACK_SECRET must be at least ' . self::MIN_LENGTH . ' characters of A-Z a-z 0-9 _ -.',
            );
        }
    }

    /** The URL Daraja must be given, e.g. https://host/api/v1/mpesa/callback/<secret>. */
    public static function callbackUrlIsBoundToSecret(string $callbackUrl): bool
    {
        $secret = self::configured();

        return $secret === null || str_ends_with(rtrim($callbackUrl, '/'), '/' . $secret);
    }

    /**
     * @param string|null $supplied the path segment after /callback/, or null for the bare route
     */
    public static function allows(?string $supplied): bool
    {
        $secret = self::configured();
        if ($secret === null) {
            // No secret configured: only the bare legacy route is accepted.
            return $supplied === null;
        }

        return $supplied !== null && hash_equals($secret, $supplied);
    }
}
