<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\CallbackSecret;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class CallbackSecretTest extends TestCase
{
    private const SECRET = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6';

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        unset($_ENV['DARAJA_CALLBACK_SECRET']);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
    }

    public function testWithoutSecretOnlyTheBareRouteIsAccepted(): void
    {
        self::assertTrue(CallbackSecret::allows(null));
        self::assertFalse(CallbackSecret::allows('anything'));
    }

    public function testWithSecretOnlyTheMatchingSegmentIsAccepted(): void
    {
        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;

        self::assertTrue(CallbackSecret::allows(self::SECRET));
        self::assertFalse(CallbackSecret::allows(null), 'the bare route must stop working');
        self::assertFalse(CallbackSecret::allows('wrong'));
        self::assertFalse(CallbackSecret::allows(self::SECRET . 'x'));
        self::assertFalse(CallbackSecret::allows(''));
    }

    public function testRejectsWeakOrUnsafeSecrets(): void
    {
        foreach (['short', str_repeat('a', 23), str_repeat('a', 23) . '/', str_repeat('a', 20) . ' b!?', str_repeat('a', 30) . "\n"] as $weak) {
            $_ENV['DARAJA_CALLBACK_SECRET'] = $weak;
            try {
                CallbackSecret::assertValid();
                self::fail('Expected rejection of: ' . $weak);
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testAcceptsStrongSecretAndNoSecret(): void
    {
        CallbackSecret::assertValid();
        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;
        CallbackSecret::assertValid();

        $this->addToAssertionCount(1);
    }

    public function testCallbackUrlMustEndWithTheSecret(): void
    {
        self::assertTrue(CallbackSecret::callbackUrlIsBoundToSecret('https://x.test/api/v1/mpesa/callback'));

        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;
        self::assertTrue(CallbackSecret::callbackUrlIsBoundToSecret('https://x.test/api/v1/mpesa/callback/' . self::SECRET));
        self::assertFalse(CallbackSecret::callbackUrlIsBoundToSecret('https://x.test/api/v1/mpesa/callback'));
        self::assertFalse(CallbackSecret::callbackUrlIsBoundToSecret('https://x.test/api/v1/mpesa/callback/other'));
    }
}
