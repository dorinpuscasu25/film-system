<?php

namespace App\Services\Payments;

use App\Mail\PaymentReceiptMail;
use App\Models\PaymentTopUp;
use App\Services\Payments\CyberSource\EvidenceRecorder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * The payment receipt ("bon de plată") emailed to the customer after a card payment is captured.
 * Sent once per top-up, right away (not through the queue, so it does not depend on a worker);
 * a failed send is logged and recorded, never undoes the payment. raw_details.receipt_sent_at
 * keeps it from going twice.
 */
class PaymentReceiptService
{
    public function __construct(protected EvidenceRecorder $evidence) {}

    public function enabled(): bool
    {
        return (bool) config('services.payments.send_receipts', true);
    }

    public function sendFor(PaymentTopUp $topUp, bool $force = false): bool
    {
        $topUp = $topUp->fresh() ?? $topUp;

        if (! $this->enabled() || $topUp->credited_at === null) {
            return false;
        }

        $details = (array) $topUp->raw_details;
        if (! $force && filled($details['receipt_sent_at'] ?? null)) {
            return false;
        }

        $user = $topUp->user;
        $email = $user?->email;
        if (! is_string($email) || $email === '') {
            return false;
        }

        $receipt = $this->receipt($topUp);
        $locale = in_array($user->preferred_locale, ['ro', 'ru', 'en'], true) ? $user->preferred_locale : 'ro';

        try {
            Mail::to($email)->locale($locale)->send(new PaymentReceiptMail($receipt));
        } catch (\Throwable $exception) {
            Log::channel('payments')->error('Payment receipt email failed', ['top_up_uuid' => $topUp->uuid, 'message' => $exception->getMessage()]);
            $topUp->forceFill(['raw_details' => [...$details, 'receipt_error' => $exception->getMessage(), 'receipt_failed_at' => now()->toIso8601String()]])->save();
            $this->evidence->recordStep($topUp, 'receipt-email-failed', '/mail/payment-receipt', $receipt['transaction_id'], ['error' => $exception->getMessage()]);

            return false;
        }

        $topUp->forceFill(['raw_details' => [...$details, 'receipt_sent_at' => now()->toIso8601String(), 'receipt_error' => null]])->save();

        // Evidence for the bank's test case: what the receipt said (the address itself stays out).
        $this->evidence->recordStep($topUp, 'receipt-email', '/mail/payment-receipt', $receipt['transaction_id'], [
            'sent_at' => now()->toIso8601String(),
            'mailer' => (string) config('mail.default'),
            'locale' => $locale,
            'to' => self::maskEmail($email),
            'receipt' => array_diff_key($receipt, ['customer_name' => true]),
        ]);

        Log::channel('payments')->info('Payment receipt emailed', ['top_up_uuid' => $topUp->uuid]);

        return true;
    }

    /** @return array<string, string|null> */
    public function receipt(PaymentTopUp $topUp): array
    {
        $merchant = (array) config('services.payments.merchant', []);
        $details = (array) $topUp->raw_details;
        $name = (string) ($merchant['name'] ?? 'Filmoteca.md');
        $legal = $merchant['legal_name'] ?? null;
        $brand = strtoupper((string) ($topUp->card_brand ?? ''));

        return [
            'customer_name' => (string) ($topUp->user?->name ?: ''),
            'merchant' => filled($legal) ? $name.' ('.$legal.')' : $name,
            'merchant_idno' => $merchant['idno'] ?? null,
            'merchant_address' => $merchant['address'] ?? null,
            'merchant_website' => $merchant['website'] ?? null,
            'support_email' => $merchant['support_email'] ?? null,
            'amount' => number_format((float) $topUp->amount, 2, '.', ''),
            'currency' => strtoupper((string) $topUp->currency),
            'paid_at' => ($topUp->credited_at ?? now())->timezone('Europe/Chisinau')->format('d.m.Y H:i:s'),
            'card' => filled($topUp->card_last4) ? trim(($brand !== '' ? $brand.' ' : '').'•••• '.$topUp->card_last4) : null,
            'approval_code' => $details['approval_code'] ?? null,
            'rrn' => $topUp->provider_rrn ?: ($details['rrn'] ?? null),
            'transaction_id' => (string) ($topUp->provider_checkout_id ?? ''),
            'reference' => (string) $topUp->provider_reference,
        ];
    }

    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 2).'***@'.$domain;
    }
}
