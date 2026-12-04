<?php

declare(strict_types=1);

namespace App\Support;

/** Typed access to environment configuration with safe fallbacks. */
final class Env
{
    public static function string(string $name, string $default = ''): string
    {
        $value = $_ENV[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : $default;
    }

    public static function int(string $name, int $default): int
    {
        $value = $_ENV[$name] ?? null;
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && filter_var($value, FILTER_VALIDATE_INT) !== false ? (int) $value : $default;
    }

    public static function bool(string $name, bool $default): bool
    {
        $value = $_ENV[$name] ?? null;
        if (!is_string($value) || $value === '') {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
