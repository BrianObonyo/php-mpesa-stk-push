<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\PaymentStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentStatusResultCodeTest extends TestCase
{
    /** @return array<string, array{?int, PaymentStatus}> */
    public static function codes(): array
    {
        return [
            'success' => [0, PaymentStatus::Successful],
            'cancelled by user' => [1032, PaymentStatus::Cancelled],
            'expired / timeout' => [1037, PaymentStatus::Expired],
            'insufficient funds' => [1, PaymentStatus::Failed],
            'wrong pin' => [2001, PaymentStatus::Failed],
            'missing code' => [null, PaymentStatus::Failed],
        ];
    }

    #[DataProvider('codes')]
    public function testMapsResultCodes(?int $code, PaymentStatus $expected): void
    {
        self::assertSame($expected, PaymentStatus::fromResultCode($code));
    }

    public function testFinalStates(): void
    {
        self::assertFalse(PaymentStatus::Pending->isFinal());
        self::assertFalse(PaymentStatus::Processing->isFinal());
        self::assertTrue(PaymentStatus::Successful->isFinal());
        self::assertTrue(PaymentStatus::Cancelled->isFinal());
    }
}
