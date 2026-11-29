<?php

namespace App\Services\Payments;

use App\Mail\PaymentsAlertMail;
use App\Models\PaymentRefund;
use App\Models\PaymentTopUp;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * What a human must look at (bank guide §11.3: alert on orders left unknown > 10 min):
 *  - top-ups still "processing" with a bank transaction already known (money may have moved);
 *  - refunds whose outcome stayed unknown for more than 30 minutes;
 *  - payments that should have been voided / reversed but could not be;
 *  - payments that did not match their top-up (amount / reference).
 * Each issue is alerted once every 6 hours at most.
 */
class PaymentHealthService
{
    /** @return Collection<int, array{key: string, title: string, detail: string}> */
    public function issues(): Collection
    {
        $issues = collect();

        PaymentTopUp::query()
            ->whereIn('provider', [PaymentTopUp::PROVIDER_CYBERSOURCE, PaymentTopUp::PROVIDER_MIA])
            ->where('status', PaymentTopUp::STATUS_PROCESSING)
            ->where('updated_at', '<=', now()->subMinutes(10))
            ->where('created_at', '>=', now()->subDays(7))
            ->where(function ($query): void {
                $query->where('provider_status', 'like', 'confirming:%')
                    ->orWhereIn('provider_status', ['amount_mismatch', 'result_mismatch']);
            })
            ->get()
            ->each(function (PaymentTopUp $topUp) use ($issues): void {
                $issues->push([
                    'key' => 'topup-'.$topUp->uuid,
                    'title' => 'Plată neconfirmată > 10 min',
                    'detail' => sprintf('%s %.2f %s, %s, stare bancă: %s, tranzacție: %s', $topUp->provider_reference, $topUp->amount, $topUp->currency,
                        $topUp->provider, $topUp->provider_status, $topUp->provider_checkout_id ?? $topUp->qr_extension_uuid ?? '—'),
                ]);
            });

        PaymentTopUp::query()
            ->whereNotNull('raw_callback')
            ->where('updated_at', '>=', now()->subDays(7))
            ->get()
            ->filter(fn (PaymentTopUp $topUp): bool => isset(((array) $topUp->raw_callback)['release_failed']))
            ->each(function (PaymentTopUp $topUp) use ($issues): void {
                $issues->push([
                    'key' => 'release-'.$topUp->uuid,
                    'title' => 'Plată de anulat manual (void / reversal eșuat)',
                    'detail' => sprintf('%s, tranzacție CyberSource %s — anulați din Business Center.', $topUp->provider_reference,
                        ((array) $topUp->raw_callback)['release_failed']['payment_id'] ?? '—'),
                ]);
            });

        PaymentRefund::query()
            ->where('status', PaymentRefund::STATUS_REQUESTED)
            ->where('created_at', '<=', now()->subMinutes(30))
            ->get()
            ->each(function (PaymentRefund $refund) use ($issues): void {
                $issues->push([
                    'key' => 'refund-'.$refund->uuid,
                    'title' => 'Rambursare cu rezultat necunoscut > 30 min',
                    'detail' => sprintf('%.2f %s, %s, referință %s', $refund->amount, $refund->currency, $refund->provider, $refund->provider_order_id ?? '—'),
                ]);
            });

        return $issues;
    }

    /** @return int issues alerted now (not alerted in the last 6 hours) */
    public function alert(): int
    {
        $fresh = $this->issues()->filter(fn (array $issue): bool => Cache::add('payments:health:'.$issue['key'], true, now()->addHours(6)))->values();

        if ($fresh->isEmpty()) {
            return 0;
        }

        Log::channel('payments')->critical('Payments need attention', ['issues' => $fresh->all()]);

        $recipients = (array) config('services.payments.alert_emails', []);
        if ($recipients !== []) {
            try {
                Mail::to($recipients)->send(new PaymentsAlertMail($fresh->map(fn (array $issue): array => [
                    'title' => $issue['title'],
                    'detail' => $issue['detail'],
                ])->all()));
            } catch (\Throwable $exception) {
                Log::channel('payments')->error('Payments alert email failed', ['message' => $exception->getMessage()]);
            }
        }

        return $fresh->count();
    }
}
