<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRepository;
use InvalidArgumentException;
use RuntimeException;

final class StkPushService
{
    public function __construct(
        private readonly ?DarajaAuthService $auth = null,
        private readonly ?PaymentRepository $repository = null,
        private readonly mixed $httpRequest = null,
    ) {}

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function initiate(array $input): array
    {
        $phone = $this->normalizePhone($input['phone'] ?? $input['phone_number'] ?? null);
        $amount = filter_var($input['amount'] ?? null, FILTER_VALIDATE_FLOAT);
        if ($amount === false || $amount <= 0) {
            throw new InvalidArgumentException('A positive amount is required.');
        }

        $publicId = null;
        if ($this->repository !== null) {
            $accountReference = isset($input['account_reference'])
                ? (string) $input['account_reference']
                : ($_ENV['DARAJA_ACCOUNT_REFERENCE'] ?? 'PAYMENT');
            $publicId = $this->repository->createPendingPayment($phone, (float) $amount, $accountReference);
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
            'TransactionType' => $_ENV['DARAJA_TRANSACTION_TYPE'] ?? 'CustomerPayBillOnline',
            'Amount' => (int) round((float) $amount),
            'PartyA' => $phone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $_ENV['DARAJA_CALLBACK_URL'] ?? '',
            'AccountReference' => isset($input['account_reference'])
                ? (string) $input['account_reference']
                : ($_ENV['DARAJA_ACCOUNT_REFERENCE'] ?? 'PAYMENT'),
            'TransactionDesc' => $_ENV['DARAJA_TRANSACTION_DESCRIPTION'] ?? 'Payment',
        ];

        $response = $this->request($payload);
        $checkoutRequestId = isset($response['CheckoutRequestID']) ? (string) $response['CheckoutRequestID'] : null;
        $merchantRequestId = isset($response['MerchantRequestID']) ? (string) $response['MerchantRequestID'] : null;
        if ($publicId !== null && $checkoutRequestId !== null && $merchantRequestId !== null) {
            $this->repository->setCheckoutRequest($publicId, $merchantRequestId, $checkoutRequestId);
        }

        return [
            'payment_id' => $publicId,
            'merchant_request_id' => $merchantRequestId,
            'checkout_request_id' => $checkoutRequestId,
            'response_code' => $response['ResponseCode'] ?? null,
            'response_description' => $response['ResponseDescription'] ?? null,
            'customer_message' => $response['CustomerMessage'] ?? null,
        ];
    }

    /** @param array<string, mixed> $input
     *  @return array<string, mixed>
     */
    public function push(array $input): array
    {
        return $this->initiate($input);
    }

    private function normalizePhone(mixed $phone): string
    {
        if (!is_string($phone) && !is_numeric($phone)) {
            throw new InvalidArgumentException('A valid phone number is required.');
        }
        $phone = preg_replace('/[^0-9]/', '', (string) $phone) ?? '';
        if (str_starts_with($phone, '0')) {
            $phone = '254' . substr($phone, 1);
        } elseif (str_starts_with($phone, '7') || str_starts_with($phone, '1')) {
            $phone = '254' . $phone;
        }
        if (!preg_match('/^254(7|1)\d{8}$/', $phone)) {
            throw new InvalidArgumentException('A valid Kenyan phone number is required.');
        }
        return $phone;
    }

    /** @param array<string, mixed> $payload
     *  @return array<string, mixed>
     */
    private function request(array $payload): array
    {
        $baseUrl = rtrim($_ENV['DARAJA_BASE_URL'] ?? 'https://sandbox.safaricom.co.ke', '/');
        $url = $baseUrl . '/mpesa/stkpush/v1/processrequest';
        $auth = $this->auth ?? new DarajaAuthService();
        $headers = [
            'Authorization: Bearer ' . $auth->getAccessToken(),
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if (is_callable($this->httpRequest)) {
            $response = call_user_func($this->httpRequest, $url, 'POST', $payload, $headers);
            if (!is_array($response)) {
                throw new RuntimeException('Daraja STK Push request failed.');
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
            throw new RuntimeException('Daraja STK Push request failed: ' . ($error ?: 'no response'));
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
