<?php

namespace App\Services\Reporting;

use App\Support\FiscalStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The recovery schema (FILMOTECA_Schema_de_Recuperare, spec §8–§12) for one purchase, in decimal
 * arithmetic. Every step is the formula of the same column in the "Calcul tranzacții" sheet of
 * the holder report Excel, so the workbook and the backend give the same cent.
 *
 * v4 — one rule for every titular (PF / PJ, VAT payer or not): the contract share applies to the
 * same net base without VAT, and the titular's invoice VAT is added on top of the remuneration.
 * The titular's VAT status never changes the remuneration (RT) nor the aggregator's share (RA).
 *
 *   V    = P − B − R                                   (L)
 *   D    = store commission + FX cost + other          (M)
 *   BF   = P − R − B (B only if the bonus is outside the VAT base)   (N)
 *   TVAc = ROUND(BF' × cota / (1 + cota); 2)           (P)  BF' = BF minus the part whose VAT the store already
 *                                                            remits (then that VAT is inside D, never deducted twice)
 *   TVA exclusă = TVAc, for every titular               (R)
 *   BR   = V − D − TVAc                                 (S)
 *   RT   = ROUND(BR × CT; 2)            remuneration without VAT          (T)
 *   TVAt = ROUND(RT × cota factură; 2)  added on top, payers only         (V)
 *   TVAd = TVAt if deductible, else 0   shown apart, BR is not changed    (W)
 *   IR   = ROUND(RT × cota impozit; 2)  withheld from RT, never from VAT  (Y)
 *   Total factură = RT + TVAt
 *   ST   = RT + TVAt − IR               total to pay the titular          (Z)
 *   RA   = BR − RT                                      (AA)
 *   Rezultat agregator = V − D − TVAc − RT − TVAt + TVAd   (AB)
 *
 * Rounding: 2 decimals, half up, after every multiplication or division; sums and differences of
 * rounded values are exact. A holder whose fiscal data is incomplete gets no result (spec §11 TEST 6).
 */
final class HolderRemunerationCalculator
{
    public const REGIME_DOMESTIC = 'RM';

    public const REGIME_EXPORT = 'EXPORT';

    public const OK = 'ok';

    /** Reasons a holder's share of a sale is not validated (the "Validare" column). */
    public const REASON_FISCAL_DATA_MISSING = 'fiscal_data_missing';

    public const REASON_NON_RESIDENT = 'non_resident';

    public const REASON_REGIME_NOT_COVERED = 'regime_not_covered';

    public const REASON_DEDUCTIBLE_WITHOUT_VAT = 'deductible_without_vat';

    public const REASON_INVOICE_VAT_RATE_MISSING = 'invoice_vat_rate_missing';

    public const REASON_SALE_REGIME_MISSING = 'sale_regime_missing';

    public const REASON_NEGATIVE_MONETARY_VALUE = 'negative_monetary_value';

    public const REASON_LABELS = [
        self::REASON_FISCAL_DATA_MISSING => 'date fiscale lipsă',
        self::REASON_NON_RESIDENT => 'titular nerezident',
        self::REASON_REGIME_NOT_COVERED => 'regim neacoperit (PF plătitor TVA)',
        self::REASON_DEDUCTIBLE_WITHOUT_VAT => 'TVA deductibilă fără statut de plătitor',
        self::REASON_INVOICE_VAT_RATE_MISSING => 'cota TVA factură lipsă',
        self::REASON_SALE_REGIME_MISSING => 'regim vânzare lipsă (țara de livrare necunoscută)',
        self::REASON_NEGATIVE_MONETARY_VALUE => 'bonus + rambursare > preț',
    ];

    /**
     * The sale side, the same for every holder of the film.
     *
     * store_vat_base: the part of BF sold through a store that collects and remits the VAT itself
     * (e.g. App Store, when configured so). Its VAT is already inside the store's deduction, so it is
     * not collected by the aggregator and not deducted a second time.
     *
     * @param  array{price: mixed, bonus: mixed, refund: mixed, store_commission?: mixed, fx_cost?: mixed, other_deductions?: mixed, regime: ?string, vat_rate_percent: mixed, bonus_in_vat_base?: bool, store_vat_base?: mixed}  $in
     * @return array<string, mixed>
     */
    public function sale(array $in): array
    {
        $p = self::dec($in['price']);
        $b = self::dec($in['bonus']);
        $r = self::dec($in['refund']);
        $storeCommission = self::dec($in['store_commission'] ?? 0);
        $fx = self::dec($in['fx_cost'] ?? 0);
        $other = self::dec($in['other_deductions'] ?? 0);

        $v = $p->minus($b)->minus($r);
        $d = $storeCommission->plus($fx)->plus($other);
        $bf = $p->minus($r)->minus(($in['bonus_in_vat_base'] ?? false) ? BigDecimal::zero() : $b);
        $regime = in_array($in['regime'], [self::REGIME_DOMESTIC, self::REGIME_EXPORT], true) ? $in['regime'] : null;
        $rate = $regime === self::REGIME_DOMESTIC ? self::dec($in['vat_rate_percent'])->dividedBy(100, 6, RoundingMode::HALF_UP) : BigDecimal::zero();
        $storeBase = BigDecimal::min(BigDecimal::max(self::dec($in['store_vat_base'] ?? 0), BigDecimal::zero()), BigDecimal::max($bf, BigDecimal::zero()));
        $vatOf = fn (BigDecimal $base): BigDecimal => self::round2($base->multipliedBy($rate)->dividedBy(BigDecimal::one()->plus($rate), 10, RoundingMode::HALF_UP));
        $tvac = $vatOf($bf->minus($storeBase));

        return [
            'price' => $p, 'bonus' => $b, 'refund' => $r, 'monetary_net' => $v,
            'store_commission' => $storeCommission, 'fx_cost' => $fx, 'other_deductions' => $other, 'deductions' => $d,
            'vat_base' => $bf, 'regime' => $regime, 'vat_rate' => $rate, 'vat_collected' => $tvac,
            // Informative: VAT the store remitted itself (inside D), never deducted again.
            'store_vat_base' => $storeBase, 'store_vat' => $vatOf($storeBase),
        ];
    }

    /**
     * One holder's share of a sale.
     *
     * @param  array<string, mixed>  $sale  the result of sale()
     * @param  array{share_percent: mixed, person_type: ?string, tax_residency: ?string, vat_status: ?string, vat_deductible: ?bool, invoice_vat_rate_percent: mixed, withholding_rate_percent: mixed}  $holder
     * @return array<string, mixed>
     */
    public function holder(array $sale, array $holder): array
    {
        $reason = $this->validate($sale, $holder);
        $payer = $holder['vat_status'] === FiscalStatus::PAYER;
        $deductible = $payer && $holder['vat_deductible'] === true;

        // One base for every titular: the VAT collected on the sale is always left out (v4).
        $excluded = $sale['vat_collected'];
        $br = $sale['monetary_net']->minus($sale['deductions'])->minus($excluded);
        $ct = self::dec($holder['share_percent'] ?? 0)->dividedBy(100, 6, RoundingMode::HALF_UP);
        $rt = self::round2($br->multipliedBy($ct));
        $u = $payer ? self::dec($holder['invoice_vat_rate_percent'] ?? 0)->dividedBy(100, 6, RoundingMode::HALF_UP) : BigDecimal::zero();
        // The titular's invoice VAT is added on top of the remuneration, never taken out of it.
        $tvat = self::round2($rt->multipliedBy($u));
        $tvad = $deductible ? $tvat : BigDecimal::zero();
        $x = self::dec($holder['withholding_rate_percent'] ?? 0)->dividedBy(100, 6, RoundingMode::HALF_UP);
        $ir = self::round2($rt->multipliedBy($x));
        $invoice = $rt->plus($tvat);
        $st = $invoice->minus($ir);
        $ra = $br->minus($rt);
        $aggregator = $sale['monetary_net']->minus($sale['deductions'])->minus($sale['vat_collected'])->minus($rt)->minus($tvat)->plus($tvad);

        return [
            'validation' => $reason ?? self::OK,
            'vat_excluded' => $excluded, 'distribution_base' => $br, 'share' => $ct, 'remuneration' => $rt,
            'invoice_vat_rate' => $u, 'invoice_vat' => $tvat, 'invoice_total' => $invoice, 'vat_deductible' => $tvad, 'withholding_rate' => $x,
            'withholding' => $ir, 'net' => $st, 'aggregator_share' => $ra, 'aggregator_result' => $aggregator,
        ];
    }

    /** The first reason this holder's share cannot be validated, or null (the Excel "Validare" column). */
    public function validate(array $sale, array $holder): ?string
    {
        $status = $holder['vat_status'] ?? null;
        if (($holder['person_type'] ?? null) === null || ($holder['tax_residency'] ?? null) === null || $status === null
            || ($status === FiscalStatus::PAYER && ($holder['vat_deductible'] ?? null) === null) || ($holder['share_percent'] ?? null) === null) {
            return self::REASON_FISCAL_DATA_MISSING;
        }
        if (strtoupper((string) $holder['tax_residency']) !== FiscalStatus::DOMESTIC_RESIDENCY) {
            return self::REASON_NON_RESIDENT;
        }
        if ($status === FiscalStatus::PAYER && self::dec($holder['invoice_vat_rate_percent'] ?? 0)->isLessThanOrEqualTo(0)) {
            return self::REASON_INVOICE_VAT_RATE_MISSING;
        }
        if ($holder['person_type'] === 'PF' && $status === FiscalStatus::PAYER) {
            return self::REASON_REGIME_NOT_COVERED;
        }
        if (($holder['vat_deductible'] ?? null) === true && $status !== FiscalStatus::PAYER) {
            return self::REASON_DEDUCTIBLE_WITHOUT_VAT;
        }
        if ($sale['regime'] === null) {
            return self::REASON_SALE_REGIME_MISSING;
        }
        if ($sale['monetary_net']->isNegative()) {
            return self::REASON_NEGATIVE_MONETARY_VALUE;
        }

        return null;
    }

    public static function dec(mixed $value): BigDecimal
    {
        if ($value instanceof BigDecimal) {
            return $value;
        }
        if ($value === null || $value === '') {
            return BigDecimal::zero();
        }
        if (is_float($value)) {
            // Shortest round-trip form of the float (e.g. 0.1 → "0.1"), never its binary expansion.
            $value = rtrim(rtrim(sprintf('%.10F', $value), '0'), '.');
        }

        return BigDecimal::of((string) $value);
    }

    public static function round2(BigDecimal $value): BigDecimal
    {
        return $value->toScale(2, RoundingMode::HALF_UP);
    }

    /** For storage and JSON: a plain number with 2 decimals. */
    public static function money(BigDecimal $value): string
    {
        return (string) $value->toScale(2, RoundingMode::HALF_UP);
    }
}
