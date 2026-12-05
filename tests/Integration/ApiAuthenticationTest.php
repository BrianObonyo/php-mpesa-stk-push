<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Auth\ApiAuthenticator;
use App\Auth\AuthenticationException;
use App\Repositories\ApiClientRepository;
use App\Support\RateLimiter;
use App\Support\RateLimitExceededException;
use InvalidArgumentException;

final class ApiAuthenticationTest extends DatabaseTestCase
{
    private ApiClientRepository $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $pdo = self::$pdo;
        self::assertNotNull($pdo);
        $this->clients = new ApiClientRepository($pdo);
        $_ENV['API_AUTH_REQUIRED'] = 'true';
        unset($_ENV['RATE_LIMIT_ENABLED'], $_ENV['RATE_LIMIT_AUTHFAIL_MAX']);
    }

    private function authenticator(bool $withLimiter = false): ApiAuthenticator
    {
        $pdo = self::$pdo;
        self::assertNotNull($pdo);

        return new ApiAuthenticator($this->clients, $withLimiter ? new RateLimiter($pdo) : null);
    }

    /** @return array<string, string> */
    private function bearer(string $key): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer ' . $key, 'REMOTE_ADDR' => '203.0.113.9'];
    }

    private function assertRejected(array $server, bool $withLimiter = false): void
    {
        try {
            $this->authenticator($withLimiter)->authenticate($server);
            self::fail('Expected AuthenticationException');
        } catch (AuthenticationException) {
            $this->addToAssertionCount(1);
        }
    }

    public function testValidKeyAuthenticatesTheRightClient(): void
    {
        $shopA = $this->clients->create('Shop A');
        $shopB = $this->clients->create('Shop B');

        $client = $this->authenticator()->authenticate($this->bearer($shopB['key']));

        self::assertNotNull($client);
        self::assertSame($shopB['client']->id, $client->id);
        self::assertSame('Shop B', $client->name);
        self::assertNotSame($shopA['client']->id, $client->id);
    }

    public function testKeyIsOnlyStoredAsAHash(): void
    {
        $created = $this->clients->create('Shop');

        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM api_clients WHERE key_hash = '" . $created['key'] . "'"));
        self::assertSame(hash('sha256', $created['key']), $this->scalar('SELECT key_hash FROM api_clients'));
        foreach ($this->clients->all() as $row) {
            self::assertArrayNotHasKey('key_hash', $row);
        }
    }

    public function testLastUsedIsRecorded(): void
    {
        $created = $this->clients->create('Shop');
        self::assertNull($this->scalar('SELECT last_used_at FROM api_clients'));

        $this->authenticator()->authenticate($this->bearer($created['key']));

        self::assertNotNull($this->scalar('SELECT last_used_at FROM api_clients'));
    }

    public function testMissingOrMalformedCredentialsAreRejected(): void
    {
        $created = $this->clients->create('Shop');
        $secretPart = substr($created['key'], 13);

        $this->assertRejected(['REMOTE_ADDR' => '203.0.113.9']);
        $this->assertRejected(['HTTP_AUTHORIZATION' => '', 'REMOTE_ADDR' => '203.0.113.9']);
        $this->assertRejected(['HTTP_AUTHORIZATION' => 'Basic ' . base64_encode('a:b')]);
        $this->assertRejected(['HTTP_AUTHORIZATION' => $created['key']], false);
        $this->assertRejected($this->bearer('not-a-key'));
        $this->assertRejected($this->bearer(substr($created['key'], 0, -1)));
        $this->assertRejected($this->bearer('mpk_' . $created['client']->keyPrefix . '_' . strrev($secretPart)));
        $this->assertRejected($this->bearer('mpk_00000000_' . str_repeat('a', 48)));
    }

    public function testWrongSecretWithTheRightPrefixIsRejected(): void
    {
        $created = $this->clients->create('Shop');
        $forged = 'mpk_' . $created['client']->keyPrefix . '_' . str_repeat('0', 48);

        $this->assertRejected($this->bearer($forged));
    }

    public function testRevokedKeyStopsWorkingImmediately(): void
    {
        $created = $this->clients->create('Shop');
        self::assertNotNull($this->authenticator()->authenticate($this->bearer($created['key'])));

        self::assertTrue($this->clients->revoke((string) $created['client']->id));

        $this->assertRejected($this->bearer($created['key']));
        self::assertFalse($this->clients->revoke((string) $created['client']->id), 'already revoked');
    }

    public function testRevokeByPrefixAndUnknownTarget(): void
    {
        $created = $this->clients->create('Shop');

        self::assertFalse($this->clients->revoke('deadbeef'));
        self::assertTrue($this->clients->revoke($created['client']->keyPrefix));
    }

    public function testRevokingOneClientDoesNotAffectAnother(): void
    {
        $a = $this->clients->create('A');
        $b = $this->clients->create('B');
        $this->clients->revoke((string) $a['client']->id);

        self::assertNotNull($this->authenticator()->authenticate($this->bearer($b['key'])));
    }

    public function testHeaderVariantsAreAccepted(): void
    {
        $created = $this->clients->create('Shop');

        self::assertNotNull($this->authenticator()->authenticate(['HTTP_AUTHORIZATION' => 'bearer ' . $created['key']]));
        self::assertNotNull($this->authenticator()->authenticate(['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer ' . $created['key']]));
    }

    public function testAuthenticationCanBeSwitchedOffForLocalDevelopment(): void
    {
        $_ENV['API_AUTH_REQUIRED'] = 'false';

        self::assertNull($this->authenticator()->authenticate([]));
        self::assertNull($this->authenticator()->authenticate($this->bearer('garbage')));
    }

    public function testAuthenticationIsRequiredByDefault(): void
    {
        unset($_ENV['API_AUTH_REQUIRED']);

        $this->assertRejected([]);
    }

    public function testRepeatedFailuresFromOneIpAreThrottled(): void
    {
        $_ENV['RATE_LIMIT_AUTHFAIL_MAX'] = '3';
        $bad = $this->bearer('mpk_00000000_' . str_repeat('a', 48));

        for ($i = 0; $i < 3; $i++) {
            $this->assertRejected($bad, true);
        }

        $this->expectException(RateLimitExceededException::class);
        $this->authenticator(true)->authenticate($bad);
    }

    public function testSuccessfulRequestsDoNotCountAsFailures(): void
    {
        $_ENV['RATE_LIMIT_AUTHFAIL_MAX'] = '2';
        $created = $this->clients->create('Shop');

        for ($i = 0; $i < 10; $i++) {
            self::assertNotNull($this->authenticator(true)->authenticate($this->bearer($created['key'])));
        }
        $this->assertRejected($this->bearer('mpk_00000000_' . str_repeat('a', 48)), true);
    }

    public function testClientNamesAreValidated(): void
    {
        foreach (['', '   ', str_repeat('a', 101), "bad\nname", 'semi;colon', '<script>'] as $bad) {
            try {
                $this->clients->create($bad);
                self::fail('Expected rejection of: ' . $bad);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM api_clients'));
    }
}
