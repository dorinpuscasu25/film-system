<?php

namespace App\Services\Payments\CyberSource;

use App\Models\CyberSourceApiEvent;
use App\Models\PaymentTopUp;

/**
 * One bank test case as a JSON file, in the shape Victoriabank showed as an example: the case,
 * our reference, the bank ids (authorization, capture, …), the final state (authorized, captured,
 * transmitted to clearing), payment and receipt counts, notes, and every redacted event in order.
 */
class EvidenceExporter
{
    public function __construct(protected CaptureTrackingService $captures) {}

    public function find(string $key): ?PaymentTopUp
    {
        $query = PaymentTopUp::query()->where('provider', PaymentTopUp::PROVIDER_CYBERSOURCE);

        return (clone $query)->where('uuid', $key)->first()
            ?? (clone $query)->where('provider_reference', $key)->first()
            ?? (clone $query)->where('provider_checkout_id', $key)->first()
            ?? (ctype_digit($key) && strlen($key) < 12 ? (clone $query)->whereKey((int) $key)->first() : null);
    }

    /** @return array<string, mixed> */
    public function export(PaymentTopUp $topUp, ?string $case = null, ?string $notes = null, ?int $id = null): array
    {
        $details = (array) $topUp->raw_details;
        $request = (array) $topUp->raw_request;
        $events = $this->events($topUp);

        $captureId = $this->captures->captureId($topUp);
        $captureStatus = $details['capture_status'] ?? $this->lastCaptureStatus($events, $captureId);
        $transmitted = in_array($captureStatus, CaptureTrackingService::FINAL_STATUSES, true) && $captureStatus !== 'VOIDED' && $captureStatus !== 'BATCH_ERROR';

        $bankIds = array_filter([
            'verification_request_id' => $topUp->savedCard?->verification_id && ($request['flow'] ?? null) === CyberSourcePaymentService::FLOW_ADD_CARD ? $topUp->savedCard->verification_id : null,
            'auth_request_id' => $topUp->provider_checkout_id,
            'capture_request_id' => $details['capture_id'] ?? null,
        ] + $this->followOnIds($events));

        $receipts = $events->where('operation', 'receipt-email')->count();
        $paid = $topUp->status === PaymentTopUp::STATUS_PAID || $topUp->credited_at !== null;

        return [
            'id' => $id ?? $topUp->id,
            'reference' => $topUp->provider_reference,
            'case' => $case,
            'bankIDs' => $bankIds,
            'state' => [
                'type' => $paid ? 'completed' : $topUp->status,
                'state' => $topUp->status,
                'flow' => $request['flow'] ?? CyberSourcePaymentService::FLOW_DIRECT,
                'entry_method' => match (true) {
                    ($request['flow'] ?? null) === CyberSourcePaymentService::FLOW_SAVED_CARD => 'saved_card',
                    filled($details['wallet'] ?? null) => (string) $details['wallet'],
                    default => 'card',
                },
                'wallet_type' => $details['wallet'] ?? null,
                'card' => filled($topUp->card_last4) ? strtoupper((string) $topUp->card_brand).' •••• '.$topUp->card_last4 : null,
                'eci' => $details['eci'] ?? null,
                'full_3ds' => $details['full_3ds'] ?? null,
                'approval_code' => $details['approval_code'] ?? null,
                'capture_mode' => (bool) ($request['capture'] ?? false) ? 'sale' : 'auth_then_capture',
                'capture_state' => $transmitted ? 'transmitted' : ($captureId !== null ? 'captured' : null),
                'capture_status' => $captureStatus,
                'capture_transmitted_at' => $details['capture_transmitted_at'] ?? null,
                'void_state' => isset($bankIds['void_request_id']) ? 'voided' : null,
                'authorization_reversal_state' => isset($bankIds['reversal_request_id']) ? 'reversed' : null,
                'refund_state' => isset($bankIds['refund_request_id']) ? 'refunded' : null,
                'provider_status' => $topUp->provider_status,
                'amount' => number_format((float) $topUp->amount, 2, '.', ''),
                'currency' => $topUp->currency,
            ],
            'payment_count' => $paid ? 1 : 0,
            'receipt_count' => $receipts,
            'case_status' => match (true) {
                $paid && $transmitted && $receipts > 0 => 'VERIFIED_TEST_PAYMENT',
                $paid && ! $transmitted => 'CAPTURED_WAITING_FOR_CLEARING',
                $paid => 'PAID_RECEIPT_MISSING',
                default => strtoupper((string) $topUp->status),
            },
            'notes' => $notes,
            'evidence_events' => $events->map(fn (CyberSourceApiEvent $event): array => [
                'event_id' => $event->event_id,
                'recorded_at_utc' => $event->recorded_at?->copy()->utc()->format('Y-m-d\TH:i:s.u\Z'),
                'operation' => $event->operation,
                'http_method' => $event->http_method,
                'path' => $event->path,
                'request_id' => $event->request_id,
                'reference' => $event->reference,
                'metadata' => [
                    'http_status' => $event->http_status,
                    'environment' => $event->environment,
                    'request_id' => $event->request_id,
                    'reference' => $event->reference,
                ],
                'request' => $event->request,
                'response' => $event->response,
                'correlation_method' => $event->correlation_method,
            ])->values()->all(),
        ];
    }

    /** @return \Illuminate\Support\Collection<int, CyberSourceApiEvent> */
    public function events(PaymentTopUp $topUp): \Illuminate\Support\Collection
    {
        $ids = array_values(array_filter([
            $topUp->provider_checkout_id,
            ((array) $topUp->raw_details)['capture_id'] ?? null,
            $topUp->savedCard?->verification_id,
        ]));
        $references = array_values(array_filter([$topUp->provider_reference, $topUp->savedCard?->provider_reference]));

        return CyberSourceApiEvent::query()
            ->where(function ($query) use ($topUp, $ids, $references): void {
                $query->where('payment_top_up_id', $topUp->id);
                if ($ids !== []) {
                    $query->orWhereIn('request_id', $ids);
                    foreach ($ids as $id) {
                        $query->orWhere('path', 'like', '%/'.$id.'%');
                    }
                }
                foreach ($references as $reference) {
                    $query->orWhere('reference', 'like', $reference.'%');
                }
            })
            ->orderBy('recorded_at')
            ->orderBy('id')
            ->get();
    }

    /** Ids of voids, reversals and refunds, read from their 201 answers. */
    protected function followOnIds(\Illuminate\Support\Collection $events): array
    {
        $ids = [];
        foreach ($events as $event) {
            if ($event->http_method !== 'POST' || (int) $event->http_status >= 400 || ! is_string($event->request_id)) {
                continue;
            }
            $key = match (true) {
                str_ends_with((string) $event->path, '/voids') => 'void_request_id',
                str_ends_with((string) $event->path, '/reversals') => 'reversal_request_id',
                str_ends_with((string) $event->path, '/refunds') => 'refund_request_id',
                default => null,
            };
            if ($key !== null) {
                $ids[$key] ??= $event->request_id;
            }
        }

        return $ids;
    }

    protected function lastCaptureStatus(\Illuminate\Support\Collection $events, ?string $captureId): ?string
    {
        if ($captureId === null) {
            return null;
        }

        $event = $events->filter(fn (CyberSourceApiEvent $e): bool => $e->http_method === 'GET' && $e->request_id === $captureId && is_array($e->response))->last();

        return $event !== null ? CaptureTrackingService::statusOf((array) $event->response) : null;
    }
}
