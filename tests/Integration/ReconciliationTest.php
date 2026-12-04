<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DarajaAuthService;
use App\Services\DarajaException;
use App\Services\PaymentReconciliationService;
use App\Services\StkQueryService;

final class ReconciliationTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $queriedCheckoutIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->queriedCheckoutIds = [];
    }

    /** @param callable(string): array<string, mixed> $daraja receives the CheckoutRequestID */
    private function reconciler(callable $daraja): PaymentReconciliationService
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );
        $query = new StkQueryService($auth, function (string $url, string $method, ?array $payload) use ($daraja): array {
            $checkoutId = (string) ($payload['CheckoutRequestID'] ?? '');
            $this->queriedCheckoutIds[] = $checkoutId;

            return $daraja($checkoutId);
        });

        return new PaymentReconciliationService($this->repository, $query);
    }

    private function stuckPayment(string $checkoutId, int $ageMinutes = 10): string
    {
        $id = $this->repository->createPendingPayment('254712345678', 100.0, 'REF');
        $this->repository->setCheckoutRequest($id, 'm-' . $checkoutId, $checkoutId);
        $this->age($id, $ageMinutes);

        return $id;
    }

    /** @return array<string, mixed> */
    private static function queryResult(int $code): array
    {
        return ['ResponseCode' => '0', 'ResultCode' => (string) $code, 'ResultDesc' => 'result ' . $code];
    }

    public function testSuccessfulQueryCompletesStuckPayment(): void
    {
        $id = $this->stuckPayment('ws_CO_1');

        $summary = $this->reconciler(fn(): array => self::queryResult(0))->reconcile();

        self::assertSame('successful', $this->paymentStatus($id));
        self::assertSame(1, $summary['checked']);
        self::assertSame(1, $summary['updated']);
    }

    public function testResultCodesAreMappedLikeCallbacks(): void
    {
        $cancelled = $this->stuckPayment('ws_CO_c');
        $expired = $this->stuckPayment('ws_CO_e');
        $failed = $this->stuckPayment('ws_CO_f');
        $codes = ['ws_CO_c' => 1032, 'ws_CO_e' => 1037, 'ws_CO_f' => 2001];

        $this->reconciler(fn(string $checkoutId): array => self::queryResult($codes[$checkoutId]))->reconcile();

        self::assertSame('cancelled', $this->paymentStatus($cancelled));
        self::assertSame('expired', $this->paymentStatus($expired));
        self::assertSame('failed', $this->paymentStatus($failed));
    }

    public function testTransactionStillBeingProcessedIsLeftAlone(): void
    {
        $id = $this->stuckPayment('ws_CO_1');

        $summary = $this->reconciler(static function (): array {
            throw new DarajaException('The transaction is being processed', 500, '500.001.1001');
        })->reconcile();

        self::assertSame('processing', $this->paymentStatus($id));
        self::assertSame(1, $summary['still_pending']);
        self::assertSame(0, $summary['errors']);
    }

    public function testOtherDarajaErrorsAreCountedAndDoNotStopTheBatch(): void
    {
        $broken = $this->stuckPayment('ws_CO_bad');
        $good = $this->stuckPayment('ws_CO_ok');

        $summary = $this->reconciler(static function (string $checkoutId): array {
            if ($checkoutId === 'ws_CO_bad') {
                throw new DarajaException('Invalid Access Token', 401, '404.001.03');
            }

            return self::queryResult(0);
        })->reconcile();

        self::assertSame('processing', $this->paymentStatus($broken));
        self::assertSame('successful', $this->paymentStatus($good));
        self::assertSame(1, $summary['errors']);
        self::assertSame(1, $summary['updated']);
    }

    public function testRecentPaymentsAreNotQueried(): void
    {
        $this->stuckPayment('ws_CO_old', 10);
        $this->stuckPayment('ws_CO_new', 0);

        $this->reconciler(fn(): array => self::queryResult(0))->reconcile(3);

        self::assertSame(['ws_CO_old'], $this->queriedCheckoutIds);
    }

    public function testLimitCapsTheBatch(): void
    {
        $this->stuckPayment('ws_CO_1');
        $this->stuckPayment('ws_CO_2');
        $this->stuckPayment('ws_CO_3');

        $summary = $this->reconciler(fn(): array => self::queryResult(0))->reconcile(3, 2);

        self::assertSame(2, $summary['checked']);
    }

    public function testFinalPaymentsAreNeverQueried(): void
    {
        $id = $this->stuckPayment('ws_CO_1');
        $this->repository->applyResultByCheckoutRequestId('ws_CO_1', 0, 'ok', 'RCP123', null);
        $this->age($id, 10);

        $summary = $this->reconciler(fn(): array => self::queryResult(1))->reconcile();

        self::assertSame(0, $summary['checked']);
        self::assertSame('successful', $this->paymentStatus($id));
    }

    public function testDryRunReportsWithoutChangingAnything(): void
    {
        $stuck = $this->stuckPayment('ws_CO_1');
        $abandoned = $this->repository->createPendingPayment('254712345678', 50.0, 'REF');
        $this->age($abandoned, 60);

        $summary = $this->reconciler(fn(): array => self::queryResult(0))->reconcile(3, 50, true);

        self::assertSame('processing', $this->paymentStatus($stuck));
        self::assertSame('pending', $this->paymentStatus($abandoned));
        self::assertSame(0, $summary['updated']);
        self::assertSame(0, $summary['abandoned']);
        self::assertSame('would_become_successful', $summary['details'][0]['outcome']);
    }

    public function testPendingPaymentThatNeverReachedDarajaIsFailedAfterTheGracePeriod(): void
    {
        $old = $this->repository->createPendingPayment('254712345678', 50.0, 'REF');
        $this->age($old, 60);
        $fresh = $this->repository->createPendingPayment('254712345678', 50.0, 'REF');

        $summary = $this->reconciler(fn(): array => self::queryResult(0))->reconcile(3, 50, false, 30);

        self::assertSame('failed', $this->paymentStatus($old));
        self::assertSame('pending', $this->paymentStatus($fresh));
        self::assertSame(1, $summary['abandoned']);
        self::assertSame([], $this->queriedCheckoutIds);
    }

    public function testLateCallbackFillsReceiptAfterQueryConfirmedSuccess(): void
    {
        $id = $this->stuckPayment('ws_CO_1');
        $this->reconciler(fn(): array => self::queryResult(0))->reconcile();
        $payment = $this->repository->findByPublicId($id);
        self::assertNotNull($payment);
        self::assertNull($payment['mpesa_receipt_number']);

        $this->repository->processCallback('late-callback', ['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-1',
            'CheckoutRequestID' => 'ws_CO_1',
            'ResultCode' => 0,
            'ResultDesc' => 'ok',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'MpesaReceiptNumber', 'Value' => 'LATE123456'],
                ['Name' => 'TransactionDate', 'Value' => 20261203120000],
            ]],
        ]]]);

        $payment = $this->repository->findByPublicId($id);
        self::assertNotNull($payment);
        self::assertSame('successful', $payment['status']);
        self::assertSame('LATE123456', $payment['mpesa_receipt_number']);
    }
}
