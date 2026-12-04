<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\PaymentRepository;
use App\Support\DarajaSecurity;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class StkPushService
{
    private const DEFAULT_MAX_AMOUNT = 250000;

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
        // 1. Validate everything that can be validated before touching the database.
        $phone = $this->normalizePhone($input['phone'] ?? $input['phone_number'] ?? null);
        $amount = $this->parseAmount($input['amount'] ?? null);
        $shortcode = (string) ($_ENV['DARAJA_SHORTCODE'] ?? '');
        $passkey = (string) ($_ENV['DARAJA_PASSKEY'] ?? '');
        $callbackUrl = (string) ($_ENV['DARAJA_CALLBACK_URL'] ?? '');
        $this->assertConfigured($shortcode, $passkey, $callbackUrl);

        $accountReference = isset($input['account_reference'])
            ? (string) $input['account_reference']
            : (string) ($_ENV['DARAJA_ACCOUNT_REFERENCE'] ?? 'PAYMENT');

        // 2. Only now record the pending payment.
        $publicId = $this->repository?->createPendingPayment($phone, (float) $amount, $accountReference);

        $timestamp = DarajaSecurity::timestamp();
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => DarajaSecurity::password($shortcode, $passkey, $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $_ENV['DARAJA_TRANSACTION_TYPE'] ?? 'CustomerPayBillOnline',
            'Amount' => $amount,
            'PartyA' => $phone,
            'PartyB' => $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => $accountReference,
            'TransactionDesc' => $_ENV['DARAJA_TRANSACTION_DESCRIPTION'] ?? 'Payment',
        ];

        // 3. Call Daraja. Any failure marks the payment as failed so it never
        //    stays "pending" forever.
        try {
            $response = $this->request($payload);
            $responseCode = (string) ($response['ResponseCode'] ?? '');
            $checkoutRequestId = isset($response['CheckoutRequestID']) ? (string) $response['CheckoutRequestID'] : null;
            $merchantRequestId = isset($response['MerchantRequestID']) ? (string) $response['MerchantRequestID'] : null;
            if ($responseCode !== '0' || $checkoutRequestId === null || $merchantRequestId === null) {
                throw new RuntimeException(
                    'Daraja rejected the STK Push request: '
                    . (string) ($response['ResponseDescription'] ?? $response['errorMessage'] ?? 'unknown error'),
                );
            }
        } catch (Throwable $exception) {
            if ($publicId !== null) {
                $this->repository?->markFailed($publicId, null, $exception->getMessage());
            }
            throw $exception;
        }

        if ($publicId !== null) {
            $this->repository?->setCheckoutRequest($publicId, $merchantRequestId, $checkoutRequestId);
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

    private function assertConfigured(string $shortcode, string $passkey, string $callbackUrl): void
    {
        if ($shortcode === '' || $passkey === '') {
            throw new RuntimeException('Daraja shortcode and passkey are not configured.');
        }
        if (filter_var($callbackUrl, FILTER_VALIDATE_URL) === false || !str_starts_with($callbackUrl, 'https://')) {
            throw new RuntimeException('DARAJA_CALLBACK_URL must be a valid public HTTPS URL.');
        }
    }

    /** Accepts whole shillings only (int, "100", 100.0, "100.00"). */
    private function parseAmount(mixed $value): int
    {
        if (is_bool($value) || !(is_int($value) || is_float($value) || is_string($value)) || !is_numeric($value)) {
            throw new InvalidArgumentException('A positive amount is required.');
        }

        $number = (float) $value;
        if (!is_finite($number) || $number <= 0) {
            throw new InvalidArgumentException('A positive amount is required.');
        }
        if ($number !== floor($number)) {
            throw new InvalidArgumentException('Amount must be a whole number of shillings.');
        }

        $max = (int) ($_ENV['DARAJA_MAX_AMOUNT'] ?? self::DEFAULT_MAX_AMOUNT);
        if ($max > 0 && $number > $max) {
            throw new InvalidArgumentException('Amount exceeds the maximum allowed (' . $max . ').');
        }

        return (int) $number;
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

        $client = is_callable($this->httpRequest) ? $this->httpRequest : new DarajaHttpClient();
        $response = call_user_func($client, $url, 'POST', $payload, $headers);
        if (!is_array($response)) {
            throw new RuntimeException('Daraja STK Push request failed.');
        }

        return $response;
    }
}
