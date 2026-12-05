<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Auth\ApiClient;
use App\Auth\ApiKey;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class ApiClientRepository
{
    public function __construct(private readonly PDO $database) {}

    /**
     * Creates a client and returns it together with its plaintext key. The key
     * cannot be recovered afterwards: only its hash is stored.
     *
     * @return array{client: ApiClient, key: string}
     */
    public function create(string $name): array
    {
        $name = trim($name);
        if (preg_match('/^[A-Za-z0-9 _.\-]{1,100}$/D', $name) !== 1) {
            throw new InvalidArgumentException('Name must be 1-100 characters: letters, digits, space and _ . -');
        }

        $insert = $this->database->prepare(
            'INSERT INTO api_clients (name, key_prefix, key_hash) VALUES (:name, :key_prefix, :key_hash)',
        );

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $generated = ApiKey::generate();
            try {
                $insert->execute([
                    'name' => $name,
                    'key_prefix' => $generated['prefix'],
                    'key_hash' => $generated['hash'],
                ]);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                    continue; // identifier collision: draw a new key
                }
                throw $exception;
            }

            return [
                'client' => new ApiClient((int) $this->database->lastInsertId(), $name, $generated['prefix']),
                'key' => $generated['key'],
            ];
        }

        throw new RuntimeException('Unable to generate a unique API key.');
    }

    /** @return array<string, mixed>|null */
    public function findByPrefix(string $prefix): ?array
    {
        $statement = $this->database->prepare('SELECT * FROM api_clients WHERE key_prefix = :prefix LIMIT 1');
        $statement->execute(['prefix' => $prefix]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** Records usage at most once a minute to avoid a write on every request. */
    public function touchLastUsed(int $clientId): void
    {
        $statement = $this->database->prepare(
            'UPDATE api_clients SET last_used_at = CURRENT_TIMESTAMP
             WHERE id = :id AND (last_used_at IS NULL OR last_used_at < DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 1 MINUTE))',
        );
        $statement->execute(['id' => $clientId]);
    }

    /** @param string $idOrPrefix numeric id or the 8-character key prefix */
    public function revoke(string $idOrPrefix): bool
    {
        $column = ctype_digit($idOrPrefix) ? 'id' : 'key_prefix';
        $statement = $this->database->prepare(
            "UPDATE api_clients SET status = 'revoked', revoked_at = CURRENT_TIMESTAMP
             WHERE {$column} = :value AND status = 'active'",
        );
        $statement->execute(['value' => $idOrPrefix]);

        return $statement->rowCount() > 0;
    }

    /** @return list<array<string, mixed>> never includes key hashes */
    public function all(): array
    {
        $rows = $this->database->query(
            'SELECT id, name, key_prefix, status, created_at, revoked_at, last_used_at FROM api_clients ORDER BY id',
        );

        return $rows === false ? [] : array_values($rows->fetchAll());
    }
}
