#!/usr/bin/env php
<?php

declare(strict_types=1);

use App\Config\Database;
use App\Repositories\ApiClientRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Africa/Nairobi');

$usage = <<<'TXT'
Manage API clients (each integrating app gets its own key).

Usage:
  php bin/clients.php create "<name>"      Create a client and print its API key (shown once)
  php bin/clients.php list                 List clients (never shows keys)
  php bin/clients.php revoke <id|prefix>   Disable a client's key immediately

TXT;

$command = $argv[1] ?? 'help';
if (in_array($command, ['help', '--help', '-h'], true)) {
    fwrite(STDOUT, $usage);
    exit(0);
}

$clients = new ApiClientRepository(Database::connection());

switch ($command) {
    case 'create':
        $name = $argv[2] ?? '';
        try {
            $created = $clients->create($name);
        } catch (InvalidArgumentException $exception) {
            fwrite(STDERR, $exception->getMessage() . "\n");
            exit(2);
        }
        fwrite(STDOUT, sprintf("Created client #%d \"%s\" (prefix %s).\n\n", $created['client']->id, $created['client']->name, $created['client']->keyPrefix));
        fwrite(STDOUT, "API key (shown ONCE; it cannot be recovered, so store it now):\n\n  {$created['key']}\n\n");
        fwrite(STDOUT, "Send it as:  Authorization: Bearer {$created['key']}\n");
        exit(0);

    case 'list':
        $rows = $clients->all();
        if ($rows === []) {
            fwrite(STDOUT, "No API clients yet. Create one with: php bin/clients.php create \"My Shop\"\n");
            exit(0);
        }
        fwrite(STDOUT, sprintf("%-4s %-30s %-10s %-8s %-20s %s\n", 'ID', 'NAME', 'PREFIX', 'STATUS', 'LAST USED', 'CREATED'));
        foreach ($rows as $row) {
            fwrite(STDOUT, sprintf(
                "%-4s %-30s %-10s %-8s %-20s %s\n",
                $row['id'],
                mb_substr((string) $row['name'], 0, 30),
                $row['key_prefix'],
                $row['status'],
                $row['last_used_at'] ?? 'never',
                $row['created_at'],
            ));
        }
        exit(0);

    case 'revoke':
        $target = $argv[2] ?? '';
        if ($target === '') {
            fwrite(STDERR, "Usage: php bin/clients.php revoke <id|prefix>\n");
            exit(2);
        }
        if ($clients->revoke($target)) {
            fwrite(STDOUT, "Revoked {$target}. Its key stops working immediately.\n");
            exit(0);
        }
        fwrite(STDERR, "No active client matches '{$target}'.\n");
        exit(1);

    default:
        fwrite(STDERR, "Unknown command '{$command}'.\n\n" . $usage);
        exit(2);
}
