<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\DarajaAuthService;
use App\Services\StkPushService;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class StkPushServiceTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup = [];

    /** @var array<string, mixed>|null */
    private ?array $sentPayload = null;

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $_ENV['DARAJA_SHORTCODE'] = '174379';
        $_ENV['DARAJA_PASSKEY'] = 'test-passkey';
        $_ENV['DARAJA_CALLBACK_URL'] = 'https://example.com/api/v1/mpesa/callback';
        $_ENV['DARAJA_BASE_URL'] = 'https://sandbox.example.test';
        unset($_ENV['DARAJA_MAX_AMOUNT']);
        $this->sentPayload = null;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
    }

    private function service(): StkPushService
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );

        return new StkPushService($auth, null, function (string $url, string $method, ?array $payload): array {
            $this->sentPayload = $payload;

            return [
                'MerchantRequestID' => 'm-1',
                'CheckoutRequestID' => 'ws_CO_1',
                'ResponseCode' => '0',
                'ResponseDescription' => 'Success',
                'CustomerMessage' => 'Success',
            ];
        });
    }

    public function testSendsWholeAmountPasswordAndTimestamp(): void
    {
        $result = $this->service()->initiate(['phone' => '0712345678', 'amount' => '100.00']);

        self::assertSame('ws_CO_1', $result['checkout_request_id']);
        self::assertIsArray($this->sentPayload);
        self::assertSame(100, $this->sentPayload['Amount']);
        self::assertSame('254712345678', $this->sentPayload['PartyA']);
        self::assertSame('174379', $this->sentPayload['PartyB']);
        self::assertMatchesRegularExpression('/^\d{14}$/', (string) $this->sentPayload['Timestamp']);
        self::assertSame(
            base64_encode('174379test-passkey' . $this->sentPayload['Timestamp']),
            $this->sentPayload['Password'],
        );
    }

    /** @return array<string, array{mixed}> */
    public static function invalidAmounts(): array
    {
        return [
            'fractional' => [10.5],
            'fractional string' => ['10.50'],
            'zero' => [0],
            'negative' => [-5],
            'text' => ['abc'],
            'boolean' => [true],
            'null' => [null],
            'array' => [[100]],
            'above maximum' => [250001],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function testRejectsInvalidAmounts(mixed $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->initiate(['phone' => '0712345678', 'amount' => $amount]);
    }

    public function testMaximumAmountIsConfigurable(): void
    {
        $_ENV['DARAJA_MAX_AMOUNT'] = '500';

        $this->expectException(InvalidArgumentException::class);
        $this->service()->initiate(['phone' => '0712345678', 'amount' => 501]);
    }

    /** @return array<string, array{string, string}> */
    public static function phones(): array
    {
        return [
            'leading zero' => ['0712345678', '254712345678'],
            'new 01 range' => ['0112345678', '254112345678'],
            'no prefix' => ['712345678', '254712345678'],
            'plus 254' => ['+254712345678', '254712345678'],
            'spaces and dashes' => ['0712 345-678', '254712345678'],
        ];
    }

    #[DataProvider('phones')]
    public function testNormalizesPhoneNumbers(string $input, string $expected): void
    {
        $this->service()->initiate(['phone' => $input, 'amount' => 10]);

        self::assertIsArray($this->sentPayload);
        self::assertSame($expected, $this->sentPayload['PhoneNumber']);
    }

    public function testRejectsInvalidPhone(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->service()->initiate(['phone' => '12345', 'amount' => 10]);
    }

    public function testRejectsNonHttpsCallbackUrl(): void
    {
        $_ENV['DARAJA_CALLBACK_URL'] = 'http://example.com/callback';

        $this->expectException(RuntimeException::class);
        $this->service()->initiate(['phone' => '0712345678', 'amount' => 10]);
        self::assertNull($this->sentPayload);
    }

    public function testRejectsMissingShortcodeOrPasskey(): void
    {
        $_ENV['DARAJA_PASSKEY'] = '';

        $this->expectException(RuntimeException::class);
        $this->service()->initiate(['phone' => '0712345678', 'amount' => 10]);
    }

    public function testDarajaRejectionThrows(): void
    {
        $auth = new DarajaAuthService(
            'https://sandbox.example.test',
            'key',
            'secret',
            static fn(): array => ['access_token' => 'token', 'expires_in' => '3599'],
        );
        $service = new StkPushService($auth, null, static fn(): array => [
            'ResponseCode' => '1',
            'ResponseDescription' => 'Rejected',
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Rejected');
        $service->initiate(['phone' => '0712345678', 'amount' => 10]);
    }
}
