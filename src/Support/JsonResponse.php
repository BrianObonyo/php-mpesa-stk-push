<?php

declare(strict_types=1);

namespace App\\Support;

final class JsonResponse
{
    /** @param array<string, mixed> $payload */
    public static function send(array $payload, int $statusCode = 200): void
    {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');

        echo json_encode($payload, JSON_THROW_ON_ERROR);
    }
}
