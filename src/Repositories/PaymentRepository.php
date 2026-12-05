<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\PaymentStatus;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class PaymentRepository
{
    public function __construct(private readonly PDO $database) {}

    /** @return array<string, mixed>|null */
    public function findByPublicId(string $publicId): ?array
    {
        $statement = $this->database->prepare('SELECT * FROM payments WHERE public_id = :public_id LIMIT 1');
        $statement->execute(['public_id' => $publicId]);
        $payment = $statement->fetch();
        return $payment === false ? null : $payment;
    }

    /** @return array<string, mixed>|null */
    public function findByCheckoutRequestId(string $checkoutRequestId): ?array
    {
        $statement = $this->database->prepare('SELECT * FROM payments WHERE checkout_request_id = :checkout_request_id LIMIT 1');
        $statement->execute(['checkout_request_id' => $checkoutRequestId]);
        $payment = $statement->fetch();
        return $payment === false ? null : $payment;
    }

    /**
     * Payments that were sent to Daraja but have no final result yet.
     *
     * @return list<array<string, mixed>>
     */
    public function findStuckPayments(int $olderThanMinutes, int $limit): array
    {
        $statement = $this->database->prepare(
            'SELECT * FROM payments
             WHERE status = :status
               AND checkout_request_id IS NOT NULL
               AND updated_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL :minutes MINUTE)
             ORDER BY updated_at ASC
             LIMIT :row_limit',
        );
        $statement->bindValue('status', PaymentStatus::Processing->value);
        $statement->bindValue('minutes', $olderThanMinutes, PDO::PARAM_INT);
        $statement->bindValue('row_limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_values($statement->fetchAll());
    }

    /**
     * Payments that were recorded but never reached Daraja (no checkout id),
     * e.g. because the process died between the insert and the API call.
     *
     * @return list<array<string, mixed>>
     */
    public function findAbandonedPayments(int $olderThanMinutes, int $limit): array
    {
        $statement = $this->database->prepare(
            'SELECT * FROM payments
             WHERE status = :status
               AND checkout_request_id IS NULL
               AND created_at <= DATE_SUB(CURRENT_TIMESTAMP, INTERVAL :minutes MINUTE)
             ORDER BY created_at ASC
             LIMIT :row_limit',
        );
        $statement->bindValue('status', PaymentStatus::Pending->value);
        $statement->bindValue('minutes', $olderThanMinutes, PDO::PARAM_INT);
        $statement->bindValue('row_limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_values($statement->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function findByIdempotencyKey(string $idempotencyKey, ?int $clientId = null): ?array
    {
        // `<=>` is NULL-safe equality, so keys are looked up per client (or among unauthenticated requests).
        $statement = $this->database->prepare(
            'SELECT * FROM payments WHERE idempotency_key = :key AND client_id <=> :client_id LIMIT 1',
        );
        $statement->execute(['key' => $idempotencyKey, 'client_id' => $clientId]);
        $payment = $statement->fetch();

        return $payment === false ? null : $payment;
    }

    /** @throws DuplicateIdempotencyKeyException when the idempotency key is already stored */
    public function createPendingPayment(
        string $phoneNumber,
        float $amount,
        ?string $accountReference = null,
        ?string $idempotencyKey = null,
        ?string $requestFingerprint = null,
        ?int $clientId = null,
    ): string {
        $publicId = $this->newUuid();
        $statement = $this->database->prepare(
            'INSERT INTO payments (public_id, client_id, phone_number, amount, account_reference, status, idempotency_key, request_fingerprint)
             VALUES (:public_id, :client_id, :phone_number, :amount, :account_reference, :status, :idempotency_key, :request_fingerprint)',
        );
        try {
            $statement->execute([
                'public_id' => $publicId,
                'client_id' => $clientId,
                'phone_number' => $phoneNumber,
                'amount' => number_format($amount, 2, '.', ''),
                'account_reference' => $accountReference,
                'status' => PaymentStatus::Pending->value,
                'idempotency_key' => $idempotencyKey,
                'request_fingerprint' => $requestFingerprint,
            ]);
        } catch (PDOException $exception) {
            if ($idempotencyKey !== null && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new DuplicateIdempotencyKeyException('Idempotency key already used.', 0, $exception);
            }
            throw $exception;
        }

        return $publicId;
    }

    /**
     * Links the Daraja IDs to a payment and then applies any callback that
     * arrived before this link existed (callbacks can beat the STK response).
     */
    public function setCheckoutRequest(string $publicId, string $merchantRequestId, string $checkoutRequestId): bool
    {
        $statement = $this->database->prepare(
            'UPDATE payments
             SET merchant_request_id = :merchant_request_id,
                 checkout_request_id = :checkout_request_id,
                 status = :status,
                 updated_at = CURRENT_TIMESTAMP
             WHERE public_id = :public_id AND status = :pending',
        );
        $statement->execute([
            'merchant_request_id' => $merchantRequestId,
            'checkout_request_id' => $checkoutRequestId,
            'status' => PaymentStatus::Processing->value,
            'public_id' => $publicId,
            'pending' => PaymentStatus::Pending->value,
        ]);
        $linked = $statement->rowCount() > 0;

        if ($linked) {
            $this->applyStoredCallbacks($checkoutRequestId);
        }

        return $linked;
    }

    /** Marks a payment as failed unless it already reached a successful state. */
    public function markFailed(string $publicId, ?int $resultCode, string $description): bool
    {
        $statement = $this->database->prepare(
            'UPDATE payments
             SET status = :status,
                 result_code = COALESCE(:result_code, result_code),
                 result_description = :result_description,
                 updated_at = CURRENT_TIMESTAMP
             WHERE public_id = :public_id AND status IN (:pending, :processing)',
        );
        $statement->execute([
            'status' => PaymentStatus::Failed->value,
            'result_code' => $resultCode,
            'result_description' => mb_substr($description, 0, 255),
            'public_id' => $publicId,
            'pending' => PaymentStatus::Pending->value,
            'processing' => PaymentStatus::Processing->value,
        ]);

        return $statement->rowCount() > 0;
    }

    /** @param array<string, mixed> $payload
     *  @return bool true when the callback was applied to a payment
     */
    public function processCallback(string $eventHash, array $payload): bool
    {
        $result = $this->parseCallback($payload);

        $this->database->beginTransaction();
        try {
            // The event is stored unprocessed. It is only marked processed once
            // it has actually been applied to a payment.
            $insertEvent = $this->database->prepare(
                'INSERT INTO callback_events (event_hash, checkout_request_id, payload)
                 VALUES (:event_hash, :checkout_request_id, :payload)',
            );
            try {
                $insertEvent->execute([
                    'event_hash' => $eventHash,
                    'checkout_request_id' => $result['checkout_request_id'],
                    'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
                $this->database->rollBack();
                return false;
            }
            $eventId = (int) $this->database->lastInsertId();

            if ($this->findByCheckoutRequestId($result['checkout_request_id']) === null) {
                // Payment not linked yet: keep the event unprocessed so that
                // setCheckoutRequest() can apply it as soon as the link exists.
                $this->database->commit();
                return false;
            }

            $this->applyResult($result);
            $this->markEventProcessed($eventId);

            $this->database->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
    }

    /** Applies result data (from a callback or an STK Query) to a payment. */
    public function applyResultByCheckoutRequestId(
        string $checkoutRequestId,
        ?int $resultCode,
        ?string $resultDescription,
        ?string $receipt = null,
        ?string $transactionDate = null,
    ): bool {
        return $this->applyResult([
            'checkout_request_id' => $checkoutRequestId,
            'result_code' => $resultCode,
            'result_description' => $resultDescription,
            'receipt' => $receipt,
            'transaction_date' => $transactionDate,
        ]);
    }

    private function applyStoredCallbacks(string $checkoutRequestId): void
    {
        $select = $this->database->prepare(
            'SELECT id, payload FROM callback_events
             WHERE checkout_request_id = :checkout_request_id AND processed_at IS NULL
             ORDER BY id ASC',
        );
        $select->execute(['checkout_request_id' => $checkoutRequestId]);
        $events = $select->fetchAll();

        foreach ($events as $event) {
            $payload = json_decode((string) $event['payload'], true);
            if (!is_array($payload)) {
                continue;
            }
            $this->database->beginTransaction();
            try {
                $this->applyResult($this->parseCallback($payload));
                $this->markEventProcessed((int) $event['id']);
                $this->database->commit();
            } catch (Throwable $exception) {
                if ($this->database->inTransaction()) {
                    $this->database->rollBack();
                }
                throw $exception;
            }
        }
    }

    /** @param array{checkout_request_id: string, result_code: ?int, result_description: ?string, receipt: ?string, transaction_date: ?string} $result */
    private function applyResult(array $result): bool
    {
        // A payment that is already successful is never overwritten by a late,
        // duplicate or conflicting result.
        $update = $this->database->prepare(
            'UPDATE payments
             SET mpesa_receipt_number = COALESCE(:mpesa_receipt_number, mpesa_receipt_number),
                 transaction_date = COALESCE(:transaction_date, transaction_date),
                 result_code = :result_code,
                 result_description = :result_description,
                 status = :status,
                 updated_at = CURRENT_TIMESTAMP
             WHERE checkout_request_id = :checkout_request_id AND status <> :successful',
        );
        $update->execute([
            'mpesa_receipt_number' => $result['receipt'],
            'transaction_date' => $result['transaction_date'],
            'result_code' => $result['result_code'],
            'result_description' => $result['result_description'] === null
                ? null
                : mb_substr($result['result_description'], 0, 255),
            'status' => PaymentStatus::fromResultCode($result['result_code'])->value,
            'checkout_request_id' => $result['checkout_request_id'],
            'successful' => PaymentStatus::Successful->value,
        ]);
        if ($update->rowCount() > 0) {
            return true;
        }

        // The payment may already be successful (e.g. confirmed through STK
        // Query, which carries no receipt). A later callback may still supply
        // the receipt number and date; fill them in without changing status.
        if ($result['result_code'] === 0) {
            $fill = $this->database->prepare(
                'UPDATE payments
                 SET mpesa_receipt_number = COALESCE(mpesa_receipt_number, :mpesa_receipt_number),
                     transaction_date = COALESCE(transaction_date, :transaction_date),
                     updated_at = CURRENT_TIMESTAMP
                 WHERE checkout_request_id = :checkout_request_id
                   AND status = :successful
                   AND (mpesa_receipt_number IS NULL OR transaction_date IS NULL)',
            );
            $fill->execute([
                'mpesa_receipt_number' => $result['receipt'],
                'transaction_date' => $result['transaction_date'],
                'checkout_request_id' => $result['checkout_request_id'],
                'successful' => PaymentStatus::Successful->value,
            ]);

            return $fill->rowCount() > 0;
        }

        return false;
    }

    private function markEventProcessed(int $eventId): void
    {
        $statement = $this->database->prepare(
            'UPDATE callback_events SET processed_at = CURRENT_TIMESTAMP WHERE id = :id AND processed_at IS NULL',
        );
        $statement->execute(['id' => $eventId]);
    }

    /** @param array<string, mixed> $payload
     *  @return array{checkout_request_id: string, result_code: ?int, result_description: ?string, receipt: ?string, transaction_date: ?string}
     */
    private function parseCallback(array $payload): array
    {
        $body = $payload['Body']['stkCallback'] ?? null;
        if (!is_array($body) || !isset($body['CheckoutRequestID'])) {
            throw new RuntimeException('Invalid M-Pesa callback structure.');
        }

        $receipt = null;
        $transactionDate = null;
        $items = $body['CallbackMetadata']['Item'] ?? [];
        if (is_array($items)) {
            foreach ($items as $item) {
                if (!is_array($item) || !isset($item['Name'])) {
                    continue;
                }
                if ($item['Name'] === 'MpesaReceiptNumber') {
                    $receipt = isset($item['Value']) ? (string) $item['Value'] : null;
                }
                if ($item['Name'] === 'TransactionDate') {
                    $transactionDate = $this->formatTransactionDate($item['Value'] ?? null);
                }
            }
        }

        return [
            'checkout_request_id' => (string) $body['CheckoutRequestID'],
            'result_code' => isset($body['ResultCode']) ? (int) $body['ResultCode'] : null,
            'result_description' => isset($body['ResultDesc']) ? (string) $body['ResultDesc'] : null,
            'receipt' => $receipt,
            'transaction_date' => $transactionDate,
        ];
    }

    private function newUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20),
        );
    }

    private function formatTransactionDate(mixed $value): ?string
    {
        if (!is_numeric($value)) {
            return null;
        }
        $raw = (string) $value;
        if (strlen($raw) !== 14) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!YmdHis', $raw, new \DateTimeZone('Africa/Nairobi'));
        return $date === false
            ? null
            : $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
