<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\ApiClientRepository;
use App\Repositories\DuplicateIdempotencyKeyException;
use App\Services\DarajaAuthService;
use App\Services\StkPushService;

final class ClientScopingTest extends DatabaseTestCase
{
    private int $darajaCalls = 0;
    private ApiClientRepository $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->darajaCalls = 0;
        $pdo = self::$pdo;
        self::assertNotNull($pdo);
        $this->clients = new ApiClientRepository($pdo);
        unset($_ENV['DARAJA_CALLBACK_SECRET'], $_ENV['RATE_LIMIT_ENABLED']);
    }

    private function service(): StkPushService
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );

        return new StkPushService($auth, $this->repository, function (): array {
            $this->darajaCalls++;

            return [
                'MerchantRequestID' => 'm-' . $this->darajaCalls,
                'CheckoutRequestID' => 'ws_CO_' . $this->darajaCalls,
                'ResponseCode' => '0',
            ];
        });
    }

    /** @param array<string, mixed> $input */
    private function push(array $input, ?string $key, ?int $clientId): array
    {
        return $this->service()->initiate($input, $key, $clientId);
    }

    public function testPaymentIsStoredUnderTheCallingClient(): void
    {
        $shop = $this->clients->create('Shop');

        $result = $this->push(['phone' => '0712345678', 'amount' => 100], null, $shop['client']->id);

        $payment = $this->repository->findByPublicId((string) $result['payment_id']);
        self::assertNotNull($payment);
        self::assertSame($shop['client']->id, (int) $payment['client_id']);
        self::assertTrue($shop['client']->owns($payment));
    }

    public function testAClientCannotOwnAnotherClientsPayment(): void
    {
        $a = $this->clients->create('A');
        $b = $this->clients->create('B');

        $result = $this->push(['phone' => '0712345678', 'amount' => 100], null, $a['client']->id);
        $payment = $this->repository->findByPublicId((string) $result['payment_id']);

        self::assertNotNull($payment);
        self::assertTrue($a['client']->owns($payment));
        self::assertFalse($b['client']->owns($payment));
    }

    public function testSameIdempotencyKeyFromTwoClientsCreatesTwoSeparatePayments(): void
    {
        $a = $this->clients->create('A');
        $b = $this->clients->create('B');
        $request = ['phone' => '0712345678', 'amount' => 100];

        $first = $this->push($request, 'order-1234-attempt-1', $a['client']->id);
        $second = $this->push($request, 'order-1234-attempt-1', $b['client']->id);

        self::assertNotSame($first['payment_id'], $second['payment_id']);
        self::assertArrayNotHasKey('idempotent_replay', $second, "B must not receive A's stored result");
        self::assertSame(2, $this->darajaCalls);
    }

    public function testSameKeyFromTheSameClientStillReplays(): void
    {
        $a = $this->clients->create('A');
        $request = ['phone' => '0712345678', 'amount' => 100];

        $first = $this->push($request, 'order-1234-attempt-1', $a['client']->id);
        $second = $this->push($request, 'order-1234-attempt-1', $a['client']->id);

        self::assertSame($first['payment_id'], $second['payment_id']);
        self::assertTrue($second['idempotent_replay']);
        self::assertSame(1, $this->darajaCalls);
    }

    public function testAClientCannotProbeAnotherClientsKeyUsage(): void
    {
        $a = $this->clients->create('A');
        $b = $this->clients->create('B');
        $this->push(['phone' => '0712345678', 'amount' => 100], 'order-1234-attempt-1', $a['client']->id);

        // B reuses A's key with a different amount: no "different request" conflict is revealed.
        $result = $this->push(['phone' => '0722345678', 'amount' => 999], 'order-1234-attempt-1', $b['client']->id);

        self::assertArrayNotHasKey('idempotent_replay', $result);
    }

    public function testUnauthenticatedKeysAreSeparateFromClientKeys(): void
    {
        $a = $this->clients->create('A');
        $request = ['phone' => '0712345678', 'amount' => 100];

        $this->push($request, 'order-1234-attempt-1', null);
        $this->push($request, 'order-1234-attempt-1', $a['client']->id);

        self::assertSame(2, $this->darajaCalls);
    }

    public function testDatabaseEnforcesUniquenessPerClientOnly(): void
    {
        $a = $this->clients->create('A');
        $b = $this->clients->create('B');
        $this->repository->createPendingPayment('254712345678', 1.0, 'R', 'dup-key-12345', 'fp', $a['client']->id);

        // Another client may use the same key...
        $this->repository->createPendingPayment('254712345678', 1.0, 'R', 'dup-key-12345', 'fp', $b['client']->id);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM payments'));

        // ...but the same client may not, even when two requests race.
        $this->expectException(DuplicateIdempotencyKeyException::class);
        $this->repository->createPendingPayment('254712345678', 1.0, 'R', 'dup-key-12345', 'fp', $a['client']->id);
    }

    public function testPaymentsWithoutAKeyNeverCollide(): void
    {
        $a = $this->clients->create('A');
        $this->repository->createPendingPayment('254712345678', 1.0, 'R', null, null, $a['client']->id);
        $this->repository->createPendingPayment('254712345678', 1.0, 'R', null, null, $a['client']->id);

        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM payments'));
    }
}
