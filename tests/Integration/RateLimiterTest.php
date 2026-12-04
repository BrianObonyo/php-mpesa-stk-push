<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Support\RateLimiter;
use App\Support\RateLimitExceededException;

final class RateLimiterTest extends DatabaseTestCase
{
    private int $now = 1_800_000_000;

    private function limiter(): RateLimiter
    {
        $pdo = self::$pdo;
        self::assertNotNull($pdo);

        return new RateLimiter($pdo, fn(): int => $this->now);
    }

    public function testAllowsUpToTheLimitThenBlocks(): void
    {
        $limiter = $this->limiter();

        for ($i = 1; $i <= 3; $i++) {
            self::assertTrue($limiter->hit('ip', '203.0.113.9', 3, 60)['allowed'], "hit $i");
        }
        $blocked = $limiter->hit('ip', '203.0.113.9', 3, 60);

        self::assertFalse($blocked['allowed']);
        self::assertSame(4, $blocked['hits']);
    }

    public function testRetryAfterCountsDownToTheEndOfTheWindow(): void
    {
        $limiter = $this->limiter();
        $this->now = 1_800_000_000 - (1_800_000_000 % 60) + 20; // 20s into a window

        $result = $limiter->hit('ip', 'a', 1, 60);

        self::assertSame(40, $result['retry_after']);
    }

    public function testCounterResetsInTheNextWindow(): void
    {
        $limiter = $this->limiter();
        $limiter->hit('ip', 'a', 1, 60);
        self::assertFalse($limiter->hit('ip', 'a', 1, 60)['allowed']);

        $this->now += 60;

        self::assertTrue($limiter->hit('ip', 'a', 1, 60)['allowed']);
    }

    public function testBucketsAreIndependentPerIdentifierAndScope(): void
    {
        $limiter = $this->limiter();
        $limiter->hit('ip', 'a', 1, 60);

        self::assertTrue($limiter->hit('ip', 'b', 1, 60)['allowed'], 'different identifier');
        self::assertTrue($limiter->hit('phone', 'a', 1, 60)['allowed'], 'different scope');
    }

    public function testEnforceThrowsWithRetryAfter(): void
    {
        $limiter = $this->limiter();
        $limiter->enforce('ip', 'a', 1, 60);

        try {
            $limiter->enforce('ip', 'a', 1, 60);
            self::fail('Expected RateLimitExceededException');
        } catch (RateLimitExceededException $exception) {
            self::assertGreaterThanOrEqual(1, $exception->retryAfterSeconds());
            self::assertLessThanOrEqual(60, $exception->retryAfterSeconds());
        }
    }

    public function testRawIdentifiersAreNeverStored(): void
    {
        $this->limiter()->hit('phone', '254712345678', 5, 600);

        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM rate_limits WHERE bucket LIKE '%254712345678%'"));
        self::assertSame(64, strlen((string) $this->scalar('SELECT bucket FROM rate_limits LIMIT 1')));
    }

    public function testPurgeRemovesOnlyOldWindows(): void
    {
        $limiter = $this->limiter();
        $limiter->hit('ip', 'old', 5, 60);
        $this->now += 2 * 86400;
        $limiter->hit('ip', 'new', 5, 60);

        self::assertSame(1, $limiter->purgeExpired(86400));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM rate_limits'));
    }
}
