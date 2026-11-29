<?php

namespace Tests\Unit;

use App\Services\Reporting\HolderRemunerationCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The "Teste fiscale" sheet of DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx: the six
 * scenarios of the recovery schema (spec §10), scenario D (§8.5.D), the extra tests (§11) and the
 * §15 example — with the very values the client specified.
 */
class HolderRemunerationCalculatorTest extends TestCase
{
    /** @return array<string, array<int, mixed>> */
    public static function scenarios(): array
    {
        // regime, person, vat status, deductible, P, B, R, D, share %, invoice VAT %, IR %, expected [BR, RT, TVAt, IR, ST, RA, TVAd, aggregator]
        return [
            'S1 RM, PJ VAT payer, deductible' => ['RM', 'PJ', 'payer', true, 120, 0, 0, 0, 50, 20, 0, [120, 60, 10, 0, 60, 60, 10, 50]],
            'S2 RM, PJ non payer' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
            'S3 RM, PF 12%' => ['RM', 'PF', 'not_applicable', null, 120, 0, 0, 0, 50, 0, 12, [100, 50, 0, 6, 44, 50, 0, 50]],
            'S4 export, PJ VAT payer, deductible' => ['EXPORT', 'PJ', 'payer', true, 120, 0, 0, 0, 50, 20, 0, [120, 60, 10, 0, 60, 60, 10, 70]],
            'S5 export, PJ non payer' => ['EXPORT', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [120, 60, 0, 0, 60, 60, 0, 60]],
            'S6 export, PF 12%' => ['EXPORT', 'PF', 'not_applicable', null, 120, 0, 0, 0, 50, 0, 12, [120, 60, 0, 7.2, 52.8, 60, 0, 60]],
            'S-D RM, PJ VAT payer, not deductible' => ['RM', 'PJ', 'payer', false, 120, 0, 0, 0, 50, 20, 0, [100, 50, 8.33, 0, 50, 50, 0, 50]],
            'TEST 1 share 40%' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 40, 0, 0, [100, 40, 0, 0, 40, 60, 0, 60]],
            'TEST 2 deductions 36, export' => ['EXPORT', 'PJ', 'non_payer', null, 120, 0, 0, 36, 50, 0, 0, [84, 42, 0, 0, 42, 42, 0, 42]],
            'TEST 3 bank fee is not a deduction' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
            'TEST 4 full refund' => ['RM', 'PJ', 'non_payer', null, 120, 0, 120, 0, 50, 0, 0, [0, 0, 0, 0, 0, 0, 0, 0]],
            '§15 a RM 7200, PJ VAT payer' => ['RM', 'PJ', 'payer', true, 7200, 0, 0, 0, 50, 20, 0, [7200, 3600, 600, 0, 3600, 3600, 600, 3000]],
            '§15 b export 4800, PJ VAT payer' => ['EXPORT', 'PJ', 'payer', true, 4800, 0, 0, 0, 50, 20, 0, [4800, 2400, 400, 0, 2400, 2400, 400, 2800]],
        ];
    }

    #[DataProvider('scenarios')]
    public function test_the_recovery_schema_gives_the_specified_amounts(string $regime, string $person, string $status, ?bool $deductible, float $p, float $b, float $r, float $d, float $share, float $invoiceVat, float $ir, array $expected): void
    {
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => $p, 'bonus' => $b, 'refund' => $r, 'other_deductions' => $d, 'regime' => $regime, 'vat_rate_percent' => 20]);
        $result = $calculator->holder($sale, [
            'share_percent' => $share, 'person_type' => $person, 'tax_residency' => 'MD', 'vat_status' => $status,
            'vat_deductible' => $deductible, 'invoice_vat_rate_percent' => $invoiceVat, 'withholding_rate_percent' => $ir,
        ]);

        $this->assertSame(HolderRemunerationCalculator::OK, $result['validation']);
        $keys = ['distribution_base', 'remuneration', 'invoice_vat', 'withholding', 'net', 'aggregator_share', 'vat_deductible', 'aggregator_result'];
        foreach ($keys as $i => $key) {
            $this->assertSame(number_format($expected[$i], 2, '.', ''), HolderRemunerationCalculator::money($result[$key]), $key);
        }
    }

    public function test_an_unknown_vat_status_is_not_presumed(): void
    {
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => 120, 'bonus' => 0, 'refund' => 0, 'regime' => 'RM', 'vat_rate_percent' => 20]);
        $holder = ['share_percent' => 50, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_deductible' => null, 'invoice_vat_rate_percent' => 0, 'withholding_rate_percent' => 0];

        $this->assertSame('fiscal_data_missing', $calculator->holder($sale, [...$holder, 'vat_status' => null])['validation']);
        $this->assertSame('fiscal_data_missing', $calculator->holder($sale, [...$holder, 'vat_status' => 'payer'])['validation']);
        $this->assertSame('non_resident', $calculator->holder($sale, [...$holder, 'vat_status' => 'non_payer', 'tax_residency' => 'RO'])['validation']);
        $this->assertSame('sale_regime_missing', $calculator->holder(
            $calculator->sale(['price' => 120, 'bonus' => 0, 'refund' => 0, 'regime' => null, 'vat_rate_percent' => 20]),
            [...$holder, 'vat_status' => 'non_payer'],
        )['validation']);
    }

    public function test_bonus_is_outside_the_monetary_value_and_by_default_outside_the_vat_base(): void
    {
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => 49, 'bonus' => 20, 'refund' => 0, 'regime' => 'RM', 'vat_rate_percent' => 20]);
        $this->assertSame('29.00', HolderRemunerationCalculator::money($sale['monetary_net']));
        $this->assertSame('29.00', HolderRemunerationCalculator::money($sale['vat_base']));
        $this->assertSame('4.83', HolderRemunerationCalculator::money($sale['vat_collected']));

        $withBonus = $calculator->sale(['price' => 49, 'bonus' => 20, 'refund' => 0, 'regime' => 'RM', 'vat_rate_percent' => 20, 'bonus_in_vat_base' => true]);
        $this->assertSame('8.17', HolderRemunerationCalculator::money($withBonus['vat_collected']));
    }

    public function test_rounding_is_half_up_on_exact_decimals(): void
    {
        // 40.83 × 50% = 20.415 exactly; binary floats would give 20.41.
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => 49, 'bonus' => 0, 'refund' => 0, 'regime' => 'RM', 'vat_rate_percent' => 20]);
        $result = $calculator->holder($sale, ['share_percent' => 50, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => 'non_payer',
            'vat_deductible' => null, 'invoice_vat_rate_percent' => 0, 'withholding_rate_percent' => 0]);
        $this->assertSame('40.83', HolderRemunerationCalculator::money($result['distribution_base']));
        $this->assertSame('20.42', HolderRemunerationCalculator::money($result['remuneration']));
    }
}
