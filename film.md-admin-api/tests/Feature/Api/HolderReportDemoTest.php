<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\PersonalAccessToken;
use App\Models\ReportingSale;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Services\RightsReportingService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The data of DEMO-raport-titular-noiembrie-2026-v2-cu-formule.xlsx run through the real engine,
 * on the v4 rule (one base without VAT for every titular, the invoice VAT added on top): T0001
 * 286,91 (RT 239,09 + TVA factură 47,82) · T0002 130,42 · T0003 119,12 · T0004 not validated. With HOLDER_REPORT_JSON=path the finance report
 * is also written there, to generate the Excel from it and check its formulas against the system.
 */
class HolderReportDemoTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_demo_month_gives_the_cents_of_the_validated_workbook(): void
    {
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $films = $this->films(5);
        [$studio, $nord, $ion, $nou] = [
            $this->holder('Studio Demo SRL', 'PJ', 'payer', true, 0),
            $this->holder('Nord Film SRL', 'PJ', 'non_payer', null, 0),
            $this->holder('Ion Regizorul', 'PF', 'not_applicable', null, 12),
            $this->holder('Studio Nou SRL', 'PJ', null, null, 0),
        ];
        $this->contract($studio, $films[0], 50, 'Contract nr. 1/2026');
        $this->contract($studio, $films[1], 40, 'Contract nr. 2/2026');
        $this->contract($nord, $films[2], 50, 'Contract nr. 3/2026');
        $this->contract($ion, $films[3], 50, 'Contract nr. 4/2026');
        $this->contract($nou, $films[4], 50, 'Contract nr. 5/2026');

        // October: what is carried into November.
        $this->sale($films[0], '2026-10-10 20:00', 1840, 'moldova', 'Card bancar (Visa / Mastercard)');
        $this->sale($films[3], '2026-10-12 20:00', 120, 'moldova', 'Card bancar (Visa / Mastercard)');

        // November, the 16 transactions of the DEMO.
        $this->sale($films[0], '2026-11-02 20:15', 120, 'moldova', 'Card bancar (Visa / Mastercard)');
        $this->sale($films[0], '2026-11-03 21:05', 49, 'moldova', 'Apple Pay', bonus: 20);
        $this->sale($films[0], '2026-11-05 19:40', 99, 'moldova', 'App Store', apple: [14.85, 1.19]);
        $this->sale($films[0], '2026-11-06 22:10', 119, 'outside_moldova', 'Card bancar (Visa / Mastercard)', country: 'RO');
        $this->sale($films[0], '2026-11-13 18:00', 49, 'moldova', 'Bonus de bun venit (credit promoțional)', bonus: 49);
        $this->sale($films[1], '2026-11-10 20:30', 129, 'moldova', 'MIA (plată instant)');
        $returned = $this->sale($films[1], '2026-11-15 21:45', 49, 'moldova', 'Card bancar (Visa / Mastercard)');
        $this->sale($films[1], '2026-11-17 23:00', 79, 'outside_moldova', 'Google Pay', country: 'DE');
        $this->sale($films[1], '2026-11-12 19:15', 39, 'moldova', 'Card bancar (Visa / Mastercard)', bonus: 10);
        $this->sale($films[2], '2026-11-04 20:00', 120, 'moldova', 'Card bancar (Visa / Mastercard)');
        $this->sale($films[2], '2026-11-08 17:30', 120, 'outside_moldova', 'Card bancar (Visa / Mastercard)', country: 'FR');
        $this->sale($films[2], '2026-11-19 21:20', 49, 'moldova', 'Apple Pay');
        $this->sale($films[3], '2026-11-07 20:45', 120, 'moldova', 'Card bancar (Visa / Mastercard)');
        $this->sale($films[3], '2026-11-09 22:30', 120, 'outside_moldova', 'Card bancar (Visa / Mastercard)', country: 'IT');
        $this->sale($films[3], '2026-11-21 19:00', 99, 'moldova', 'App Store', apple: [29.70, 2.08]);
        $this->sale($films[4], '2026-11-20 20:00', 99, 'moldova', 'Card bancar (Visa / Mastercard)');
        app(RightsReportingService::class)->markReturned($returned->fresh(), Carbon::parse('2026-11-16'));

        Carbon::setTestNow('2026-12-03 10:00:00');
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $token] = PersonalAccessToken::issue($admin, 'demo-report');
        $response = $this->getJson('/api/v1/admin/finance/report?from=2026-11-01&to=2026-11-30', ['Authorization' => 'Bearer '.$token])->assertOk();

        if ($path = getenv('HOLDER_REPORT_JSON')) {
            file_put_contents($path, $response->getContent());
        }
        $statements = collect($response->json('recovery.settlements'))->keyBy('holder.name');
        $this->assertEqualsWithDelta(286.91, $statements['Studio Demo SRL']['current_net'], 0.001);
        $this->assertEqualsWithDelta(920.00, $statements['Studio Demo SRL']['previous_balance'], 0.001);
        $this->assertEqualsWithDelta(39.88, $statements['Studio Demo SRL']['pending_settlement'], 0.001);
        $this->assertEqualsWithDelta(1167.03, $statements['Studio Demo SRL']['available'], 0.001);
        // Not paid yet when the report is sent (by the 8th): the whole balance stays carried until the payout.
        $this->assertEqualsWithDelta(1167.03, $statements['Studio Demo SRL']['remaining_to_pay'], 0.001);
        $this->assertEqualsWithDelta(1206.91, $statements['Studio Demo SRL']['carried_over'], 0.001);
        $this->assertEqualsWithDelta(39.88, $statements['Studio Demo SRL']['carried_over_after_payment'], 0.001);
        $this->assertEqualsWithDelta(130.42, $statements['Nord Film SRL']['current_net'], 0.001);
        $this->assertEqualsWithDelta(0.0, $statements['Nord Film SRL']['available'], 0.001);
        $this->assertEqualsWithDelta(119.12, $statements['Ion Regizorul']['current_net'], 0.001);
        $this->assertEqualsWithDelta(163.12, $statements['Ion Regizorul']['carried_over'], 0.001);
        $this->assertSame(1, $statements['Studio Nou SRL']['unvalidated_sales']);
        $this->assertSame(1, $response->json('recovery.waterfall.unvalidated'));
        // Every sale of the DEMO is a 2-day rental (page 4 of the v3 PDF showed them as permanent).
        $this->assertSame([['label' => '2', 'purchases' => 16, 'amount' => 1459]], $response->json('durations'));

        // Contract IDs start from the titular; the paper reference is kept apart.
        $rows = collect($response->json('recovery.rows'));
        $studioRows = $rows->where('holder_id', $studio->id);
        $this->assertEqualsCanonicalizing([$studio->code.'-C001', $studio->code.'-C002'], $studioRows->pluck('contract_code')->unique()->values()->all());
        $this->assertSame($nord->code.'-C001', $rows->firstWhere('holder_id', $nord->id)['contract_code']);
        $this->assertSame('Contract nr. 1/2026', $studioRows->firstWhere('contract_code', $studio->code.'-C001')['contract_reference']);
        // Duration, access and quality apart; never "2 zile HD · HD".
        $this->assertSame(['48 ore · HD'], $rows->pluck('access_label')->unique()->values()->all());
        $this->assertSame(['Închiriere'], $rows->pluck('access_type')->unique()->values()->all());
        // Viewers: every DEMO sale has its own buyer, numbered per titular in the order of the first purchase.
        // S000001 is the October buyer of Studio Demo: the numbers persist from one month to the next.
        $this->assertSame(['S000002', 'S000003', 'S000004', 'S000005', 'S000006', 'S000007', 'S000008', 'S000009', 'S000010'],
            $studioRows->sortBy('viewer')->pluck('viewer')->unique()->values()->all());
        $this->assertSame('S000001', $rows->where('holder_id', $nord->id)->sortBy('purchased_at')->first()['viewer']);
        $holders = collect($response->json('recovery.holders'))->keyBy('name');
        $this->assertSame(9, $holders['Studio Demo SRL']['purchases']);
        $this->assertSame(1, $holders['Studio Demo SRL']['refunded_purchases']);
        $this->assertSame(1, $holders['Studio Demo SRL']['bonus_only_purchases']);
        $this->assertSame(9, $holders['Studio Demo SRL']['viewers']);
        // Paying viewers leave out the bonus-only purchase and the returned one.
        $this->assertSame(7, $holders['Studio Demo SRL']['paying_viewers']);
        // One fiscal period in November: nothing changed for any titular.
        $this->assertCount(1, $holders['Studio Demo SRL']['fiscal_periods']);
        $this->assertEqualsWithDelta(286.91, $holders['Studio Demo SRL']['fiscal_periods'][0]['net'], 0.001);

        // What Studio Demo SRL sees when it logs in: only its films, its share, its settlement.
        $titular = User::factory()->create(['name' => 'Studio Demo SRL (cont titular)', 'email' => 'studio-demo@example.com', 'status' => 'active']);
        $titular->syncRoleIds([\App\Models\Role::query()->where('name', 'Producer')->value('id')]);
        $studio->forceFill(['user_id' => $titular->id])->save();
        [, $holderToken] = PersonalAccessToken::issue($titular, 'demo-holder');
        $own = $this->getJson('/api/v1/admin/finance/report?from=2026-11-01&to=2026-11-30', ['Authorization' => 'Bearer '.$holderToken])->assertOk()
            ->assertJsonPath('scope.is_holder', true)
            ->assertJsonCount(1, 'recovery.holders')
            ->assertJsonPath('recovery.waterfall.net', 286.91)
            ->assertJsonPath('recovery.settlements.0.available', 1167.03);
        // The single v4 rule on the DEMO. The client's recalculation gives BR 520,30 · RT 239,08 · TVA factură 47,82 ·
        // total 286,90; the engine rounds RT per transaction (as the Excel does, row by row), hence 239,09 and 286,91.
        $w = $own->json('recovery.waterfall');
        $this->assertEqualsWithDelta(732.00, $w['price'], 0.001);
        $this->assertEqualsWithDelta(604.00, $w['monetary_net'], 0.001);
        $this->assertEqualsWithDelta(16.04, $w['deductions'], 0.001);
        $this->assertEqualsWithDelta(67.66, $w['vat_collected'], 0.001);
        $this->assertEqualsWithDelta(67.66, $w['vat_excluded'], 0.001);
        $this->assertEqualsWithDelta(520.30, $w['distribution_base'], 0.001);
        $this->assertEqualsWithDelta(239.09, $w['remuneration'], 0.001);
        $this->assertEqualsWithDelta(47.82, $w['invoice_vat'], 0.001);
        $this->assertEqualsWithDelta(286.91, $w['invoice_total'], 0.001);
        $this->assertEqualsWithDelta($w['remuneration'] + $w['invoice_vat'], $w['invoice_total'], 0.001);
        $this->assertStringNotContainsString('Nord Film', $own->getContent());
        if ($path = getenv('HOLDER_REPORT_JSON_HOLDER')) {
            file_put_contents($path, $own->getContent());
        }
    }

    /** @return array<int, Content> */
    private function films(int $count): array
    {
        $films = Content::query()->where('status', Content::STATUS_PUBLISHED)->orderBy('id')->take($count)->get()->all();
        $titles = ['Carbon', 'Teambuilding', 'Ultima vară', 'Drumul spre casă', 'Film nou'];
        while (count($films) < $count) {
            $copy = $films[0]->replicate();
            $copy->slug = Str::slug($titles[count($films)]).'-'.Str::random(4);
            $copy->original_title = $titles[count($films)];
            $copy->save();
            $films[] = $copy;
        }
        foreach ($films as $i => $film) {
            $film->forceFill(['original_title' => $titles[$i]])->save();
        }

        return $films;
    }

    private function holder(string $name, string $person, ?string $status, ?bool $deductible, float $withholding): ContentCreator
    {
        $holder = ContentCreator::query()->create(['name' => $name, 'is_active' => true]);
        CreatorFiscalProfile::query()->create([
            'content_creator_id' => $holder->id, 'person_type' => $person, 'tax_residency' => 'MD', 'vat_status' => $status,
            'vat_rate' => $status === 'payer' ? 20 : 0, 'vat_deductible' => $deductible, 'withholding_enabled' => $withholding > 0,
            'withholding_rate' => $withholding, 'payment_currency' => 'MDL', 'effective_from' => '2026-01-01', 'status' => 'active',
        ]);

        return $holder;
    }

    private function contract(ContentCreator $holder, Content $film, float $share, string $reference): void
    {
        CreatorContractVersion::query()->create([
            'content_creator_id' => $holder->id, 'content_id' => $film->id, 'share_percent' => $share, 'territories' => null,
            'effective_from' => '2026-01-01', 'contract_reference' => $reference, 'status' => 'active',
        ]);
        ContentCreator::assignTitle($film->id, $holder->id);
    }

    /** @param  array{0: float, 1: float}|null  $apple  [effective store commission, conversion cost] */
    private function sale(Content $film, string $at, float $price, string $location, string $channel, float $bonus = 0, ?array $apple = null, ?string $country = null): ReportingSale
    {
        Carbon::setTestNow($at);
        $buyer = User::factory()->create(['status' => 'active']);
        if ($country !== null) {
            $buyer->billingAddresses()->create(['country_code' => $country, 'is_default' => true, 'full_name' => 'Spectator', 'address_line1' => '-', 'city' => '-', 'postal_code' => '0000']);
        }
        $entitlement = ContentEntitlement::query()->create([
            'user_id' => $buyer->id, 'content_id' => $film->id, 'offer_id' => null, 'access_type' => 'rental', 'quality' => 'HD',
            'status' => ContentEntitlement::STATUS_ACTIVE, 'currency' => 'MDL', 'access_location' => $location, 'price_amount' => $price,
            'granted_at' => now(), 'starts_at' => now(), 'expires_at' => now()->addDays(2), 'meta' => ['offer_name' => '2 zile HD'],
        ]);
        $service = app(RightsReportingService::class);
        $sale = $service->capturePurchase($entitlement);

        // How it was paid (in the shop this comes from the wallet funding lots).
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
            'channel_commission_amount' => $apple[0] ?? 0, 'fx_cost_amount' => $apple[1] ?? 0, 'payment_method' => $channel,
        ])->save();
        $service->recalculate($sale);

        return $sale->fresh();
    }
}
