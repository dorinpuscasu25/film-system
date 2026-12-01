<?php

namespace Tests\Feature\Api;

use App\Models\AppleIapTransaction;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CostSettingsVersion;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\HolderPayout;
use App\Models\PersonalAccessToken;
use App\Models\ReportingAdjustment;
use App\Models\ReportingCountryRule;
use App\Models\ReportingSale;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Services\Reporting\HolderRemunerationCalculator;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsReportingService;
use App\Services\WalletService;
use Brick\Math\BigDecimal;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Client feedback on the v4 holder report, point 12: for every scenario, no amount disappears, is
 * deducted twice or is paid twice — per transaction, per report and per settlement.
 *
 *   per sale:   V = P − B − R;  V = D + TVAc + Σ RT + RA;  ST = RT + TVAt − IR;  available + pending = ST
 *   per report: Σ rows = waterfall = Σ films = Σ fiscal periods = settlement of the month
 *   payouts:    never above what is due, settled and not paid yet
 */
class HolderReportIntegrityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var array<int, Content> */
    private array $films = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $this->admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        $base = Content::query()->where('status', Content::STATUS_PUBLISHED)->orderBy('id')->firstOrFail();
        for ($i = 0; $i < 4; $i++) {
            $film = $base->replicate();
            $film->slug = 'integritate-'.$i.'-'.Str::random(4);
            $film->original_title = 'Film '.($i + 1);
            $film->save();
            $this->films[] = $film;
        }
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_every_fiscal_scenario_keeps_each_sale_and_the_report_whole(): void
    {
        $payer = $this->holder('PJ plătitor SRL', 'PJ', 'payer', true, 0);
        $nonPayer = $this->holder('PJ neplătitor SRL', 'PJ', 'non_payer', null, 0);
        $person = $this->holder('Persoană fizică', 'PF', 'not_applicable', null, 12);
        // Individually configured tax rate (e.g. an exception for a titular over 60).
        $senior = $this->holder('Persoană fizică 60+', 'PF', 'not_applicable', null, 6);
        foreach ([$payer, $nonPayer, $person, $senior] as $i => $holder) {
            $this->contract($holder, $this->films[$i], $i === 1 ? 40 : 50);
        }
        ReportingCountryRule::query()->create(['country_code' => 'RO', 'regime' => 'domestic', 'vat_rate' => 19, 'effective_from' => '2026-01-01']);
        ReportingCountryRule::query()->create(['country_code' => 'IT', 'regime' => 'unvalidated', 'effective_from' => '2026-01-01']);

        $sales = collect();
        foreach ($this->films as $i => $film) {
            $sales->push($this->sale($film, '2026-11-0'.(2 + $i).' 20:00', 99));                       // RM, card
            $sales->push($this->sale($film, '2026-11-1'.$i.' 20:00', 79, bonus: 30));                  // partial bonus
            $sales->push($this->sale($film, '2026-11-1'.$i.' 21:00', 49, bonus: 49));                  // bonus only
            $sales->push($this->sale($film, '2026-11-2'.$i.' 20:00', 119, country: 'DE'));             // abroad, general rule
            $sales->push($this->sale($film, '2026-11-2'.$i.' 21:00', 99, country: 'RO'));              // abroad, country rule 19%
            $sales->push($this->sale($film, '2026-11-2'.$i.' 21:30', 99, country: 'IT'));              // abroad, not classified
            $sales->push($this->sale($film, '2026-11-2'.$i.' 22:00', 99, apple: [14.85, 1.19]));       // App Store, not settled
            $returned = $this->sale($film, '2026-11-2'.$i.' 23:00', 129);
            app(RightsReportingService::class)->markReturned($returned->fresh(), Carbon::parse('2026-11-28'));
            $sales->push($returned);
        }

        foreach ($sales as $sale) {
            $this->assertSaleIsWhole($sale->fresh('allocations'));
        }
        $ro = $sales->first(fn (ReportingSale $s) => $s->fresh()->country_code === 'RO')->fresh();
        $this->assertSame('RM', $ro->fiscal_regime);
        $this->assertEqualsWithDelta(15.81, $ro->vat_amount, 0.001); // 99 × 19 / 119
        $it = $sales->first(fn (ReportingSale $s) => $s->fresh()->country_code === 'IT')->fresh();
        $this->assertNull($it->fiscal_regime);
        $this->assertSame(0.0, (float) $it->allocations->sum('net_payable_amount'));
        $de = $sales->first(fn (ReportingSale $s) => $s->fresh()->country_code === 'DE')->fresh();
        $this->assertSame('EXPORT', $de->fiscal_regime);

        $report = $this->report('2026-11-01', '2026-11-30');
        $this->assertReportIsWhole($report);
        // The tax rate is the titular's own: 6% of RT for the senior, 12% for the other PF.
        $byHolder = collect($report['recovery']['rows'])->where('validation', 'ok')->groupBy('holder_id');
        foreach ($byHolder[$senior->id] as $row) {
            $this->assertEqualsWithDelta(round($row['remuneration'] * 0.06, 2), $row['withholding'], 0.001);
        }
        foreach ($byHolder[$person->id] as $row) {
            $this->assertEqualsWithDelta(round($row['remuneration'] * 0.12, 2), $row['withholding'], 0.001);
        }
        // Same sale, payer or not: the same base, remuneration and platform part (only the invoice VAT differs).
        $payerRow = collect($report['recovery']['rows'])->where('holder_id', $payer->id)->where('price', 99.0)->where('regime', 'RM')->where('store_commission', 0.0)->first();
        $this->assertEqualsWithDelta(82.50, $payerRow['distribution_base'], 0.001);
        $this->assertEqualsWithDelta(41.25, $payerRow['remuneration'], 0.001);
        $this->assertEqualsWithDelta(8.25, $payerRow['invoice_vat'], 0.001);
        $this->assertEqualsWithDelta(41.25, $payerRow['aggregator_share'], 0.001);
    }

    public function test_a_change_of_fiscal_status_and_of_share_inside_the_period_gives_distinct_fiscal_periods(): void
    {
        $service = app(RightsReportingService::class);
        $holder = $this->holder('Studio în schimbare SRL', 'PJ', 'non_payer', null, 0);
        $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[0]->id, 'share_percent' => 50, 'effective_from' => '2026-01-01', 'contract_reference' => 'Contract 7/2026'], $this->admin->id);
        ContentCreator::assignTitle($this->films[0]->id, $holder->id);

        $before = $this->sale($this->films[0], '2026-11-05 20:00', 99);
        // From the 15th the titular is a VAT payer; from the 20th its share is 60%.
        Carbon::setTestNow('2026-11-14 09:00');
        $service->createFiscalProfile(['content_creator_id' => $holder->id, 'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => 'payer', 'vat_rate' => 20,
            'vat_deductible' => true, 'withholding_enabled' => false, 'withholding_rate' => 0, 'payment_currency' => 'MDL', 'effective_from' => '2026-11-15'], $this->admin->id);
        $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[0]->id, 'share_percent' => 60, 'effective_from' => '2026-11-20', 'contract_reference' => 'Act adițional 1'], $this->admin->id);
        $middle = $this->sale($this->films[0], '2026-11-17 20:00', 99);
        $after = $this->sale($this->films[0], '2026-11-25 20:00', 99);

        // The earlier sale is not recalculated: still non-payer, 50%.
        $this->assertEqualsWithDelta(41.25, $before->fresh('allocations')->allocations->first()->net_payable_amount, 0.001);
        $this->assertEqualsWithDelta(49.50, $middle->fresh('allocations')->allocations->first()->net_payable_amount, 0.001);
        $this->assertEqualsWithDelta(59.40, $after->fresh('allocations')->allocations->first()->net_payable_amount, 0.001); // 82,50 × 60% = 49,50 + 9,90 VAT

        $report = $this->report('2026-11-01', '2026-11-30');
        $this->assertReportIsWhole($report);
        // With HOLDER_REPORT_JSON_CHANGES=path the report is written there, to check the Excel versions against the system.
        if ($path = getenv('HOLDER_REPORT_JSON_CHANGES')) {
            file_put_contents($path, json_encode($report));
        }
        $periods = $report['recovery']['holders'][0]['fiscal_periods'];
        $this->assertSame([['2026-11-01', '2026-11-14'], ['2026-11-15', '2026-11-19'], ['2026-11-20', '2026-11-30']], array_map(fn ($p) => [$p['from'], $p['to']], $periods));
        $this->assertSame(['non_payer', 'payer', 'payer'], array_column($periods, 'vat_status'));
        $this->assertSame([0.5, 0.5, 0.6], array_map(fn ($p) => $p['shares'][0]['share'], $periods));
        $this->assertEqualsWithDelta(41.25, $periods[0]['net'], 0.001);
        $this->assertEqualsWithDelta(49.50, $periods[1]['net'], 0.001);
        $this->assertEqualsWithDelta(59.40, $periods[2]['net'], 0.001);

        // A new version keeps the contract ID; the Excel rows point at the version of their date.
        $rows = collect($report['recovery']['rows'])->sortBy('purchased_at')->values();
        $this->assertSame([$holder->code.'-C001'], $rows->pluck('contract_code')->unique()->values()->all());
        $contractKey = $holder->code.'-C001/F'.str_pad((string) $this->films[0]->id, 4, '0', STR_PAD_LEFT);
        $this->assertSame([$contractKey.'/V1', $contractKey.'/V1', $contractKey.'/V2'], $rows->pluck('contract_version_key')->all());
        $this->assertSame([$holder->code.'/F1', $holder->code.'/F2', $holder->code.'/F2'], $rows->pluck('fiscal_version_key')->all());
        $this->assertCount(2, $report['recovery']['fiscal_versions']);
        $this->assertCount(2, $report['recovery']['contract_versions']);
    }

    public function test_delayed_store_settlement_late_return_and_payouts_never_lose_or_double_money(): void
    {
        CostSettingsVersion::query()->create(['usd_to_mdl_rate' => 17.8, 'effective_from' => '2020-01-01', 'is_active' => true]);
        $holder = $this->holder('Decontări SRL', 'PJ', 'non_payer', null, 0);
        $this->contract($holder, $this->films[0], 50);

        $card = $this->sale($this->films[0], '2026-10-05 20:00', 2400);
        $apple = $this->appStoreSale($this->films[0], '2026-10-06 20:00');
        $this->assertSame('pending', $apple->fresh()->settlement_status);
        $appleNet = (float) $apple->fresh('allocations')->allocations->first()->net_payable_amount;
        $this->assertEqualsWithDelta($appleNet, $apple->fresh('allocations')->allocations->first()->pending_settlement_amount, 0.001);

        $settlements = app(HolderSettlementService::class);
        Carbon::setTestNow('2026-11-02 10:00');
        $october = $settlements->statement($holder->fresh(), '2026-10');
        $cardNet = (float) $card->fresh('allocations')->allocations->first()->net_payable_amount;
        // Not settled by the store: kept on record, not payable yet, not lost.
        $this->assertEqualsWithDelta($cardNet + $appleNet, $october['total'], 0.001);
        $this->assertEqualsWithDelta($appleNet, $october['pending_settlement'], 0.001);
        $this->assertEqualsWithDelta($cardNet, $settlements->payableBalance($holder, '2026-10'), 0.001);

        // Paying more than what is settled and not paid yet is refused; a partial payout, then the rest.
        $this->payout($holder, '2026-10', $cardNet + 1, '2026-11-05')->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->payout($holder, '2026-10', 500, '2026-11-05')->assertCreated();
        $this->payout($holder, '2026-10', $cardNet - 500, '2026-11-18')->assertCreated();
        // The same amount a second time would be a double payment.
        $this->payout($holder, '2026-10', $cardNet - 500, '2026-11-19')->assertUnprocessable();
        $october = $settlements->statement($holder->fresh(), '2026-10');
        $this->assertEqualsWithDelta($appleNet, $october['carried_over'], 0.001);

        // October is closed; Apple settles late, with a commission different from the estimate.
        $this->postJson('/api/v1/admin/reporting/periods/2026-10/close', [], $this->auth())->assertOk();
        Carbon::setTestNow('2026-12-03 10:00');
        $this->appleImport('2026-10', 61.25)->assertCreated();
        $apple = $apple->fresh('allocations');
        $this->assertSame('settled', $apple->settlement_status);
        // The closed month did not move; the difference to the estimate is one regularisation, booked once.
        $this->assertEqualsWithDelta($appleNet, $apple->allocations->first()->net_payable_amount, 0.001);
        $regularisations = ReportingAdjustment::query()->where('reporting_sale_id', $apple->id)->get();
        $this->assertCount(1, $regularisations);
        $settledNet = $appleNet + (float) $regularisations->first()->net_amount;
        $this->assertNotEqualsWithDelta($appleNet, $settledNet, 0.001);

        // A return of the card sale after close: the whole remuneration comes back as a regularisation.
        app(RightsReportingService::class)->markReturned($card->fresh(), Carbon::parse('2026-12-03'));
        $returnAdj = ReportingAdjustment::query()->where('reporting_sale_id', $card->id)->sole();
        $this->assertEqualsWithDelta(-$cardNet, $returnAdj->net_amount, 0.001);

        // Over the whole history: due = Σ sales + Σ regularisations; paid = Σ payouts; nothing more, nothing less.
        $december = $settlements->statement($holder->fresh(), '2026-12');
        $due = $cardNet + $appleNet + (float) ReportingAdjustment::query()->where('content_creator_id', $holder->id)->sum('net_amount');
        $paid = (float) HolderPayout::query()->where('content_creator_id', $holder->id)->sum('amount');
        $this->assertEqualsWithDelta($due - $paid, $december['total'], 0.001);
        $this->assertEqualsWithDelta($settledNet - $cardNet, $december['total'], 0.001);
        $this->assertSame(0.0, $settlements->payableBalance($holder, '2026-12'));
    }

    public function test_viewer_pseudonyms_are_persistent_per_titular_and_cannot_link_titulars(): void
    {
        $first = $this->holder('Primul SRL', 'PJ', 'non_payer', null, 0);
        $second = $this->holder('Al doilea SRL', 'PJ', 'non_payer', null, 0);
        $this->contract($first, $this->films[0], 50);
        $this->contract($second, $this->films[1], 50);
        $viewer = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);

        $this->sale($this->films[1], '2026-10-01 20:00', 49, buyer: $other);
        $a = $this->sale($this->films[0], '2026-10-02 20:00', 49, buyer: $viewer);
        $b = $this->sale($this->films[1], '2026-10-03 20:00', 49, buyer: $viewer);
        $c = $this->sale($this->films[0], '2026-11-04 20:00', 49, buyer: $viewer);

        $codeOf = fn (ReportingSale $s) => $s->fresh('allocations')->allocations->first()->viewer_code;
        $this->assertSame('S000001', $codeOf($a));
        // The same person is S000002 at the second titular: the codes do not match across titulars.
        $this->assertSame('S000002', $codeOf($b));
        // A month later, the same code at the first titular.
        $this->assertSame('S000001', $codeOf($c));

        // The account is deleted: the code stays, and is never given to someone else.
        $viewer->delete();
        app(RightsReportingService::class)->recalculate($c->fresh());
        $this->assertSame('S000001', $codeOf($c));
        $newcomer = $this->sale($this->films[0], '2026-11-10 20:00', 49);
        $this->assertSame('S000002', $codeOf($newcomer));

        $report = $this->report('2026-11-01', '2026-11-30');
        $this->assertSame(2, $report['recovery']['waterfall']['viewers']);
    }

    public function test_contract_ids_start_from_the_titular(): void
    {
        $service = app(RightsReportingService::class);
        $holder = $this->holder('Coduri SRL', 'PJ', 'non_payer', null, 0);
        $one = $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[0]->id, 'share_percent' => 50, 'effective_from' => '2026-01-01'], $this->admin->id);
        $two = $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[1]->id, 'share_percent' => 50, 'effective_from' => '2026-01-01'], $this->admin->id);
        // One signed contract for a third film: the code is given explicitly.
        $three = $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[2]->id, 'share_percent' => 50, 'effective_from' => '2026-01-01', 'contract_code' => $holder->code.'-C002'], $this->admin->id);
        // A new version of the first contract keeps its code.
        $oneV2 = $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[0]->id, 'share_percent' => 55, 'effective_from' => '2026-06-01'], $this->admin->id);

        $this->assertSame($holder->code.'-C001', $one->contract_code);
        $this->assertSame($holder->code.'-C002', $two->contract_code);
        $this->assertSame($holder->code.'-C002', $three->contract_code);
        $this->assertSame($holder->code.'-C001', $oneV2->contract_code);
        $this->assertMatchesRegularExpression('/^T\d{4}-C\d{3}$/', $one->contract_code);

        $this->expectException(ValidationException::class);
        $service->createContractVersion(['content_creator_id' => $holder->id, 'content_id' => $this->films[3]->id, 'share_percent' => 50, 'effective_from' => '2026-01-01', 'contract_code' => 'T9999-C001'], $this->admin->id);
    }

    // ------------------------------------------------------------------ invariants

    private function assertSaleIsWhole(ReportingSale $sale): void
    {
        $d = fn (mixed $v): BigDecimal => HolderRemunerationCalculator::dec($v);
        $id = "vânzarea {$sale->id} ({$sale->country_code}, {$sale->gross_amount})";
        $returned = $sale->status === 'refunded';
        $v = $d($sale->gross_amount)->minus($d($sale->promo_credits))->minus($d($sale->refund_amount));
        $this->assertTrue($v->isEqualTo($d($sale->monetary_net_amount)), "V = P − B − R, {$id}");
        $this->assertTrue($v->isGreaterThanOrEqualTo(0), "V ≥ 0, {$id}");
        if ($returned) {
            $this->assertTrue($v->isZero(), "a returned sale keeps no money, {$id}");
        }
        $valid = $sale->allocations->where('validation_status', HolderRemunerationCalculator::OK);
        $rt = $valid->reduce(fn (BigDecimal $c, $a) => $c->plus($d($a->gross_share_amount)), BigDecimal::zero());
        if ($valid->isNotEmpty()) {
            // Everything collected ends up somewhere, exactly once: deductions, sale VAT, titulari, platform.
            $sumParts = $d($sale->deductions_amount)->plus($d($sale->vat_amount))->plus($rt)->plus($d($sale->platform_share_amount));
            $this->assertTrue($sumParts->isEqualTo($v), "V = D + TVAc + ΣRT + RA, {$id}: {$sumParts} ≠ {$v}");
        }
        foreach ($sale->allocations as $a) {
            $st = $d($a->gross_share_amount)->plus($d($a->vat_amount))->minus($d($a->withholding_amount));
            $this->assertTrue($st->isEqualTo($d($a->net_payable_amount)), "ST = RT + TVAt − IR, {$id}");
            $this->assertTrue($d($a->available_amount)->plus($d($a->pending_settlement_amount))->isEqualTo($d($a->net_payable_amount)), "available + pending = ST, {$id}");
            foreach (['gross_share_amount', 'vat_amount', 'withholding_amount', 'net_payable_amount', 'aggregator_share_amount'] as $field) {
                $this->assertGreaterThanOrEqual(0, (float) $a->{$field}, "{$field} ≥ 0, {$id}");
            }
            if ($a->validation_status !== HolderRemunerationCalculator::OK) {
                $this->assertSame(0.0, (float) $a->net_payable_amount, "an unvalidated share pays nothing, {$id}");
            } else {
                $this->assertTrue($d($a->distribution_base_amount)->minus($d($a->gross_share_amount))->isEqualTo($d($a->aggregator_share_amount)), "RA = BR − RT, {$id}");
            }
        }
        $result = $v->minus($d($sale->deductions_amount))->minus($d($sale->vat_amount))->minus($rt)
            ->minus($d($sale->holders_vat_amount))->plus($d($sale->holders_vat_deductible_amount));
        $this->assertTrue($result->isEqualTo($d($sale->aggregator_result_amount)), "AB = V − D − TVAc − RT − TVAt + TVAd, {$id}");
    }

    /** @param  array<string, mixed>  $report */
    private function assertReportIsWhole(array $report): void
    {
        $r = $report['recovery'];
        $w = $r['waterfall'];
        $rows = collect($r['rows']);
        $ok = $rows->where('validation', 'ok');
        $sum = fn (iterable $values) => round(collect($values)->sum(), 2);
        $this->assertEqualsWithDelta($sum($ok->pluck('net')), $w['net'], 0.001, 'Σ rows = waterfall');
        $this->assertEqualsWithDelta($sum($ok->pluck('remuneration')), $w['remuneration'], 0.001);
        $this->assertEqualsWithDelta($sum($rows->pluck('net')), $sum(collect($r['films'])->pluck('net_amount')), 0.001, 'Σ rows = Σ films');
        $this->assertEqualsWithDelta($w['monetary_net'], round($w['price'] - $w['bonus'] - $w['refund'], 2), 0.001, 'V = P − B − R');
        $this->assertEqualsWithDelta($w['invoice_total'], round($w['remuneration'] + $w['invoice_vat'], 2), 0.001);
        $this->assertEqualsWithDelta($w['net'], round($w['invoice_total'] - $w['withholding'], 2), 0.001);
        $this->assertEqualsWithDelta($w['distribution_base'], round($w['remuneration'] + $w['platform_contract_share'], 2), 0.001, 'BR = RT + RA');
        $periodNet = collect($r['holders'])->flatMap(fn ($h) => $h['fiscal_periods'])->sum('net');
        $this->assertEqualsWithDelta($w['net'], round($periodNet, 2), 0.001, 'Σ fiscal periods = report');
        $this->assertSame($rows->pluck('transaction_id')->unique()->count(), $w['purchases']);
        if (! empty($r['settlements'])) {
            $this->assertEqualsWithDelta($w['net'] + $w['adjustments_net'], round(collect($r['settlements'])->sum('current_net'), 2), 0.001, 'report = settlement');
        }
    }

    // ------------------------------------------------------------------ fixtures

    private function holder(string $name, string $person, ?string $status, ?bool $deductible, float $withholding): ContentCreator
    {
        $holder = ContentCreator::query()->create(['name' => $name, 'is_active' => true]);
        CreatorFiscalProfile::query()->create([
            'content_creator_id' => $holder->id, 'person_type' => $person, 'tax_residency' => 'MD', 'vat_status' => $status,
            'vat_rate' => $status === 'payer' ? 20 : 0, 'vat_deductible' => $deductible, 'withholding_enabled' => $withholding > 0,
            'withholding_rate' => $withholding, 'payment_currency' => 'MDL', 'effective_from' => '2026-01-01', 'status' => 'active',
        ]);

        return $holder->fresh();
    }

    private function contract(ContentCreator $holder, Content $film, float $share): void
    {
        CreatorContractVersion::query()->create([
            'content_creator_id' => $holder->id, 'content_id' => $film->id, 'share_percent' => $share, 'territories' => null,
            'effective_from' => '2026-01-01', 'status' => 'active',
        ]);
        ContentCreator::assignTitle($film->id, $holder->id);
    }

    /** @param  array{0: float, 1: float}|null  $apple  [store commission, conversion cost] of a sale not settled yet */
    private function sale(Content $film, string $at, float $price, float $bonus = 0, ?array $apple = null, ?string $country = null, ?User $buyer = null): ReportingSale
    {
        Carbon::setTestNow($at);
        $buyer ??= User::factory()->create(['status' => 'active']);
        if ($country !== null) {
            $buyer->billingAddresses()->create(['country_code' => $country, 'is_default' => true, 'full_name' => 'Spectator', 'address_line1' => '-', 'city' => '-', 'postal_code' => '0000']);
        }
        $entitlement = ContentEntitlement::query()->create([
            'user_id' => $buyer->id, 'content_id' => $film->id, 'offer_id' => null, 'access_type' => 'rental', 'quality' => 'HD',
            'status' => ContentEntitlement::STATUS_ACTIVE, 'currency' => 'MDL', 'access_location' => $country === null ? 'moldova' : 'outside_moldova', 'price_amount' => $price,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2), 'meta' => ['offer_name' => '2 zile HD'],
        ]);
        $service = app(RightsReportingService::class);
        $sale = $service->capturePurchase($entitlement);
        $money = round($price - $bonus, 2);
        $sale->fundings()->delete();
        if ($bonus > 0) {
            $sale->fundings()->create(['source' => WalletFundingLot::SOURCE_PLATFORM, 'credits' => $bonus, 'valuation_status' => 'final']);
        }
        if ($money > 0) {
            $sale->fundings()->create([
                'source' => $apple ? WalletFundingLot::SOURCE_APPLE : WalletFundingLot::SOURCE_OWN, 'credits' => $money,
                'gross_value' => $money, 'commission_value' => $apple[0] ?? 0, 'fx_cost_value' => $apple[1] ?? 0,
                'net_value' => $money - ($apple[0] ?? 0) - ($apple[1] ?? 0), 'valuation_status' => $apple ? 'estimated' : 'final',
            ]);
        }
        $sale->forceFill([
            'promo_credits' => $bonus, 'own_credits' => $apple ? 0 : $money, 'apple_credits' => $apple ? $money : 0,
            'channel_commission_amount' => $apple[0] ?? 0, 'fx_cost_amount' => $apple[1] ?? 0,
        ])->save();
        $service->recalculate($sale);

        return $sale->fresh();
    }

    /** A film paid with App Store credit, through the real wallet ledger (estimated until Apple settles). */
    private function appStoreSale(Content $film, string $at): ReportingSale
    {
        Carbon::setTestNow($at);
        $user = User::factory()->create(['status' => 'active']);
        $wallets = app(WalletService::class);
        $wallet = $wallets->ensureWallet($user);
        $apple = AppleIapTransaction::query()->create([
            'transaction_id' => (string) Str::uuid(), 'original_transaction_id' => (string) Str::uuid(), 'user_id' => $user->id, 'wallet_id' => $wallet->id,
            'product_id' => 'md.filmoteca.credits.99', 'credits_granted' => 99, 'apple_price' => 4990, 'apple_currency' => 'USD',
            'environment' => 'Production', 'status' => AppleIapTransaction::STATUS_CREDITED, 'credited_at' => now(),
        ]);
        $wallets->credit($wallet->fresh(), 99, 'top_up', 'App Store', ['funding_source' => 'apple'], $apple);
        $debit = $wallets->debit($wallet->fresh(), 99, 'purchase', 'Film');
        $entitlement = ContentEntitlement::query()->create([
            'user_id' => $user->id, 'content_id' => $film->id, 'access_type' => 'rental', 'quality' => 'HD',
            'status' => ContentEntitlement::STATUS_ACTIVE, 'currency' => 'MDL', 'access_location' => 'moldova', 'price_amount' => 99,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2), 'meta' => [],
        ]);

        return app(RightsReportingService::class)->capturePurchase($entitlement, $debit);
    }

    private function appleImport(string $month, float $receivedMdl)
    {
        $report = implode("\n", [
            "Start Date\tEnd Date\tUPC\tISRC/ISBN\tVendor Identifier\tQuantity\tPartner Share\tExtended Partner Share\tPartner Share Currency\tSales or Return\tApple Identifier\tArtist/Show/Developer/Author\tTitle\tLabel/Studio/Network/Developer/Publisher\tGrid\tProduct Type Identifier\tISAN/Other Identifier\tCountry Of Sale\tPre-order Flag\tPromo Code\tCustomer Price\tCustomer Currency",
            "10/01/2026\t10/31/2026\t\t\tmd.filmoteca.credits.99\t1\t3.50\t3.50\tUSD\tS\t123\tFilmoteca\t99 credite\t\t\tIA1\t\tMD\t\t\t4.99\tUSD",
            'Total_Rows	1',
        ]);

        return $this->post('/api/v1/admin/reporting/apple-settlements', [
            'file' => UploadedFile::fake()->createWithContent('apple-financial-report.txt', $report),
            'month' => $month, 'received_mdl' => $receivedMdl,
        ], [...$this->auth(), 'Accept' => 'application/json']);
    }

    private function payout(ContentCreator $holder, string $month, float $amount, string $paidAt)
    {
        return $this->postJson('/api/v1/admin/reporting/payouts', [
            'content_creator_id' => $holder->id, 'month' => $month, 'amount' => round($amount, 2), 'paid_at' => $paidAt,
        ], $this->auth());
    }

    /** @return array<string, mixed> */
    private function report(string $from, string $to): array
    {
        Carbon::setTestNow(Carbon::parse($to)->addDays(3));

        return $this->getJson("/api/v1/admin/finance/report?from={$from}&to={$to}", $this->auth())->assertOk()->json();
    }

    private function auth(): array
    {
        [, $token] = PersonalAccessToken::issue($this->admin, 'integrity-test');

        return ['Authorization' => 'Bearer '.$token];
    }
}
