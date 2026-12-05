<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Auth\ApiClient;
use App\Auth\ApiKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiKeyTest extends TestCase
{
    public function testGeneratedKeyHasTheDocumentedFormat(): void
    {
        $generated = ApiKey::generate();

        self::assertMatchesRegularExpression('/^mpk_[0-9a-f]{8}_[0-9a-f]{48}$/', $generated['key']);
        self::assertSame($generated['prefix'], ApiKey::prefixOf($generated['key']));
        self::assertSame(hash('sha256', $generated['key']), $generated['hash']);
    }

    public function testKeysAreUnique(): void
    {
        $keys = [];
        for ($i = 0; $i < 200; $i++) {
            $keys[ApiKey::generate()['key']] = true;
        }

        self::assertCount(200, $keys);
    }

    /** @return array<string, array{string}> */
    public static function malformedKeys(): array
    {
        return [
            'empty' => [''],
            'no prefix' => ['abcdefgh_' . str_repeat('a', 48)],
            'wrong label' => ['key_12345678_' . str_repeat('a', 48)],
            'short secret' => ['mpk_12345678_' . str_repeat('a', 47)],
            'long secret' => ['mpk_12345678_' . str_repeat('a', 49)],
            'uppercase hex' => ['mpk_ABCDEF12_' . str_repeat('a', 48)],
            'non hex' => ['mpk_1234567g_' . str_repeat('a', 48)],
            'trailing junk' => ['mpk_12345678_' . str_repeat('a', 48) . 'x'],
            'newline injection' => ["mpk_12345678_" . str_repeat('a', 48) . "\n"],
        ];
    }

    #[DataProvider('malformedKeys')]
    public function testMalformedKeysAreRejected(string $key): void
    {
        self::assertNull(ApiKey::prefixOf($key));
    }

    public function testClientOwnsOnlyItsOwnPayments(): void
    {
        $client = new ApiClient(7, 'Shop', 'abcd1234');

        self::assertTrue($client->owns(['client_id' => 7]));
        self::assertTrue($client->owns(['client_id' => '7']));
        self::assertFalse($client->owns(['client_id' => 8]));
        self::assertFalse($client->owns(['client_id' => null]), 'legacy payments belong to nobody');
        self::assertFalse($client->owns([]));
    }
}
