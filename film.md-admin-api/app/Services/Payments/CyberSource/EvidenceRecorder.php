<?php

namespace App\Services\Payments\CyberSource;

use App\Models\CyberSourceApiEvent;
use App\Models\PaymentTopUp;
use Illuminate\Support\Facades\Log;

/**
 * Keeps every call to CyberSource as test evidence for Victoriabank: method, path, HTTP status,
 * the request and the answer, with card data, personal data, cryptograms and JWTs removed.
 * Each event is tied to its top-up by our reference (FLM…-XXXX, plus -CP1 / -RF1 / … suffixes)
 * or by a CyberSource id the top-up already knows. Recording never breaks a payment.
 */
class EvidenceRecorder
{
    /** Keys whose values never leave this class (compared lower-case). */
    protected const REDACTED_KEYS = [
        'number', 'securitycode', 'cavv', 'xid', 'ucafauthenticationdata', 'cryptogram', 'tokenizedcard',
        'billto', 'shipto', 'shippingaddress', 'email', 'phonenumber', 'address1', 'address2', 'firstname', 'lastname',
        'tokeninformation', 'transienttoken', 'transienttokenjwt', 'accesstoken', 'pareq', 'pares', 'authorizationoptions',
        'requestemail', 'requestphone', 'ipaddress', 'fingerprintsessionid',
    ];

    public function enabled(): bool
    {
        return (bool) config('services.cybersource.record_evidence', true);
    }

    /**
     * @param  array<string, mixed>|null  $body
     * @param  array<mixed>|string|null  $data
     */
    public function recordCall(string $method, string $path, ?array $body, ?int $status, array|string|null $data, ?string $error = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $reference = $this->referenceOf($body) ?? (is_array($data) ? $this->referenceOf($data) : null);
            $pathId = $this->pathId($path);
            $responseId = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : null;
            $requestId = strtoupper($method) === 'GET' ? ($pathId ?? $responseId) : ($responseId ?? $pathId);

            [$topUp, $correlation] = $this->topUpFor($reference, $pathId, $responseId);

            $operation = match (true) {
                $error !== null => 'api-unknown',
                $status !== null && $status >= 400 => 'api-error',
                default => 'api',
            };

            $response = $data === null ? null : $this->redact($data);
            if ($error !== null) {
                $response = ['transport_error' => $error] + (is_array($response) ? $response : []);
            }

            $this->store([
                'payment_top_up_id' => $topUp?->id,
                'operation' => $operation,
                'http_method' => strtoupper($method),
                'path' => $path,
                'http_status' => $status,
                'reference' => $reference,
                'request_id' => $status !== null && $status >= 400 ? null : $requestId,
                'correlation_method' => $correlation,
                'request' => $body === null ? null : $this->redact($body),
                'response' => $response,
            ]);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource evidence could not be recorded', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * A step that is not an API call of ours: the verified Unified Checkout result, the 3-D Secure
     * challenge return, the receipt email.
     *
     * @param  array<mixed>|null  $response
     */
    public function recordStep(PaymentTopUp $topUp, string $operation, string $path, ?string $requestId, ?array $response, ?string $reference = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            $this->store([
                'payment_top_up_id' => $topUp->id,
                'operation' => $operation,
                'http_method' => 'POST',
                'path' => $path,
                'http_status' => null,
                'reference' => $reference ?? $topUp->provider_reference,
                'request_id' => $requestId,
                'correlation_method' => 'exact_reference',
                'request' => null,
                'response' => $response === null ? null : $this->redact($response),
            ]);
        } catch (\Throwable $exception) {
            Log::channel('payments')->warning('CyberSource evidence could not be recorded', ['message' => $exception->getMessage()]);
        }
    }

    /**
     * @param  array<mixed>|string  $value
     * @return array<mixed>|string
     */
    public function redact(array|string $value): array|string
    {
        if (is_string($value)) {
            return $this->redactString($value);
        }

        $out = [];
        foreach ($value as $key => $item) {
            if (is_string($key) && in_array(strtolower($key), self::REDACTED_KEYS, true) && $item !== null && $item !== [] && ! is_bool($item)) {
                $out[$key] = '[REDACTED]';

                continue;
            }

            $out[$key] = is_array($item) || is_string($item) ? $this->redact($item) : $item;
        }

        return $out;
    }

    protected function redactString(string $value): string
    {
        if (preg_match('/^eyJ[\w-]*\.([\w-]*)\.[\w-]*$/', $value) === 1) {
            $header = json_decode((string) base64_decode(strtr(explode('.', $value)[0], '-_', '+/')), true);
            $kid = is_array($header) && is_string($header['kid'] ?? null) ? ' kid='.$header['kid'] : '';

            return '[REDACTED_JWT'.$kid.']';
        }

        // A full card number never belongs in evidence, whatever the field. Only Luhn-valid
        // 13–19 digit runs are taken out: CyberSource ids (22 digits), NTIDs and RRNs stay.
        return (string) preg_replace_callback(
            '/(?<!\d)\d{13,19}(?!\d)/',
            fn (array $m): string => $this->luhn($m[0]) && strlen($m[0]) !== 15 ? '[REDACTED_PAN]' : $m[0],
            $value,
        );
    }

    protected function luhn(string $digits): bool
    {
        $sum = 0;
        $double = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($double) {
                $n *= 2;
                $n = $n > 9 ? $n - 9 : $n;
            }
            $sum += $n;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }

    /** @param  array<mixed>|null  $data */
    protected function referenceOf(?array $data): ?string
    {
        $code = $data['clientReferenceInformation']['code'] ?? $data['data']['clientReferenceInformation']['code'] ?? null;

        return is_string($code) && $code !== '' ? $code : null;
    }

    protected function pathId(string $path): ?string
    {
        return preg_match('~/(\d{16,40})(?:/|$)~', strtok($path, '?') ?: $path, $m) === 1 ? $m[1] : null;
    }

    /** @return array{0: ?PaymentTopUp, 1: ?string} */
    protected function topUpFor(?string $reference, ?string $pathId, ?string $responseId): array
    {
        if ($reference !== null && preg_match('/^(FLM\d+-[A-Z0-9]+)/', $reference, $m) === 1) {
            $topUp = PaymentTopUp::query()->where('provider_reference', $m[1])->first();
            if ($topUp !== null) {
                return [$topUp, $reference === $m[1] ? 'exact_reference' : 'reference_suffix'];
            }
        }

        foreach (array_filter([$pathId, $responseId]) as $id) {
            $topUp = PaymentTopUp::query()
                ->where('provider_checkout_id', $id)
                ->orWhere('raw_details->capture_id', $id)
                ->orWhere('raw_details->payment_id', $id)
                ->first();
            if ($topUp !== null) {
                return [$topUp, 'exact_bank_id_path_segment'];
            }
        }

        return [null, null];
    }

    /** @param  array<string, mixed>  $attributes */
    protected function store(array $attributes): void
    {
        CyberSourceApiEvent::query()->create($attributes + [
            'event_id' => bin2hex(random_bytes(16)),
            'environment' => strtolower((string) config('services.cybersource.environment', 'test')) === 'production' ? 'production' : 'test',
            'recorded_at' => now(),
        ]);
    }
}
