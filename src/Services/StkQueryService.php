<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\DarajaSecurity;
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

        $timestamp = DarajaSecurity::timestamp();
        $shortcode = (string) ($_ENV['DARAJA_SHORTCODE'] ?? '');
        $passkey = (string) ($_ENV['DARAJA_PASSKEY'] ?? '');
        if ($shortcode === '' || $passkey === '') {
            throw new RuntimeException('Daraja shortcode and passkey are not configured.');
        }
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => DarajaSecurity::password($shortcode, $passkey, $timestamp),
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

        $client = is_callable($this->httpRequest) ? $this->httpRequest : new DarajaHttpClient();
        $response = call_user_func($client, $url, 'POST', $payload, $headers);
        if (!is_array($response)) {
            throw new RuntimeException('Daraja STK Query request failed.');
        }

        return $response;
    }
}
