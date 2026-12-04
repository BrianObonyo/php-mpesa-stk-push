<?php

declare(strict_types=1);

namespace App\Services;

use App\Domain\PaymentStatus;
use App\Repositories\PaymentRepository;
use App\Support\Logger;
use Throwable;

/**
 * Settles payments whose callback never arrived (or was lost) by asking
 * Daraja for the result with STK Query.
 */
final class PaymentReconciliationService
{
    public function __construct(
        private readonly PaymentRepository $repository,
        private readonly StkQueryService $query,
    ) {}

    /**
     * @param int $olderThanMinutes only payments untouched for this long are queried
     * @param int $abandonAfterMinutes pending payments that never reached Daraja are failed after this long
     * @return array{checked: int, updated: int, still_pending: int, abandoned: int, errors: int, details: list<array{payment_id: string, outcome: string}>}
     */
    public function reconcile(
        int $olderThanMinutes = 3,
        int $limit = 50,
        bool $dryRun = false,
        int $abandonAfterMinutes = 30,
    ): array {
        $summary = [
            'checked' => 0,
            'updated' => 0,
            'still_pending' => 0,
            'abandoned' => 0,
            'errors' => 0,
            'details' => [],
        ];

        foreach ($this->repository->findStuckPayments($olderThanMinutes, $limit) as $payment) {
            $publicId = (string) $payment['public_id'];
            $summary['checked']++;

            try {
                $response = $this->query->query((string) $payment['checkout_request_id']);
            } catch (DarajaException $exception) {
                if ($exception->isTransactionStillProcessing()) {
                    $summary['still_pending']++;
                    $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'still_processing'];
                    continue;
                }
                $summary = $this->recordError($summary, $publicId, $exception);
                continue;
            } catch (Throwable $exception) {
                $summary = $this->recordError($summary, $publicId, $exception);
                continue;
            }

            $resultCode = $response['ResultCode'] ?? null;
            if (!is_numeric($resultCode)) {
                $summary['still_pending']++;
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'no_result_yet'];
                continue;
            }

            $status = PaymentStatus::fromResultCode((int) $resultCode);
            if ($dryRun) {
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'would_become_' . $status->value];
                continue;
            }

            try {
                $applied = $this->repository->applyResultByCheckoutRequestId(
                    (string) $payment['checkout_request_id'],
                    (int) $resultCode,
                    isset($response['ResultDesc']) ? (string) $response['ResultDesc'] : null,
                );
            } catch (Throwable $exception) {
                $summary = $this->recordError($summary, $publicId, $exception);
                continue;
            }

            if ($applied) {
                $summary['updated']++;
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => $status->value];
            } else {
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'unchanged'];
            }
        }

        foreach ($this->repository->findAbandonedPayments($abandonAfterMinutes, $limit) as $payment) {
            $publicId = (string) $payment['public_id'];
            if ($dryRun) {
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'would_be_abandoned'];
                continue;
            }
            if ($this->repository->markFailed($publicId, null, 'Initiation did not complete.')) {
                $summary['abandoned']++;
                $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'abandoned'];
            }
        }

        return $summary;
    }

    /**
     * @param array{checked: int, updated: int, still_pending: int, abandoned: int, errors: int, details: list<array{payment_id: string, outcome: string}>} $summary
     * @return array{checked: int, updated: int, still_pending: int, abandoned: int, errors: int, details: list<array{payment_id: string, outcome: string}>}
     */
    private function recordError(array $summary, string $publicId, Throwable $exception): array
    {
        Logger::error('Reconciliation failed for payment ' . $publicId, $exception);
        $summary['errors']++;
        $summary['details'][] = ['payment_id' => $publicId, 'outcome' => 'error'];

        return $summary;
    }
}
