<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\Kernel;
use App\Support\Logger;
use PHPUnit\Framework\TestCase;

final class KernelCallbackRoutingTest extends TestCase
{
    private const SECRET = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4e5f6';

    /** @var array<string, mixed> */
    private array $envBackup = [];

    private string $logFile = '';

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $this->logFile = sys_get_temp_dir() . '/mpesa-kernel-' . bin2hex(random_bytes(4)) . '.log';
        Logger::setPath($this->logFile);
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        Logger::setPath(null);
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    private function dispatch(string $path): string
    {
        ob_start();
        (new Kernel())->handle('POST', $path);

        return (string) ob_get_clean();
    }

    public function testBareRouteIsRejectedOnceASecretIsConfigured(): void
    {
        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;

        self::assertSame('{"error":"Not found"}', $this->dispatch('/api/v1/mpesa/callback'));
        self::assertSame(404, http_response_code());
    }

    public function testWrongSecretIsRejectedAndNeverLogged(): void
    {
        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;

        self::assertSame('{"error":"Not found"}', $this->dispatch('/api/v1/mpesa/callback/guess-12345'));

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('WARNING Rejected M-Pesa callback', $log);
        self::assertStringNotContainsString('guess-12345', $log);
        self::assertStringNotContainsString(self::SECRET, $log);
    }

    public function testCorrectSecretReachesTheCallbackController(): void
    {
        $_ENV['DARAJA_CALLBACK_SECRET'] = self::SECRET;

        // No request body in the CLI, so the controller answers 400 "Empty callback body".
        $output = $this->dispatch('/api/v1/mpesa/callback/' . self::SECRET);

        self::assertStringContainsString('Empty callback body', $output);
    }

    public function testBareRouteStillWorksWhenNoSecretIsConfigured(): void
    {
        unset($_ENV['DARAJA_CALLBACK_SECRET']);

        self::assertStringContainsString('Empty callback body', $this->dispatch('/api/v1/mpesa/callback'));
    }

    public function testSecretSegmentIsRejectedWhenNoSecretIsConfigured(): void
    {
        unset($_ENV['DARAJA_CALLBACK_SECRET']);

        self::assertSame('{"error":"Not found"}', $this->dispatch('/api/v1/mpesa/callback/anything'));
    }
}
