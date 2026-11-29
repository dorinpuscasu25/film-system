<?php

namespace Tests\Unit;

use App\Services\Reporting\HolderRemunerationCalculator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The "Teste fiscale" sheet of the holder report Excel: the six scenarios of the recovery schema
 * (spec §10), scenario D (§8.5.D), the extra tests (§11) and the §15 example — on the v4 rule the
 * client asked for after reviewing the v3 DEMO: the same base without VAT for every titular, the
 * titular's invoice VAT added on top. Then the client's acceptance tests A–E and the economic
 * equality of the split (the VAT status never changes RT nor RA).
 */
class HolderRemunerationCalculatorTest extends TestCase
{
    /** @return array<string, array<int, mixed>> */
    public static function scenarios(): array
    {
        // regime, person, vat status, deductible, P, B, R, D, share %, invoice VAT %, IR %, expected [BR, RT, TVAt, IR, ST, RA, TVAd, aggregator]
        return [
            'S1 RM, PJ VAT payer, deductible' => ['RM', 'PJ', 'payer', true, 120, 0, 0, 0, 50, 20, 0, [100, 50, 10, 0, 60, 50, 10, 50]],
            'S2 RM, PJ non payer' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
            'S3 RM, PF 12%' => ['RM', 'PF', 'not_applicable', null, 120, 0, 0, 0, 50, 0, 12, [100, 50, 0, 6, 44, 50, 0, 50]],
            'S4 export, PJ VAT payer, deductible' => ['EXPORT', 'PJ', 'payer', true, 120, 0, 0, 0, 50, 20, 0, [120, 60, 12, 0, 72, 60, 12, 60]],
            'S5 export, PJ non payer' => ['EXPORT', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [120, 60, 0, 0, 60, 60, 0, 60]],
            'S6 export, PF 12%' => ['EXPORT', 'PF', 'not_applicable', null, 120, 0, 0, 0, 50, 0, 12, [120, 60, 0, 7.2, 52.8, 60, 0, 60]],
            'S-D RM, PJ VAT payer, not deductible' => ['RM', 'PJ', 'payer', false, 120, 0, 0, 0, 50, 20, 0, [100, 50, 10, 0, 60, 50, 0, 40]],
            'TEST 1 share 40%' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 40, 0, 0, [100, 40, 0, 0, 40, 60, 0, 60]],
            'TEST 2 deductions 36, export' => ['EXPORT', 'PJ', 'non_payer', null, 120, 0, 0, 36, 50, 0, 0, [84, 42, 0, 0, 42, 42, 0, 42]],
            'TEST 3 bank fee is not a deduction' => ['RM', 'PJ', 'non_payer', null, 120, 0, 0, 0, 50, 0, 0, [100, 50, 0, 0, 50, 50, 0, 50]],
            'TEST 4 full refund' => ['RM', 'PJ', 'non_payer', null, 120, 0, 120, 0, 50, 0, 0, [0, 0, 0, 0, 0, 0, 0, 0]],
            '§15 a RM 7200, PJ VAT payer' => ['RM', 'PJ', 'payer', true, 7200, 0, 0, 0, 50, 20, 0, [6000, 3000, 600, 0, 3600, 3000, 600, 3000]],
            '§15 b export 4800, PJ VAT payer' => ['EXPORT', 'PJ', 'payer', true, 4800, 0, 0, 0, 50, 20, 0, [4800, 2400, 480, 0, 2880, 2400, 480, 2400]],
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

    /** @return array<string, array<int, mixed>> */
    public static function acceptance(): array
    {
        // regime, VAT payer, D, expected [TVAc, BR, RT, RA, TVAt, total factură = de plată]
        return [
            'A — RM 99, no commission, PJ VAT payer' => ['RM', true, 0, [16.50, 82.50, 41.25, 41.25, 8.25, 49.50]],
            'B — RM 99, no commission, PJ non payer' => ['RM', false, 0, [16.50, 82.50, 41.25, 41.25, 0, 41.25]],
            'C — validated export 99, PJ VAT payer' => ['EXPORT', true, 0, [0, 99.00, 49.50, 49.50, 9.90, 59.40]],
            'D — validated export 99, PJ non payer' => ['EXPORT', false, 0, [0, 99.00, 49.50, 49.50, 0, 49.50]],
            'E — RM 99 through the App Store, deductions 16.04, PJ VAT payer' => ['RM', true, 16.04, [16.50, 66.46, 33.23, 33.23, 6.65, 39.88]],
        ];
    }

    /** The client's acceptance tests of the v4 rule (sale of 99 MDL, contract share 50%). */
    #[DataProvider('acceptance')]
    public function test_the_client_acceptance_tests(string $regime, bool $payer, float $deductions, array $expected): void
    {
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => 99, 'bonus' => 0, 'refund' => 0, 'store_commission' => $deductions, 'regime' => $regime, 'vat_rate_percent' => 20]);
        $result = $calculator->holder($sale, $this->pj($payer));

