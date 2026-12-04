<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ClientIp;
use PHPUnit\Framework\TestCase;

final class ClientIpTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        unset($_ENV['RATE_LIMIT_TRUST_PROXY']);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
    }

    public function testUsesRemoteAddrByDefaultAndIgnoresSpoofedHeader(): void
    {
        $server = ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4'];

        self::assertSame('203.0.113.9', ClientIp::resolve($server));
    }

    public function testTrustedProxyUsesTheLastForwardedEntry(): void
    {
        $_ENV['RATE_LIMIT_TRUST_PROXY'] = 'true';
        // The client tried to spoof 1.2.3.4; the trusted proxy appended the real address.
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7'];

        self::assertSame('198.51.100.7', ClientIp::resolve($server));
    }

    public function testInvalidForwardedValueFallsBackToRemoteAddr(): void
    {
        $_ENV['RATE_LIMIT_TRUST_PROXY'] = 'true';
        $server = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'not-an-ip'];

        self::assertSame('10.0.0.1', ClientIp::resolve($server));
    }

    public function testUnknownWhenNothingIsAvailable(): void
    {
        self::assertSame('unknown', ClientIp::resolve([]));
    }
}
