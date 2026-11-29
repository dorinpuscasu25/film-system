<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The titular's fiscal status as the recovery schema uses it (spec §4, §8.5). One place decides
 * what a valid combination is, for every screen that writes a fiscal profile.
 *
 * Nothing here is presumed: a status left empty stays empty (null) and the calculation of that
 * titular's sales is marked "not validated" until somebody fills it in.
 */
final class FiscalStatus
{
    public const PAYER = 'payer';

    public const NON_PAYER = 'non_payer';

    public const NOT_APPLICABLE = 'not_applicable';

    public const VALUES = [self::PAYER, self::NON_PAYER, self::NOT_APPLICABLE];

    public const DOMESTIC_RESIDENCY = 'MD';

    /**
     * The status from a payload that may still use the old yes/no field: an explicit "no" means
     * "not a payer" for a company and "not applicable" for a person; an absent field stays null.
     */
    public static function fromPayload(array $payload, string $legacyKey = 'is_vat_registered'): ?string
    {
        if (array_key_exists('vat_status', $payload)) {
            return in_array($payload['vat_status'], self::VALUES, true) ? $payload['vat_status'] : null;
        }
        if (! array_key_exists($legacyKey, $payload) || $payload[$legacyKey] === null) {
            return null;
        }

        return filter_var($payload[$legacyKey], FILTER_VALIDATE_BOOLEAN)
            ? self::PAYER
            : (($payload['person_type'] ?? null) === 'PF' ? self::NOT_APPLICABLE : self::NON_PAYER);
    }

    /**
     * Normalises a fiscal payload (person_type, tax_residency, vat_status, vat_deductible, vat_rate)
     * and refuses the combinations the recovery schema does not cover.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function normalise(array $payload, string $prefix = ''): array
    {
        $status = self::fromPayload($payload);
        $person = $payload['person_type'] ?? null;
        $errors = [];

        if ($status === self::PAYER && $person === 'PF') {
            $errors['vat_status'][] = 'Persoană fizică plătitoare de TVA: regim neacoperit de schema de recuperare. Se configurează separat, cu contabilitatea.';
        }
        if ($status === self::NOT_APPLICABLE && $person === 'PJ') {
            $errors['vat_status'][] = '„Neaplicabil” se folosește doar pentru persoane fizice. O companie este plătitoare sau neplătitoare de TVA.';
        }

        $deductible = array_key_exists('vat_deductible', $payload) && $payload['vat_deductible'] !== null && $payload['vat_deductible'] !== ''
            ? filter_var($payload['vat_deductible'], FILTER_VALIDATE_BOOLEAN)
            : null;
        $rate = isset($payload['vat_rate']) && $payload['vat_rate'] !== '' ? (float) $payload['vat_rate'] : null;

        if ($status === self::PAYER) {
            if ($deductible === null) {
                $errors['vat_deductible'][] = 'Spune dacă TVA din factura titularului este deductibilă pentru Filmoteca.md (DA / NU).';
            }
            if ($rate === null || $rate <= 0) {
                $errors['vat_rate'][] = 'Cota TVA din factura titularului este obligatorie pentru un plătitor de TVA.';
            }
        } else {
            $deductible = null;
            $rate = 0.0;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages(collect($errors)->mapWithKeys(fn (array $messages, string $key) => [$prefix.$key => $messages])->all());
        }

        $normalised = [
            ...$payload,
            'vat_status' => $status,
            'vat_deductible' => $deductible,
            'vat_rate' => $rate,
            'is_vat_registered' => $status === self::PAYER,
        ];
        if (isset($payload['tax_residency'])) {
            $normalised['tax_residency'] = strtoupper((string) $payload['tax_residency']);
        }

        return $normalised;
    }

    public static function label(?string $status): string
    {
        return match ($status) {
            self::PAYER => 'Plătitor TVA',
            self::NON_PAYER => 'Neplătitor TVA',
            self::NOT_APPLICABLE => 'Neaplicabil',
            default => 'Necompletat',
        };
    }
}