        $this->assertSame(HolderRemunerationCalculator::OK, $result['validation']);
        [$tvac, $br, $rt, $ra, $tvat, $total] = $expected;
        $this->assertSame(self::m($tvac), HolderRemunerationCalculator::money($sale['vat_collected']), 'TVA vânzare');
        $this->assertSame(self::m($br), HolderRemunerationCalculator::money($result['distribution_base']), 'BR');
        $this->assertSame(self::m($rt), HolderRemunerationCalculator::money($result['remuneration']), 'RT');
        $this->assertSame(self::m($ra), HolderRemunerationCalculator::money($result['aggregator_share']), 'RA');
        $this->assertSame(self::m($tvat), HolderRemunerationCalculator::money($result['invoice_vat']), 'TVA factură');
        $this->assertSame(self::m($total), HolderRemunerationCalculator::money($result['invoice_total']), 'total factură');
        $this->assertSame(self::m($total), HolderRemunerationCalculator::money($result['net']), 'de plată');
        // The invoice VAT is added on top of the remuneration, never taken out of it.
        $this->assertSame(self::m($rt + $tvat), HolderRemunerationCalculator::money($result['invoice_total']));
    }

    /**
     * Economic equality of the split: for the same sale, a VAT payer and a non payer get the same
     * remuneration without VAT and leave the aggregator the same share — only the invoice VAT differs.
     */
    #[DataProvider('acceptance')]
    public function test_the_vat_status_never_changes_the_split(string $regime, bool $payer, float $deductions, array $expected): void
    {
        $calculator = new HolderRemunerationCalculator;
        $sale = $calculator->sale(['price' => 99, 'bonus' => 0, 'refund' => 0, 'store_commission' => $deductions, 'regime' => $regime, 'vat_rate_percent' => 20]);
        $withVat = $calculator->holder($sale, $this->pj(true));
        $withoutVat = $calculator->holder($sale, $this->pj(false));
        $notDeductible = $calculator->holder($sale, [...$this->pj(true), 'vat_deductible' => false]);
        $pf = $calculator->holder($sale, ['share_percent' => 50, 'person_type' => 'PF', 'tax_residency' => 'MD', 'vat_status' => 'not_applicable',
            'vat_deductible' => null, 'invoice_vat_rate_percent' => 0, 'withholding_rate_percent' => 12]);

        foreach ([$withoutVat, $notDeductible, $pf] as $other) {
            foreach (['vat_excluded', 'distribution_base', 'remuneration', 'aggregator_share'] as $key) {
                $this->assertSame(HolderRemunerationCalculator::money($withVat[$key]), HolderRemunerationCalculator::money($other[$key]), $key);
            }
        }
        // RT + RA = BR for everyone, and BR never moves with the deductible VAT.
        $this->assertSame(HolderRemunerationCalculator::money($withVat['distribution_base']), HolderRemunerationCalculator::money($withVat['remuneration']->plus($withVat['aggregator_share'])));
        // The deductible VAT is shown apart: the aggregator's economic result is the same for a deductible payer and a non payer.
        $this->assertSame(HolderRemunerationCalculator::money($withVat['aggregator_result']), HolderRemunerationCalculator::money($withoutVat['aggregator_result']));
        // The PF withholding comes out of the remuneration only.
        $this->assertSame(HolderRemunerationCalculator::money($pf['remuneration']->minus($pf['withholding'])), HolderRemunerationCalculator::money($pf['net']));
    }

    /** At the App Store, VAT the store already remitted (inside D) is never deducted a second time. */
    public function test_vat_remitted_by_the_store_is_not_deducted_twice(): void
    {
        $calculator = new HolderRemunerationCalculator;
        // The store remitted 16.50 VAT and kept 16.04 commission: 32.54 is inside D.
        $sale = $calculator->sale(['price' => 99, 'bonus' => 0, 'refund' => 0, 'store_commission' => 32.54, 'regime' => 'RM', 'vat_rate_percent' => 20, 'store_vat_base' => 99]);
        $this->assertSame('0.00', HolderRemunerationCalculator::money($sale['vat_collected']));
        $this->assertSame('16.50', HolderRemunerationCalculator::money($sale['store_vat']));
        $result = $calculator->holder($sale, $this->pj(true));
        $this->assertSame('66.46', HolderRemunerationCalculator::money($result['distribution_base']));
        $this->assertSame('33.23', HolderRemunerationCalculator::money($result['remuneration']));
    }

    /** @return array<string, mixed> */
    private function pj(bool $payer): array
    {
        return ['share_percent' => 50, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => $payer ? 'payer' : 'non_payer',
            'vat_deductible' => $payer ? true : null, 'invoice_vat_rate_percent' => $payer ? 20 : 0, 'withholding_rate_percent' => 0];
    }

    private static function m(float $value): string
    {
        return number_format($value, 2, '.', '');
    }
}
