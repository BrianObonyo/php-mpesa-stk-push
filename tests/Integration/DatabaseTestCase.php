<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\PaymentRepository;
use App\Support\Logger;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * Base class for tests that need a real MySQL/MariaDB. Skipped automatically
 * when no test database is reachable. Configure with TEST_DB_HOST,
 * TEST_DB_PORT, TEST_DB_USER, TEST_DB_PASSWORD and TEST_DB_NAME.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected static ?PDO $pdo = null;
    protected PaymentRepository $repository;

    /** @var array<string, mixed> */
    private array $envBackup = [];

    private string $logFile = '';

    public static function setUpBeforeClass(): void
    {
        $host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
        $port = getenv('TEST_DB_PORT') ?: '3306';
        $user = getenv('TEST_DB_USER') ?: 'mpesa_test';
        $password = getenv('TEST_DB_PASSWORD');
        $password = $password === false ? 'mpesa_test' : $password;
        $name = getenv('TEST_DB_NAME') ?: 'mpesa_stk_push_test';

        try {
            $pdo = new PDO(sprintf('mysql:host=%s;port=%s;charset=utf8mb4', $host, $port), $user, $password, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ]);
        } catch (PDOException $exception) {
            // CI sets REQUIRE_TEST_DB=1 so an unreachable database fails the
            // build instead of silently skipping every integration test.
            if (getenv('REQUIRE_TEST_DB') === '1') {
                self::fail('Test database required but unreachable: ' . $exception->getMessage());
            }
            self::markTestSkipped('No test database available.');
        }

        // Always start from the current schema. The guard makes sure this can
        // never drop anything but a dedicated test database.
        if (!str_ends_with($name, '_test') || preg_match('/^[A-Za-z0-9_]+$/D', $name) !== 1) {
            self::fail('TEST_DB_NAME must be alphanumeric and end with "_test".');
        }
        $pdo->exec('DROP DATABASE IF EXISTS `' . $name . '`');

        $schema = (string) file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
        $pdo->exec(str_replace('mpesa_stk_push', $name, $schema));
        self::$pdo = $pdo;
    }

    protected function setUp(): void
    {
        $pdo = self::$pdo;
        self::assertNotNull($pdo);
        $pdo->exec('DELETE FROM callback_events');
        $pdo->exec('DELETE FROM rate_limits');
        $pdo->exec('DELETE FROM payments');
        $pdo->exec('DELETE FROM api_clients');
        $this->repository = new PaymentRepository($pdo);

        // Keep test noise out of the real application log.
        $this->logFile = sys_get_temp_dir() . '/mpesa-test-' . bin2hex(random_bytes(4)) . '.log';
        Logger::setPath($this->logFile);

        $this->envBackup = $_ENV;
        $_ENV['DARAJA_SHORTCODE'] = '174379';
        $_ENV['DARAJA_PASSKEY'] = 'test-passkey';
        $_ENV['DARAJA_CALLBACK_URL'] = 'https://example.com/api/v1/mpesa/callback';
        $_ENV['DARAJA_BASE_URL'] = 'https://sandbox.example.test';
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
        Logger::setPath(null);
        if ($this->logFile !== '' && is_file($this->logFile)) {
            unlink($this->logFile);
        }
    }

    protected function scalar(string $sql): mixed
    {
        $pdo = self::$pdo;
        self::assertNotNull($pdo);

        return $pdo->query($sql)->fetchColumn();
    }

    protected function paymentStatus(string $publicId): string
    {
        $payment = $this->repository->findByPublicId($publicId);
        self::assertNotNull($payment);

        return (string) $payment['status'];
    }

    /** Makes a payment look like it was last touched $minutes ago. */
    protected function age(string $publicId, int $minutes): void
    {
        $pdo = self::$pdo;
        self::assertNotNull($pdo);
        $statement = $pdo->prepare(
            'UPDATE payments
             SET updated_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL :m1 MINUTE),
                 created_at = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL :m2 MINUTE)
             WHERE public_id = :id',
        );
        $statement->bindValue('m1', $minutes, PDO::PARAM_INT);
        $statement->bindValue('m2', $minutes, PDO::PARAM_INT);
        $statement->bindValue('id', $publicId);
        $statement->execute();
    }
}
