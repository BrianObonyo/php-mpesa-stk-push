<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Logger;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LoggerTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = sys_get_temp_dir() . '/mpesa-logger-' . bin2hex(random_bytes(4)) . '.log';
        Logger::setPath($this->file);
    }

    protected function tearDown(): void
    {
        Logger::setPath(null);
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testWritesContextAndExceptionDetails(): void
    {
        Logger::error('Something failed', new RuntimeException('boom'));

        $contents = (string) file_get_contents($this->file);
        self::assertStringContainsString('ERROR Something failed', $contents);
        self::assertStringContainsString('RuntimeException: boom', $contents);
    }

    public function testNewlinesInMessagesCannotForgeLogLines(): void
    {
        Logger::error("first\nERROR forged line");

        $lines = file($this->file, FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        self::assertCount(1, $lines);
    }
}
