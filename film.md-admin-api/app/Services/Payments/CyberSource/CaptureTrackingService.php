<?php

namespace App\Services\Payments\CyberSource;

use App\Models\PaymentTopUp;
use App\Models\Wallet;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Follows every captured card payment until CyberSource sends it to clearing. After the capture the
 * transaction is PENDING; the next batch turns it TRANSMITTED (sent to the acquirer for clearing).
 * Victoriabank checks exactly this on each test case, so we read it back and keep it on the top-up:
 * raw_details.capture_status / capture_checked_at / capture_transmitted_at.
 */
class CaptureTrackingService
{
    /** Statuses after which the capture is not followed any more. */
    public const FINAL_STATUSES = ['TRANSMITTED', 'SETTLED', 'VOIDED', 'BATCH_ERROR', 'DECLINED', 'FAILED', 'REVERSED'];

    /** A capture still not transmitted after this many hours is an issue for payments:health. */
    public const ALERT_AFTER_HOURS = 36;

    public function __construct(protected CyberSourceSdkFactory $sdk) {}

    /** @return array{checked: int, transmitted: int, pending: int, errors: int} */
    public function track(int $limit = 100): array
    {
        $stats = ['checked' => 0, 'transmitted' => 0, 'pending' => 0, 'errors' => 0];

        $this->candidates()
            ->take(max(1, $limit))
            ->each(function (PaymentTopUp $topUp) use (&$stats): void {
                $status = $this->check($topUp);
                $stats['checked']++;

                match (true) {
                    $status === null => $stats['errors']++,
                    in_array($status, self::FINAL_STATUSES, true) => $stats['transmitted']++,
                    default => $stats['pending']++,
                };
            });

        return $stats;
    }

    /** Paid card top-ups of the last 10 days whose capture has not reached clearing yet. */
    public function candidates(): Collection
    {
        return PaymentTopUp::query()
            ->where('provider', PaymentTopUp::PROVIDER_CYBERSOURCE)
            ->whereIn('status', [PaymentTopUp::STATUS_PAID, PaymentTopUp::STATUS_REFUNDED])
            ->whereNotNull('credited_at')
            ->where('created_at', '>=', now()->subDays(10))
            ->oldest('id')
            ->get()
            ->filter(fn (PaymentTopUp $topUp): bool => $this->captureId($topUp) !== null
                && ! in_array((string) (((array) $topUp->raw_details)['capture_status'] ?? ''), self::FINAL_STATUSES, true))
            ->values();
    }

    /** The id that carries the capture: our separate capture (AUTH mode), or the sale itself (CAPTURE mode). */
    public function captureId(PaymentTopUp $topUp): ?string
    {
        $details = (array) $topUp->raw_details;
        $id = $details['capture_id'] ?? (((bool) (((array) $topUp->raw_request)['capture'] ?? false)) ? $topUp->provider_checkout_id : null);

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** Reads the capture once; returns its status (null when CyberSource did not answer usefully). */
    public function check(PaymentTopUp $topUp): ?string
    {
        $id = $this->captureId($topUp);
        if ($id === null) {
            return null;
        }

        try {
            $response = $this->sdk->make((string) ($topUp->currency ?: Wallet::DEFAULT_CURRENCY))->getTransaction($id);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource capture status check failed', ['top_up_uuid' => $topUp->uuid, 'message' => $exception->getMessage()]);

            return null;
        }

        if ((int) ($response['httpStatus'] ?? 0) !== 200 || ! is_array($response['data'] ?? null)) {
            // 404 right after the capture: not searchable yet.
            $this->remember($topUp, null);

            return null;
        }

        $status = self::statusOf($response['data']);
        $this->remember($topUp, $status);

        return $status;
    }

    /** applicationInformation.status, or the status of the ics_bill application. */
    public static function statusOf(array $tx): ?string
    {
        $info = (array) ($tx['applicationInformation'] ?? []);
        foreach ((array) ($info['applications'] ?? []) as $app) {
            if (is_array($app) && ($app['name'] ?? null) === 'ics_bill' && is_string($app['status'] ?? null) && $app['status'] !== '') {
                return strtoupper($app['status']);
            }
        }

        if (is_string($info['status'] ?? null) && $info['status'] !== '') {
            return strtoupper($info['status']);
        }

        $event = $tx['processorInformation']['eventStatus'] ?? null;

        return is_string($event) && $event !== '' ? strtoupper($event) : null;
    }

    protected function remember(PaymentTopUp $topUp, ?string $status): void
    {
        $details = (array) $topUp->fresh()?->raw_details;
        $details['capture_checked_at'] = now()->toIso8601String();

        if ($status !== null) {
            $details['capture_status'] = $status;
            if (in_array($status, self::FINAL_STATUSES, true) && blank($details['capture_transmitted_at'] ?? null)) {
                $details['capture_transmitted_at'] = now()->toIso8601String();
            }
        }

        $topUp->forceFill(['raw_details' => $details])->save();

        if ($status === 'BATCH_ERROR') {
            Log::channel('payments')->critical('CyberSource capture rejected by the batch', ['top_up_uuid' => $topUp->uuid, 'capture_id' => $this->captureId($topUp)]);
        }
    }
}
