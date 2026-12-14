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

    public function createPendingPayment(string $phoneNumber, float $amount, ?string $accountReference = null): string
    {
        $publicId = $this->newUuid();
        $statement = $this->database->prepare(
            'INSERT INTO payments (public_id, phone_number, amount, account_reference, status)
             VALUES (:public_id, :phone_number, :amount, :account_reference, :status)',
        );
        $statement->execute([
            'public_id' => $publicId,
            'phone_number' => $phoneNumber,
            'amount' => number_format($amount, 2, '.', ''),
            'account_reference' => $accountReference,
            'status' => PaymentStatus::Pending->value,
        ]);
        return $publicId;
    }

    public function setCheckoutRequest(string $publicId, string $merchantRequestId, string $checkoutRequestId): bool
    {
        $statement = $this->database->prepare(
            'UPDATE payments
             SET merchant_request_id = :merchant_request_id,
                 checkout_request_id = :checkout_request_id,
                 status = :status,
                 updated_at = CURRENT_TIMESTAMP
             WHERE public_id = :public_id',
        );
        $statement->execute([
            'merchant_request_id' => $merchantRequestId,
            'checkout_request_id' => $checkoutRequestId,
            'status' => PaymentStatus::Processing->value,
            'public_id' => $publicId,
        ]);
        return $statement->rowCount() > 0;
    }

    /** @param array<string, mixed> $payload */
    public function processCallback(string $eventHash, array $payload): bool
    {
        $body = $payload['Body']['stkCallback'] ?? null;
        if (!is_array($body) || !isset($body['CheckoutRequestID'])) {
            throw new RuntimeException('Invalid M-Pesa callback structure.');
        }

        $checkoutRequestId = (string) $body['CheckoutRequestID'];
        $resultCode = isset($body['ResultCode']) ? (int) $body['ResultCode'] : null;
        $resultDescription = isset($body['ResultDesc']) ? (string) $body['ResultDesc'] : null;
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

        $this->database->beginTransaction();
        try {
            $insertEvent = $this->database->prepare(
                'INSERT INTO callback_events
                    (event_hash, checkout_request_id, payload, processed_at)
                 VALUES (:event_hash, :checkout_request_id, :payload, CURRENT_TIMESTAMP)',
            );
            try {
                $insertEvent->execute([
                    'event_hash' => $eventHash,
                    'checkout_request_id' => $checkoutRequestId,
                    'payload' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                ]);
            } catch (PDOException $exception) {
                if ((int) ($exception->errorInfo[1] ?? 0) !== 1062) {
                    throw $exception;
                }
                $this->database->rollBack();
                return false;
            }

            if ($this->findByCheckoutRequestId($checkoutRequestId) === null) {
                $this->database->commit();
                return false;
            }

            $update = $this->database->prepare(
                'UPDATE payments
                 SET mpesa_receipt_number = COALESCE(:mpesa_receipt_number, mpesa_receipt_number),
                     transaction_date = COALESCE(:transaction_date, transaction_date),
                     result_code = :result_code,
                     result_description = :result_description,
                     status = :status,
                     updated_at = CURRENT_TIMESTAMP
                 WHERE checkout_request_id = :checkout_request_id',
            );
            $update->execute([
                'mpesa_receipt_number' => $receipt,
                'transaction_date' => $transactionDate,
                'result_code' => $resultCode,
                'result_description' => $resultDescription,
                'status' => $resultCode === 0 ? PaymentStatus::Successful->value : PaymentStatus::Failed->value,
                'checkout_request_id' => $checkoutRequestId,
            ]);

            $this->database->commit();
            return true;
        } catch (Throwable $exception) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            throw $exception;
        }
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
