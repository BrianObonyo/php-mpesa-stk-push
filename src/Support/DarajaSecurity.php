<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Timestamp and password helpers shared by STK Push and STK Query. */
final class DarajaSecurity
{
    /** Daraja timestamps (YYYYMMDDHHMMSS) are generated in East Africa Time. */
    public static function timestamp(?DateTimeImmutable $now = null): string
    {
        $now ??= new DateTimeImmutable('now');

        return $now->setTimezone(new DateTimeZone('Africa/Nairobi'))->format('YmdHis');
    }

    public static function password(string $shortcode, string $passkey, string $timestamp): string
    {
        return base64_encode($shortcode . $passkey . $timestamp);
    }
}
