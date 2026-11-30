<?php

declare(strict_types=1);

use App\\Http\\Kernel;

require dirname(__DIR__) . '/vendor/autoload.php';

$dotenv = Dotenv\\Dotenv::createImmutable(dirname(__DIR__));
$dotenv->safeLoad();

date_default_timezone_set($_ENV['APP_TIMEZONE'] ?? 'Africa/Nairobi');

$kernel = new Kernel();
$kernel->handle(
    $_SERVER['REQUEST_METHOD'] ?? 'GET',
    parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/'
);
