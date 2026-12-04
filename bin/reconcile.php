#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Config\Database;
use App\Repositories\PaymentRepository;
use App\Services\PaymentReconciliationService;
use App\Services\StkQueryService;
use App\Support\RateLimiter;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Africa/Nairobi');

$options = getopt('', ['older-than:', 'limit:', 'abandon-after:', 'dry-run', 'help']);
if ($options === false || isset($options['help'])) {
    fwrite(STDOUT, <<<'TXT'
    Usage: php bin/reconcile.php [--older-than=MINUTES] [--limit=N] [--abandon-after=MINUTES] [--dry-run]

      --older-than      Query payments with no result after this many minutes (default 3)
      --limit           Maximum payments handled per run, 1-500 (default 50)
      --abandon-after   Fail pending payments that never reached Daraja after this many minutes (default 30)
      --dry-run         Report what would change without writing anything

    Environment defaults: RECONCILE_AFTER_MINUTES, RECONCILE_BATCH_SIZE, RECONCILE_ABANDON_AFTER_MINUTES
    Exit codes: 0 ok, 1 errors during reconciliation, 2 invalid usage

    TXT);
    exit($options === false ? 2 : 0);
}

$intOption = static function (string $name, string $envName, int $default, int $min, int $max) use ($options): int {
    $raw = $options[$name] ?? ($_ENV[$envName] ?? $default);
    if (is_array($raw) || $raw === false || filter_var($raw, FILTER_VALIDATE_INT) === false) {
        fwrite(STDERR, "Invalid value for --{$name}\n");
        exit(2);
    }
    $value = (int) $raw;
    if ($value < $min || $value > $max) {
        fwrite(STDERR, "--{$name} must be between {$min} and {$max}\n");
        exit(2);
    }

    return $value;
};

$olderThan = $intOption('older-than', 'RECONCILE_AFTER_MINUTES', 3, 1, 1440);
$limit = $intOption('limit', 'RECONCILE_BATCH_SIZE', 50, 1, 500);
$abandonAfter = $intOption('abandon-after', 'RECONCILE_ABANDON_AFTER_MINUTES', 30, 1, 10080);
$dryRun = isset($options['dry-run']);

// Prevent overlapping runs (e.g. a slow cron job still running).
$lockPath = dirname(__DIR__) . '/var/reconcile.lock';
$lock = fopen($lockPath, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    fwrite(STDOUT, "Another reconcile run is in progress; exiting.\n");
    exit(0);
}

$database = Database::connection();
$service = new PaymentReconciliationService(new PaymentRepository($database), new StkQueryService());
$summary = $service->reconcile($olderThan, $limit, $dryRun, $abandonAfter);

fwrite(STDOUT, sprintf(
    "%s reconcile%s: checked=%d updated=%d still_pending=%d abandoned=%d errors=%d\n",
    date('c'),
    $dryRun ? ' (dry run)' : '',
    $summary['checked'],
    $summary['updated'],
    $summary['still_pending'],
    $summary['abandoned'],
    $summary['errors'],
));
foreach ($summary['details'] as $detail) {
    fwrite(STDOUT, sprintf("  %s %s\n", $detail['payment_id'], $detail['outcome']));
}

if (!$dryRun) {
    $purged = (new RateLimiter($database))->purgeExpired();
    if ($purged > 0) {
        fwrite(STDOUT, sprintf("Purged %d expired rate-limit rows.\n", $purged));
    }
}

flock($lock, LOCK_UN);
exit($summary['errors'] > 0 ? 1 : 0);
