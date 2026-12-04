<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * Minimal file logger for server-side diagnostics.
 *
 * Never pass secrets (consumer key/secret, passkey, access tokens) or full
 * phone numbers to this class. Only the exception class, message and origin
 * are recorded, never request bodies.
 */
final class Logger
{
    private static ?string $path = null;

    public static function setPath(?string $path): void
    {
        self::$path = $path;
    }

    public static function error(string $context, ?Throwable $exception = null): void
    {
        self::write('ERROR', $context, $exception);
    }

    public static function warning(string $context): void
    {
        self::write('WARNING', $context, null);
    }

    private static function write(string $level, string $context, ?Throwable $exception): void
    {
        $line = sprintf(
            "[%s] %s %s%s\n",
            gmdate('Y-m-d\TH:i:s\Z'),
            $level,
            self::sanitize($context),
            $exception === null ? '' : sprintf(
                ' | %s: %s (%s:%d)',
                $exception::class,
                self::sanitize($exception->getMessage()),
                basename($exception->getFile()),
                $exception->getLine(),
            ),
        );

        $path = self::$path ?? dirname(__DIR__, 2) . '/var/log/app.log';
        $written = @file_put_contents($path, $line, FILE_APPEND | LOCK_EX);
        if ($written === false) {
            error_log(rtrim($line));
        }
    }

    private static function sanitize(string $value): string
    {
        return str_replace(["\r", "\n"], ' ', $value);
    }
}
