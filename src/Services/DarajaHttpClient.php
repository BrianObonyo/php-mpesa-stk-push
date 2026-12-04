<?php

declare(strict_types=1);

namespace App\Services;

use JsonException;
use RuntimeException;

/**
 * Single place for all outbound Daraja HTTP calls.
 *
 * It is invokable so it can be used wherever the services accept an
 * `httpRequest` callable, which keeps tests free of real network calls.
 */
final class DarajaHttpClient
{
    public function __construct(
        private readonly int $timeoutSeconds = 30,
        private readonly int $connectTimeoutSeconds = 10,
    ) {}

    /** @param array<string, mixed>|null $payload
     *  @param array<int, string> $headers
     *  @return array<string, mixed>
     */
    public function __invoke(string $url, string $method, ?array $payload, array $headers): array
    {
        return $this->request($url, $method, $payload, $headers);
    }

    /** @param array<string, mixed>|null $payload
     *  @param array<int, string> $headers
     *  @return array<string, mixed>
     */
    public function request(string $url, string $method, ?array $payload, array $headers): array
    {
        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize Daraja HTTP client.');
        }

        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeoutSeconds,
        ]);

        if ($payload !== null) {
            try {
                curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_THROW_ON_ERROR));
            } catch (JsonException $exception) {
                curl_close($curl);
                throw new RuntimeException('Unable to encode Daraja request payload.', 0, $exception);
            }
        }

        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);

        if (!is_string($raw) || $error !== '') {
            throw new RuntimeException('Daraja HTTP request failed: ' . ($error !== '' ? $error : 'no response'));
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Daraja returned invalid JSON (HTTP ' . $status . ').');
        }

        if ($status < 200 || $status >= 300) {
            throw new DarajaException(
                (string) ($decoded['errorMessage'] ?? ('HTTP ' . $status)),
                $status,
                isset($decoded['errorCode']) ? (string) $decoded['errorCode'] : null,
            );
        }

        return $decoded;
    }
}
