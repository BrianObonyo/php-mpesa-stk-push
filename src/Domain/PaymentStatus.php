<?php

declare(strict_types=1);

namespace App\Domain;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Processing = 'processing';
    case Successful = 'successful';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    /** Maps a Daraja STK callback / query ResultCode to a final payment status. */
    public static function fromResultCode(?int $resultCode): self
    {
        return match ($resultCode) {
            0 => self::Successful,
            1032 => self::Cancelled,
            1037 => self::Expired,
            default => self::Failed,
        };
    }

    public function isFinal(): bool
    {
        return $this !== self::Pending && $this !== self::Processing;
    }
}
