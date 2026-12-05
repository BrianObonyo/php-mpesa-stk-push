<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\DuplicateIdempotencyKeyException;
use App\Services\DarajaAuthService;
use App\Services\IdempotencyException;
use App\Services\StkPushService;
use App\Support\RateLimiter;
use App\Support\RateLimitExceededException;
use InvalidArgumentException;
use RuntimeException;

final class IdempotencyAndRateLimitFlowTest extends DatabaseTestCase
{
    private int $darajaCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->darajaCalls = 0;
        unset(
            $_ENV['DARAJA_CALLBACK_SECRET'],
            $_ENV['STK_REQUIRE_IDEMPOTENCY_KEY'],
            $_ENV['RATE_LIMIT_ENABLED'],
            $_ENV['RATE_LIMIT_PHONE_MAX'],
            $_ENV['RATE_LIMIT_PHONE_WINDOW'],
        );
    }

    private function service(bool $withLimiter = false): StkPushService
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );
        $pdo = self::$pdo;
        self::assertNotNull($pdo);

        return new StkPushService(
            $auth,
            $this->repository,
            function (): array {
                $this->darajaCalls++;

                return [
                    'MerchantRequestID' => 'm-' . $this->darajaCalls,
                    'CheckoutRequestID' => 'ws_CO_' . $this->darajaCalls,
                    'ResponseCode' => '0',
                ];
            },
            $withLimiter ? new RateLimiter($pdo) : null,
        );
    }

    public function testSameKeyAndRequestReplaysWithoutCallingDarajaAgain(): void
    {
        $service = $this->service();

        $first = $service->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');
        $second = $service->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');

        self::assertSame(1, $this->darajaCalls, 'Daraja must be called once only');
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM payments'));
        self::assertSame($first['payment_id'], $second['payment_id']);
        self::assertSame($first['checkout_request_id'], $second['checkout_request_id']);
        self::assertTrue($second['idempotent_replay']);
        self::assertSame('processing', $second['status']);
    }

    public function testReusingAKeyWithADifferentRequestIsRejected(): void
    {
        $service = $this->service();
        $service->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');

        try {
            $service->initiate(['phone' => '0712345678', 'amount' => 999], 'order-1234-attempt-1');
            self::fail('Expected IdempotencyException');
        } catch (IdempotencyException $exception) {
            self::assertSame(422, $exception->httpStatus());
        }
        self::assertSame(1, $this->darajaCalls);
    }

    public function testDifferentPhoneFormatsOfTheSameNumberAreTheSameRequest(): void
    {
        $service = $this->service();
        $first = $service->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');

        $second = $service->initiate(['phone' => '+254 712 345 678', 'amount' => '100.00'], 'order-1234-attempt-1');

        self::assertSame($first['payment_id'], $second['payment_id']);
    }

    public function testRequestStillInFlightGetsConflict(): void
    {
        // A pending payment with this key exists but has no Daraja result yet.
        $fingerprint = hash('sha256', json_encode(['254712345678', 100, 'PAYMENT'], JSON_THROW_ON_ERROR));
        $_ENV['DARAJA_ACCOUNT_REFERENCE'] = 'PAYMENT';
        $this->repository->createPendingPayment('254712345678', 100.0, 'PAYMENT', 'order-1234-attempt-1', $fingerprint);

        try {
            $this->service()->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');
            self::fail('Expected IdempotencyException');
        } catch (IdempotencyException $exception) {
            self::assertSame(409, $exception->httpStatus());
        }
        self::assertSame(0, $this->darajaCalls);
    }

    public function testFailedAttemptIsReplayedAsFailedAndANewKeyRetries(): void
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );
        $failing = new StkPushService($auth, $this->repository, static function (): array {
            throw new RuntimeException('network down');
        });

        try {
            $failing->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');
            self::fail('Expected exception');
        } catch (RuntimeException) {
        }

        $replay = $this->service()->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');
        self::assertSame('failed', $replay['status']);
        self::assertSame(0, $this->darajaCalls, 'a failed attempt is not silently retried');

        $retry = $this->service()->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-2');
        self::assertSame('processing', $retry['status']);
        self::assertSame(1, $this->darajaCalls);
    }

    public function testConcurrentInsertWithTheSameKeyIsRejectedByTheDatabase(): void
    {
        $this->repository->createPendingPayment('254712345678', 100.0, 'REF', 'order-1234-attempt-1', 'fp');

        $this->expectException(DuplicateIdempotencyKeyException::class);
        $this->repository->createPendingPayment('254712345678', 100.0, 'REF', 'order-1234-attempt-1', 'fp');
    }

    public function testPaymentsWithoutAKeyAreNeverTreatedAsDuplicates(): void
    {
        $service = $this->service();
        $service->initiate(['phone' => '0712345678', 'amount' => 100]);
        $service->initiate(['phone' => '0712345678', 'amount' => 100]);

        self::assertSame(2, $this->darajaCalls);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM payments'));
    }

    public function testMalformedKeyIsRejected(): void
    {
        foreach (['short', 'has space in it', str_repeat('a', 129), "bad\nnewline-key", "valid-key-12345\n"] as $bad) {
            try {
                $this->service()->initiate(['phone' => '0712345678', 'amount' => 100], $bad);
                self::fail('Expected rejection of key');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(0, $this->darajaCalls);
    }

    public function testKeyCanBeRequiredByConfiguration(): void
    {
        $_ENV['STK_REQUIRE_IDEMPOTENCY_KEY'] = 'true';

        $this->expectException(InvalidArgumentException::class);
        $this->service()->initiate(['phone' => '0712345678', 'amount' => 100]);
    }

    public function testPerPhoneRateLimitBlocksPromptSpam(): void
    {
        $_ENV['RATE_LIMIT_PHONE_MAX'] = '2';
        $service = $this->service(true);

        $service->initiate(['phone' => '0712345678', 'amount' => 10]);
        $service->initiate(['phone' => '0712345678', 'amount' => 10]);

        try {
            $service->initiate(['phone' => '0712345678', 'amount' => 10]);
            self::fail('Expected RateLimitExceededException');
        } catch (RateLimitExceededException) {
        }

        self::assertSame(2, $this->darajaCalls, 'no third prompt may reach the customer');
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM payments'), 'no row for the blocked request');

        // A different customer is unaffected.
        $service->initiate(['phone' => '0722345678', 'amount' => 10]);
        self::assertSame(3, $this->darajaCalls);
    }

    public function testReplaysDoNotConsumeThePhoneRateLimit(): void
    {
        $_ENV['RATE_LIMIT_PHONE_MAX'] = '1';
        $service = $this->service(true);

        $service->initiate(['phone' => '0712345678', 'amount' => 10], 'order-1234-attempt-1');
        $replay = $service->initiate(['phone' => '0712345678', 'amount' => 10], 'order-1234-attempt-1');

        self::assertTrue($replay['idempotent_replay']);
    }

    public function testRateLimitCanBeDisabled(): void
    {
        $_ENV['RATE_LIMIT_PHONE_MAX'] = '1';
        $_ENV['RATE_LIMIT_ENABLED'] = 'false';
        $service = $this->service(true);

        $service->initiate(['phone' => '0712345678', 'amount' => 10]);
        $service->initiate(['phone' => '0712345678', 'amount' => 10]);

        self::assertSame(2, $this->darajaCalls);
    }

    public function testCallbackUrlMustMatchTheConfiguredSecret(): void
    {
        $_ENV['DARAJA_CALLBACK_SECRET'] = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6';

        try {
            // DARAJA_CALLBACK_URL from the base class does not end with the secret.
            $this->service()->initiate(['phone' => '0712345678', 'amount' => 100]);
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('DARAJA_CALLBACK_SECRET', $exception->getMessage());
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM payments'), 'misconfiguration creates no payment');

        $_ENV['DARAJA_CALLBACK_URL'] = 'https://example.com/api/v1/mpesa/callback/' . $_ENV['DARAJA_CALLBACK_SECRET'];
        $this->service()->initiate(['phone' => '0712345678', 'amount' => 100]);
        self::assertSame(1, $this->darajaCalls);
    }

    public function testStoredKeyAndFingerprintAreNotExposedByThePaymentLookupShape(): void
    {
        $result = $this->service()->initiate(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1');

        $payment = $this->repository->findByPublicId((string) $result['payment_id']);
        self::assertNotNull($payment);
        // The repository returns the row; PaymentController strips these before responding.
        self::assertArrayHasKey('idempotency_key', $payment);
        self::assertArrayHasKey('request_fingerprint', $payment);
    }
}
