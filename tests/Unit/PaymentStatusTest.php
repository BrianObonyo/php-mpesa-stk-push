<?php

declare(strict_types=1);

namespace Tests\\Unit;

use App\\Domain\\PaymentStatus;
use PHPUnit\\Framework\\TestCase;

final class PaymentStatusTest extends TestCase
{
    public function testSuccessfulStatusHasExpectedValue(): void
    {
        self::assertSame('successful', PaymentStatus::Successful->value);
    }
}
