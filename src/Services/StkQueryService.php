<?php

declare(strict_types=1);

namespace App\Services;

use InvalidArgumentException;
use RuntimeException;

final class StkQueryService
{
    public function __construct(
        private readonly ?DarajaAuthService $auth = null,
        private readonly mixed $httpRequest = null,
    ) {}

    /** @param array<string, mixed>|string $input
     *  @return array<string, mixed>
     */
    public function query(array|string $input): array
    {
        $checkoutRequestId = is_string($input)
            ? $input
            : (isset($input['checkout_request_id']) ? (string) $input['checkout_request_id'] : '');
        if ($checkoutRequestId === '') {
            throw new InvalidArgumentException('CheckoutRequestID is required.');
        }

        $timestamp = gmdate('YmdHis');
        $shortcode = (string) ($_ENV['DARAJA_SHORTCODE'] ?? '');
        $passkey = (string) ($_ENV['DARAJA_PASSKEY'] ?? '');
        if ($shortcode === '' || $passkey === '') {
            throw new RuntimeException('Daraja shortcode and passkey are not configured.');
        }
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => base64_encode($shortcode . $passkey . $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ];
        $auth = $this->auth ?? new DarajaAuthService();
        $baseUrl = rtrim($_ENV['DARAJA_BASE_URL'] ?? 'https://sandbox.safaricom.co.ke', '/');
        $url = $baseUrl . '/mpesa/stkpushquery/v1/query';
        $headers = [
            'Authorization: Bearer ' . $auth->getAccessToken(),
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if (is_callable($this->httpRequest)) {
            $response = call_user_func($this->httpRequest, $url, 'POST', $payload, $headers);
            if (!is_array($response)) {
                throw new RuntimeException('Daraja STK Query request failed.');
            }
            return $response;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            throw new RuntimeException('Unable to initialize Daraja HTTP client.');
        }
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);
        $raw = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (!is_string($raw) || $error !== '') {
            throw new RuntimeException('Daraja STK Query request failed: ' . ($error ?: 'no response'));
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Daraja returned invalid JSON.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException((string) ($decoded['errorMessage'] ?? ('HTTP ' . $status)));
        }
        return $decoded;
    }
}
