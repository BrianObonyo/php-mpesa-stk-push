<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\DarajaSecurity;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class DarajaSecurityTest extends TestCase
{
    public function testTimestampIsGeneratedInNairobiTime(): void
    {
        $utc = new DateTimeImmutable('2026-12-03 21:30:00', new DateTimeZone('UTC'));

        self::assertSame('20261204003000', DarajaSecurity::timestamp($utc));
    }

    public function testPasswordIsBase64OfShortcodePasskeyTimestamp(): void
    {
        self::assertSame(
            base64_encode('174379secret20261204003000'),
            DarajaSecurity::password('174379', 'secret', '20261204003000'),
        );
    }
}
