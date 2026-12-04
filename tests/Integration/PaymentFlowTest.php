<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DarajaAuthService;
use App\Services\StkPushService;
use RuntimeException;

final class PaymentFlowTest extends DatabaseTestCase
{
    /** @return array<string, mixed> */
    private function stkCallback(string $checkoutId, int $code, ?string $receipt = null): array
    {
        $stk = [
            'MerchantRequestID' => 'm-1',
            'CheckoutRequestID' => $checkoutId,
            'ResultCode' => $code,
            'ResultDesc' => 'result ' . $code,
        ];
        if ($receipt !== null) {
            $stk['CallbackMetadata'] = ['Item' => [
                ['Name' => 'Amount', 'Value' => 100],
                ['Name' => 'MpesaReceiptNumber', 'Value' => $receipt],
                ['Name' => 'TransactionDate', 'Value' => 20261203120000],
            ]];
        }

        return ['Body' => ['stkCallback' => $stk]];
    }

    private function serviceReturning(callable $daraja): StkPushService
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );

        return new StkPushService($auth, $this->repository, $daraja);
    }

    public function testInitiateLinksCheckoutIdAndMovesToProcessing(): void
    {
        $service = $this->serviceReturning(static fn(): array => [
            'MerchantRequestID' => 'm-1',
            'CheckoutRequestID' => 'ws_CO_1',
            'ResponseCode' => '0',
        ]);

        $result = $service->initiate(['phone' => '0712345678', 'amount' => 100]);

        self::assertSame('processing', $this->paymentStatus((string) $result['payment_id']));
    }

    public function testDarajaErrorMarksPaymentFailedInsteadOfLeavingItPending(): void
    {
        $service = $this->serviceReturning(static function (): array {
            throw new RuntimeException('network down');
        });

        try {
            $service->initiate(['phone' => '0712345678', 'amount' => 100]);
            self::fail('Expected exception');
        } catch (RuntimeException) {
        }

        self::assertSame('failed', $this->scalar('SELECT status FROM payments'));
    }

    public function testRejectedResponseCodeMarksPaymentFailed(): void
    {
        $service = $this->serviceReturning(static fn(): array => [
            'ResponseCode' => '1',
            'ResponseDescription' => 'Rejected',
        ]);

        try {
            $service->initiate(['phone' => '0712345678', 'amount' => 100]);
            self::fail('Expected exception');
        } catch (RuntimeException) {
        }

        self::assertSame('failed', $this->scalar('SELECT status FROM payments'));
    }

    public function testInvalidConfigCreatesNoPaymentRow(): void
    {
        $_ENV['DARAJA_CALLBACK_URL'] = '';
        $service = $this->serviceReturning(static fn(): array => []);

        try {
            $service->initiate(['phone' => '0712345678', 'amount' => 100]);
            self::fail('Expected exception');
        } catch (RuntimeException) {
        }

        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payments'));
    }

    public function testSuccessfulCallbackCompletesPayment(): void
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');
        $this->repository->setCheckoutRequest($id, 'm-1', 'ws_CO_1');

        $applied = $this->repository->processCallback('hash-1', $this->stkCallback('ws_CO_1', 0, 'ABC123XYZ'));

        self::assertTrue($applied);
        $payment = $this->repository->findByPublicId($id);
        self::assertNotNull($payment);
        self::assertSame('successful', $payment['status']);
        self::assertSame('ABC123XYZ', $payment['mpesa_receipt_number']);
    }

    public function testCallbackArrivingBeforeCheckoutLinkIsAppliedLater(): void
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');

        // Callback beats the STK response: the payment has no checkout id yet.
        $applied = $this->repository->processCallback('hash-early', $this->stkCallback('ws_CO_9', 0, 'EARLY123'));
        self::assertFalse($applied);
        self::assertSame('pending', $this->paymentStatus($id));

        // The link arrives afterwards and picks up the stored callback.
        $this->repository->setCheckoutRequest($id, 'm-9', 'ws_CO_9');

        self::assertSame('successful', $this->paymentStatus($id));
        self::assertSame(
            1,
            (int) $this->scalar('SELECT COUNT(*) FROM callback_events WHERE processed_at IS NOT NULL'),
        );
    }

    public function testDuplicateCallbackIsIgnored(): void
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');
        $this->repository->setCheckoutRequest($id, 'm-1', 'ws_CO_1');
        $body = $this->stkCallback('ws_CO_1', 0, 'ABC123XYZ');

        self::assertTrue($this->repository->processCallback('same-hash', $body));
        self::assertFalse($this->repository->processCallback('same-hash', $body));
    }

    public function testCancelledAndExpiredCodesAreMapped(): void
    {
        $cancelled = $this->repository->createPendingPayment('254712345678', 10.0, 'A');
        $this->repository->setCheckoutRequest($cancelled, 'm-1', 'ws_CO_c');
        $this->repository->processCallback('h-c', $this->stkCallback('ws_CO_c', 1032));

        $expired = $this->repository->createPendingPayment('254712345678', 10.0, 'B');
        $this->repository->setCheckoutRequest($expired, 'm-2', 'ws_CO_e');
        $this->repository->processCallback('h-e', $this->stkCallback('ws_CO_e', 1037));

        self::assertSame('cancelled', $this->paymentStatus($cancelled));
        self::assertSame('expired', $this->paymentStatus($expired));
    }

    public function testSuccessfulPaymentIsNeverOverwrittenByLaterFailure(): void
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');
        $this->repository->setCheckoutRequest($id, 'm-1', 'ws_CO_1');
        $this->repository->processCallback('hash-ok', $this->stkCallback('ws_CO_1', 0, 'ABC123XYZ'));

        $this->repository->processCallback('hash-late-fail', $this->stkCallback('ws_CO_1', 1));

        $payment = $this->repository->findByPublicId($id);
        self::assertNotNull($payment);
        self::assertSame('successful', $payment['status']);
        self::assertSame('ABC123XYZ', $payment['mpesa_receipt_number']);
    }

    public function testMarkFailedDoesNotTouchSuccessfulPayments(): void
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');
        $this->repository->setCheckoutRequest($id, 'm-1', 'ws_CO_1');
        $this->repository->processCallback('hash-ok', $this->stkCallback('ws_CO_1', 0, 'ABC123XYZ'));

        self::assertFalse($this->repository->markFailed($id, null, 'late failure'));
        self::assertSame('successful', $this->paymentStatus($id));
    }
}
