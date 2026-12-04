<?php

declare(strict_types=1);

namespace App\Support;

use PDO;

/**
 * Fixed-window rate limiter backed by MySQL, so it works across PHP-FPM
 * workers and containers without extra infrastructure.
 *
 * Note: a fixed window allows a short burst of up to twice the limit around a
 * window boundary. That is acceptable for abuse protection.
 */
final class RateLimiter
{
    /** @var callable(): int */
    private $clock;

    /** @param (callable(): int)|null $clock returns the current unix time (injectable for tests) */
    public function __construct(private readonly PDO $database, ?callable $clock = null)
    {
        $this->clock = $clock ?? static fn(): int => time();
    }

    /**
     * Records one hit and reports whether it is within the limit.
     *
     * @return array{allowed: bool, hits: int, retry_after: int}
     */
    public function hit(string $scope, string $identifier, int $maxHits, int $windowSeconds): array
    {
        $now = ($this->clock)();
        $windowStart = intdiv($now, $windowSeconds) * $windowSeconds;
        // Hash so raw phone numbers / IP addresses are never stored.
        $bucket = hash('sha256', $scope . '|' . $identifier . '|' . $windowSeconds);

        $upsert = $this->database->prepare(
            'INSERT INTO rate_limits (bucket, window_start, hits) VALUES (:bucket, :window_start, 1)
             ON DUPLICATE KEY UPDATE hits = hits + 1',
        );
        $upsert->execute(['bucket' => $bucket, 'window_start' => $windowStart]);

        $select = $this->database->prepare(
            'SELECT hits FROM rate_limits WHERE bucket = :bucket AND window_start = :window_start',
        );
        $select->execute(['bucket' => $bucket, 'window_start' => $windowStart]);
        $hits = (int) $select->fetchColumn();

        return [
            'allowed' => $hits <= $maxHits,
            'hits' => $hits,
            'retry_after' => max(1, $windowStart + $windowSeconds - $now),
        ];
    }

    /** Hits and throws when over the limit. */
    public function enforce(string $scope, string $identifier, int $maxHits, int $windowSeconds): void
    {
        $result = $this->hit($scope, $identifier, $maxHits, $windowSeconds);
        if (!$result['allowed']) {
            throw new RateLimitExceededException($result['retry_after']);
        }
    }

    /** Removes windows older than $olderThanSeconds. Returns the number of rows deleted. */
    public function purgeExpired(int $olderThanSeconds = 86400): int
    {
        $statement = $this->database->prepare('DELETE FROM rate_limits WHERE window_start < :cutoff');
        $statement->execute(['cutoff' => max(0, ($this->clock)() - $olderThanSeconds)]);

        return $statement->rowCount();
    }
}
