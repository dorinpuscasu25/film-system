<?php

namespace App\Services;

use App\Mail\UserInvitationMail;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\Invitation;
use App\Models\Offer;
use App\Models\PaymentTopUp;
use App\Models\ReportingAdjustment;
use App\Models\ReportingCountryRule;
use App\Models\ReportingPeriod;
use App\Models\ReportingSale;
use App\Models\ReportingSaleAllocation;
use App\Models\ReportingSaleFunding;
use App\Models\ReportingSettingsVersion;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletFundingAllocation;
use App\Models\WalletFundingLot;
use App\Models\WalletTransaction;
use App\Services\Reporting\HolderRemunerationCalculator;
use App\Services\Reporting\HolderSettlementService;
use App\Services\Reporting\ViewerPseudonymService;
use App\Support\FiscalStatus;
use App\Support\PaymentChannel;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RightsReportingService
{
    /** v4: one rule for every titular — BR = V − D − TVAc for all, RT without VAT, the titular's invoice VAT added on top (client review of the v3 DEMO). v3: the client's recovery schema (six fiscal scenarios, decimal arithmetic, validation). v2: contract cap. 6 — base from money actually collected (funding lots), store commission and conversion cost deducted, promotional credit excluded. */
    public const CALCULATION_VERSION = 'v4';

    public function __construct(
        protected ContentScopeService $contentScope,
        protected WalletFundingLedger $fundingLedger,
        protected HolderRemunerationCalculator $calculator = new HolderRemunerationCalculator,
        protected ViewerPseudonymService $pseudonyms = new ViewerPseudonymService,
    ) {}

    public function capturePurchase(ContentEntitlement $entitlement, ?WalletTransaction $walletTransaction = null): ReportingSale
    {
        $entitlement->loadMissing(['content', 'offer', 'user.defaultBillingAddress']);

        return DB::transaction(function () use ($entitlement, $walletTransaction): ReportingSale {
            $existing = ReportingSale::query()->where('content_entitlement_id', $entitlement->id)->first();
            if ($existing !== null) {
                return $existing->load('allocations');
            }
            $walletTransaction ??= $this->purchaseTransactionFor($entitlement);

            $purchasedAt = $entitlement->granted_at ?? $entitlement->created_at ?? now();
            $countryCode = $this->resolveCountryCode($entitlement);
            $settings = $this->settingsFor($purchasedAt);
            $domesticCountry = strtoupper((string) ($settings?->domestic_country_code ?: 'MD'));
            [$regime, $market, $countryVatRate] = $this->regimeFor($countryCode, $settings, $purchasedAt);
            $vatRate = $regime === HolderRemunerationCalculator::REGIME_DOMESTIC ? (float) ($countryVatRate ?? $settings?->domestic_vat_rate ?? 20) : 0.0;
            $gross = $this->money((float) $entitlement->price_amount);
            $vatAmount = $vatRate > 0 ? $this->money($gross - ($gross / (1 + $vatRate / 100))) : 0.0;
            $netExVat = $this->money($gross - $vatAmount);

            $sale = ReportingSale::query()->create([
                'uuid' => (string) Str::uuid(),
                'content_entitlement_id' => $entitlement->id,
                'wallet_transaction_id' => $walletTransaction?->id,
                'buyer_user_id' => $entitlement->user_id,
                'content_id' => $entitlement->content_id,
                'offer_id' => $entitlement->offer_id,
                'settings_version_id' => $settings?->id,
                'purchased_at' => $purchasedAt,
                'status' => 'completed',
                'calculation_status' => 'missing_contract',
                'calculation_version' => self::CALCULATION_VERSION,
                'country_code' => $countryCode,
                'market' => $market,
                'fiscal_regime' => $regime,
                'delivery_evidence' => $this->deliveryEvidence($entitlement, $countryCode),
                'sales_channel' => (string) Arr::get($entitlement->meta ?? [], 'sales_channel', 'web'),
                'payment_method' => (string) Arr::get($walletTransaction?->meta ?? [], 'payment_method', 'wallet'),
                'payment_processor' => Arr::get($walletTransaction?->meta ?? [], 'payment_processor', 'Filmoteca Wallet'),
                'currency' => $entitlement->currency ?: 'MDL',
                'content_title' => $entitlement->content?->original_title ?: 'Film șters',
                'offer_name' => $entitlement->offer?->name ?: Arr::get($entitlement->meta ?? [], 'offer_name'),
                'quality' => $entitlement->quality,
                'rental_days' => $this->rentalDaysOf($entitlement),
                'gross_amount' => $gross,
                'vat_rate' => $vatRate,
                'vat_amount' => $vatAmount,
                'net_ex_vat_amount' => $netExVat,
                'platform_share_amount' => $netExVat,
                'platform_vat_amount' => $vatAmount,
                'source_snapshot' => [
                    'content_id' => $entitlement->content_id,
                    'content_title' => $entitlement->content?->original_title,
                    'offer_id' => $entitlement->offer_id,
                    'offer_name' => $entitlement->offer?->name,
                    'offer_type' => $entitlement->access_type,
                    'quality' => $entitlement->quality,
                    'rental_days' => $this->rentalDaysOf($entitlement),
                    'access_location' => $entitlement->access_location,
                    'wallet_funding' => $walletTransaction?->meta,
                ],
            ]);

            $this->recordFundings($sale, $walletTransaction, $purchasedAt);
            $this->applyAllocations($sale, $purchasedAt, $countryCode, $domesticCountry);

            return $sale->fresh(['allocations', 'fundings']);
        });
    }

    /**
     * What paid for the sale, valued in real money (contract 6.4–6.7): the funding lots its wallet
     * debit consumed. Credit spent before the ledger existed (no lot) is valued from the debit's
     * per-source split; a sale with no wallet debit at all is taken as card money.
     */
    public function recordFundings(ReportingSale $sale, ?WalletTransaction $walletTransaction, CarbonInterface $at): void
    {
        $sale->fundings()->delete();
        $credits = round((float) $sale->gross_amount, 2);
        $rows = collect();

        if ($credits > 0 && $walletTransaction !== null) {
            $allocations = WalletFundingAllocation::query()->with('lot')->where('debit_transaction_id', $walletTransaction->id)->get();
            foreach ($allocations as $allocation) {
                if ($allocation->lot === null) {
                    continue;
                }
                $rows->push(['lot_id' => $allocation->lot_id, 'source' => $allocation->lot->source, 'credits' => (float) $allocation->amount,
                    'value' => $allocation->lot->valueOf((float) $allocation->amount), 'status' => $allocation->lot->valuation_status,
                    'channel' => $this->channelOfLot($allocation->lot)]);
            }

            $meta = $walletTransaction->meta ?? [];
            $hasSplit = array_key_exists('own_amount', $meta) || array_key_exists('platform_amount', $meta) || array_key_exists('apple_amount', $meta);
            foreach (WalletFundingLot::SPEND_ORDER as $source) {
                $declared = $hasSplit ? round((float) ($meta["{$source}_amount"] ?? 0), 2) : ($source === WalletFundingLot::SOURCE_OWN ? $credits : 0.0);
                $missing = round($declared - $rows->where('source', $source)->sum('credits'), 2);
                if ($missing > 0) {
                    $rows->push($this->unledgeredFunding($source, $missing, $at));
                }
            }
        } elseif ($credits > 0) {
            $rows->push($this->unledgeredFunding(WalletFundingLot::SOURCE_OWN, $credits, $at));
        }

        foreach ($rows as $row) {
            $sale->fundings()->create([
                'lot_id' => $row['lot_id'], 'source' => $row['source'], 'credits' => $row['credits'],
                'gross_value' => $row['value']['gross'], 'commission_value' => $row['value']['commission'],
                'fx_cost_value' => $row['value']['fx_cost'], 'net_value' => $row['value']['net'], 'valuation_status' => $row['status'],
            ]);
        }

        $bySource = fn (string $source): float => round((float) $rows->where('source', $source)->sum('credits'), 2);
        $commission = $this->money((float) $rows->sum(fn ($row) => $row['value']['commission']));
        $fxCost = $this->money((float) $rows->sum(fn ($row) => $row['value']['fx_cost']));
        $sale->forceFill([
            'promo_credits' => $bySource(WalletFundingLot::SOURCE_PLATFORM),
            'own_credits' => $bySource(WalletFundingLot::SOURCE_OWN),
            'apple_credits' => $bySource(WalletFundingLot::SOURCE_APPLE),
            'revenue_gross_amount' => $this->money((float) $rows->sum(fn ($row) => $row['value']['gross'])),
            'channel_commission_amount' => $commission,
            'fx_cost_amount' => $fxCost,
            'deductions_amount' => $this->money($commission + $fxCost + (float) $sale->other_deductions_amount),
            'valuation_status' => $rows->contains(fn ($row) => $row['status'] === WalletFundingLot::VALUATION_ESTIMATED)
                ? WalletFundingLot::VALUATION_ESTIMATED : WalletFundingLot::VALUATION_FINAL,
            'payment_method' => $this->paymentMethodLabel($rows),
        ])->save();
    }

    /** @return array{lot_id: null, source: string, credits: float, value: array, status: string} */
    protected function unledgeredFunding(string $source, float $credits, CarbonInterface $at): array
    {
        $valuation = $this->fundingLedger->valuation($source, $credits, null, $at);

        return [
            'lot_id' => null, 'source' => $source, 'credits' => $credits, 'status' => $valuation['valuation_status'],
            'value' => ['gross' => (float) $valuation['gross_value'], 'commission' => (float) $valuation['commission_value'],
                'fx_cost' => (float) $valuation['fx_cost_value'], 'net' => (float) $valuation['net_value']],
        ];
    }

    protected function paymentMethodLabel(Collection $rows): string
    {
        $paid = $rows->where('credits', '>', 0);
        $sources = $paid->pluck('source')->unique()->values();

        if ($sources->isEmpty()) {
            return 'free';
        }

        if ($sources->count() > 1) {
            return 'mixed';
        }

        return match ($sources->first()) {
            WalletFundingLot::SOURCE_APPLE => 'app_store',
            WalletFundingLot::SOURCE_PLATFORM => 'promotional',
            default => $this->ownMethodLabel($paid->pluck('channel')->unique()->values()),
        };
    }

    /**
     * Customer-paid money: which bank channel the top-ups behind it came through. Credit spent
     * before the funding ledger existed has no lot and was paid by card through MAIB.
     */
    protected function ownMethodLabel(Collection $channels): string
    {
        $known = $channels->filter()->values();

        if ($known->count() > 1) {
            return 'mixed_bank';
        }

        return match ($known->first()) {
            PaymentTopUp::CHANNEL_CARD => 'card_victoriabank',
            PaymentTopUp::CHANNEL_APPLE_PAY => 'apple_pay',
            PaymentTopUp::CHANNEL_GOOGLE_PAY => 'google_pay',
            PaymentTopUp::CHANNEL_MIA => 'mia',
            default => 'card_maib',
        };
    }

    protected function channelOfLot(WalletFundingLot $lot): ?string
    {
        if ($lot->source !== WalletFundingLot::SOURCE_OWN || $lot->source_type !== (new PaymentTopUp)->getMorphClass() || $lot->source_id === null) {
            return null;
        }

        $topUp = PaymentTopUp::query()->find($lot->source_id);

        return $topUp !== null ? PaymentChannel::ofTopUp($topUp) : null;
    }

    /** Re-runs the contract calculation for a sale (after its fundings were rebuilt or revalued). */
    public function recalculate(ReportingSale $sale): string
    {
        // A sale of a closed month is frozen (spec §16.15); changes to it go through regularise().
        if ($this->isFrozen($sale)) {
            return 'frozen';
        }

        return $this->applyAllocations($sale->fresh(), Carbon::parse($sale->purchased_at), $sale->country_code);
    }

    public function isFrozen(ReportingSale $sale): bool
    {
        return ReportingPeriod::isClosed(ReportingPeriod::monthOf(Carbon::parse($sale->purchased_at)));
    }

    /**
     * Books a change to a sale of a closed month as a regularisation in the current open month:
     * the sale is recalculated with $change applied inside a savepoint that is rolled back, and the
     * difference to what was reported becomes reporting_adjustments rows (one per titular). The
     * closed month's figures are left exactly as they were sent.
     *
     * @param  callable(ReportingSale): void  $change
     * @return Collection<int, ReportingAdjustment>
     */
    public function regularise(ReportingSale $sale, string $kind, callable $change, ?string $reason = null, ?int $createdBy = null, array $meta = []): Collection
    {
        $before = $this->stateOf($sale->fresh('allocations'));

        DB::beginTransaction();
        try {
            $copy = $sale->fresh();
            $change($copy);
            $this->applyAllocations($copy->fresh(), Carbon::parse($copy->purchased_at), $copy->country_code);
            $after = $this->stateOf($copy->fresh('allocations'));
        } finally {
            DB::rollBack();
        }

        $month = HolderSettlementService::adjustmentMonth();
        $holderIds = collect(array_keys($before['holders']))->merge(array_keys($after['holders']))->unique()->values();
        $rows = collect();
        foreach ($holderIds->isEmpty() ? collect([null]) : $holderIds as $index => $holderId) {
            $deltas = [];
            if ($index === 0) {
                foreach (ReportingAdjustment::SALE_AMOUNTS as $field) {
                    $deltas["{$field}_amount"] = $this->money(($after['sale'][$field] ?? 0) - ($before['sale'][$field] ?? 0));
                }
            }
            foreach (ReportingAdjustment::HOLDER_AMOUNTS as $field) {
                $deltas["{$field}_amount"] = $this->money(($after['holders'][$holderId][$field] ?? 0) - ($before['holders'][$holderId][$field] ?? 0));
            }
            if (collect($deltas)->every(fn ($value) => abs((float) $value) < 0.005)) {
                continue;
            }
            $rows->push(ReportingAdjustment::query()->create([
                'month' => $month, 'kind' => $kind, 'reporting_sale_id' => $sale->id, 'content_creator_id' => $holderId,
                'content_id' => $sale->content_id, 'content_title' => $sale->content_title,
                'original_month' => ReportingPeriod::monthOf(Carbon::parse($sale->purchased_at)),
                ...$deltas, 'reason' => $reason, 'created_by' => $createdBy, 'meta' => $meta ?: null,
            ]));
        }

        return $rows;
    }

    /** @return array{sale: array<string, float>, holders: array<int|string, array<string, float>>} */
    protected function stateOf(ReportingSale $sale): array
    {
        return [
            'sale' => [
                'price' => (float) $sale->gross_amount, 'bonus' => (float) $sale->promo_credits, 'refund' => (float) $sale->refund_amount,
                'monetary_net' => (float) $sale->monetary_net_amount, 'deductions' => (float) $sale->deductions_amount, 'vat_collected' => (float) $sale->vat_amount,
            ],
            'holders' => $sale->allocations->mapWithKeys(fn (ReportingSaleAllocation $a) => [(int) $a->content_creator_id => [
                'vat_excluded' => (float) $a->vat_excluded_amount, 'distribution_base' => (float) $a->distribution_base_amount,
                'remuneration' => (float) $a->gross_share_amount, 'invoice_vat' => (float) $a->vat_amount,
                'vat_deductible' => (float) $a->vat_deductible_amount, 'withholding' => (float) $a->withholding_amount,
                'net' => (float) $a->net_payable_amount, 'aggregator_share' => (float) $a->aggregator_share_amount,
            ]])->all(),
        ];
    }

    /**
     * A returned purchase: the whole real-money value is deducted as a refund (contract 6.5), so
     * the distribution base and every holder share drop to zero; the sale stays in the ledger.
     */
    public function markReturned(ReportingSale $sale, CarbonInterface $at, ?int $createdBy = null): string
    {
        if ($this->isFrozen($sale)) {
            // The month was already reported: the return is a regularisation of this month (spec §16.15).
            $this->regularise($sale, ReportingAdjustment::KIND_PURCHASE_RETURN,
                fn (ReportingSale $copy) => $copy->forceFill(['status' => 'refunded', 'refunded_at' => $at])->save(),
                'Cumpărare returnată după închiderea lunii', $createdBy);
            $sale->forceFill([
                'refunded_at' => $at,
                'calculation_snapshot' => [...($sale->calculation_snapshot ?? []), 'returned_after_close' => $at->toIso8601String()],
            ])->save();

            return 'regularised';
        }

        // R = the money part of the price (P − B); the calculation brings V, BR and every share to 0.
        $sale->forceFill(['status' => 'refunded', 'refunded_at' => $at])->save();

        return $this->recalculate($sale);
    }

    public function purchaseTransactionForEntitlement(ContentEntitlement $entitlement): ?WalletTransaction
    {
        return $this->purchaseTransactionFor($entitlement);
    }

    public function purchaseTransactionForSale(ReportingSale $sale): ?WalletTransaction
    {
        $entitlement = $sale->entitlement()->first();

        return $entitlement !== null ? $this->purchaseTransactionFor($entitlement) : null;
    }

    /** The wallet debit of a purchase captured after the fact (it isn't linked to the entitlement). */
    protected function purchaseTransactionFor(ContentEntitlement $entitlement): ?WalletTransaction
    {
        if ((float) $entitlement->price_amount <= 0 || $entitlement->offer_id === null) {
            return null;
        }
        $at = Carbon::parse($entitlement->granted_at ?? $entitlement->created_at ?? now());

        return WalletTransaction::query()
            ->where('user_id', $entitlement->user_id)
            ->where('type', WalletTransaction::TYPE_PURCHASE)
            ->where('reference_type', (new Offer)->getMorphClass())
            ->where('reference_id', $entitlement->offer_id)
            ->where('amount', -round((float) $entitlement->price_amount, 2))
            ->whereBetween('processed_at', [$at->copy()->subMinutes(10), $at->copy()->addMinutes(10)])
            ->orderBy('id')
            ->first();
    }

    /**
     * The recovery schema for one sale (HolderRemunerationCalculator; the "Calcul tranzacții" sheet):
     *   V = P − B − R, D = store commission + conversion cost (+ other admitted), BF = P − R − B,
     *   TVAc = BF × cota / (1 + cota), BR = V − D − TVAc (every titular), RT = BR × CT (without VAT),
     *   TVAt = RT × cota factură (added on top), TVAd, IR = RT × cota, ST = RT + TVAt − IR, RA = BR − RT.
     * When the store remits the VAT of App Store sales itself (setting store_remits_vat), that VAT is
     * already inside the store's deduction and is not collected nor deducted again.
     * The contract and the fiscal profile are those in force at the purchase date. A holder whose
     * fiscal data is incomplete gets no result ("unvalidated") until it is filled in; the sale is then
     * picked up again by recalculatePending(). Of the net, the part paid with App Store credit not yet
     * settled by Apple is "în curs de decontare" (6.29).
     */
    protected function applyAllocations(ReportingSale $sale, CarbonInterface $purchasedAt, ?string $countryCode, ?string $domesticCountry = null): string
    {
        $settings = $this->settingsFor($purchasedAt);
        $sale->loadMissing('fundings');
        [$regime, $market, $countryVatRate] = $this->regimeFor($countryCode, $settings, $purchasedAt);

        $returned = $sale->status === 'refunded';
        $monetaryCredits = round((float) $sale->own_credits + (float) $sale->apple_credits, 2);
        $calc = $this->calculator->sale([
            'price' => (float) $sale->gross_amount,
            'bonus' => (float) $sale->promo_credits,
            // A returned purchase gives the money part back; the store commission of credit that went
            // back into the wallet was never consumed.
            'refund' => $returned ? $monetaryCredits : 0,
            'store_commission' => $returned ? 0 : (float) $sale->channel_commission_amount,
            'fx_cost' => $returned ? 0 : (float) $sale->fx_cost_amount,
            'other_deductions' => $returned ? 0 : (float) $sale->other_deductions_amount,
            'regime' => $regime,
            'vat_rate_percent' => (float) ($countryVatRate ?? $settings?->domestic_vat_rate ?? 20),
            'bonus_in_vat_base' => (bool) ($settings?->bonus_in_vat_base ?? false),
            'store_vat_base' => ! $returned && (bool) ($settings?->store_remits_vat ?? false) ? (float) $sale->apple_credits : 0,
        ]);

        $pendingCredits = (float) $sale->fundings
            ->where('source', WalletFundingLot::SOURCE_APPLE)
            ->where('valuation_status', WalletFundingLot::VALUATION_ESTIMATED)
            ->sum('credits');
        $pendingRatio = ! $returned && $monetaryCredits > 0 ? min(1, $pendingCredits / $monetaryCredits) : 0.0;

        // The viewer keeps the pseudonym the titular already knows; a deleted account keeps the one it had.
        $previousViewerCodes = $sale->allocations()->pluck('viewer_code', 'content_creator_id')->all();
        $sale->allocations()->delete();

        $contracts = $this->contractsFor((int) $sale->content_id, $purchasedAt, $countryCode);
        $calculationStatus = $contracts->isEmpty() ? 'missing_contract' : 'calculated';
        $reasons = [];
        $money = fn (BigDecimal $value): string => HolderRemunerationCalculator::money($value);
        $zero = BigDecimal::zero();
        $totals = ['rt' => $zero, 'tvat' => $zero, 'tvad' => $zero, 'ir' => $zero, 'st' => $zero];
        $distributionBase = null;

        foreach ($contracts as $contract) {
            $fiscal = $this->fiscalProfileFor((int) $contract->content_creator_id, $purchasedAt);
            $result = $this->calculator->holder($calc, [
                'share_percent' => $contract->share_percent,
                'person_type' => $fiscal?->person_type,
                'tax_residency' => $fiscal?->tax_residency,
                'vat_status' => $fiscal?->vat_status,
                'vat_deductible' => $fiscal?->vat_deductible,
                'invoice_vat_rate_percent' => $fiscal?->vat_rate,
                'withholding_rate_percent' => $fiscal?->withholding_enabled ? $fiscal->withholding_rate : 0,
            ]);
            $valid = $result['validation'] === HolderRemunerationCalculator::OK;
            if (! $valid) {
                $calculationStatus = $fiscal === null ? 'missing_fiscal_profile' : ($calculationStatus === 'missing_fiscal_profile' ? $calculationStatus : 'unvalidated');
                $reasons[(string) $contract->content_creator_id] = $result['validation'];
            }
            // No final figure for a holder whose data is incomplete (spec §11 TEST 6).
            $take = fn (string $key): BigDecimal => $valid ? $result[$key] : BigDecimal::zero();
            $net = $take('net');
            $pending = HolderRemunerationCalculator::round2($net->multipliedBy(BigDecimal::of((string) round($pendingRatio, 6))));
            $distributionBase ??= $valid ? $result['distribution_base'] : null;

            $sale->allocations()->create([
                'content_creator_id' => $contract->content_creator_id,
                'contract_version_id' => $contract->id,
                'fiscal_profile_id' => $fiscal?->id,
                'holder_name' => $contract->creator?->name ?: 'Titular șters',
                'viewer_code' => $sale->buyer_user_id !== null
                    ? $this->pseudonyms->codeFor((int) $contract->content_creator_id, (int) $sale->buyer_user_id)
                    : ($previousViewerCodes[$contract->content_creator_id] ?? $this->pseudonyms->codeFor((int) $contract->content_creator_id, null)),
                'share_percent' => $contract->share_percent,
                'vat_excluded_amount' => $money($take('vat_excluded')),
                'distribution_base_amount' => $money($take('distribution_base')),
                'gross_share_amount' => $money($take('remuneration')),
                'vat_amount' => $money($take('invoice_vat')),
                'vat_deductible_amount' => $money($take('vat_deductible')),
                // v4: the remuneration is without VAT; the invoice VAT is added on top of it.
                'base_share_amount' => $money($take('remuneration')),
                'withholding_rate' => $fiscal?->withholding_enabled ? $fiscal->withholding_rate : 0,
                'withholding_amount' => $money($take('withholding')),
                'net_payable_amount' => $money($net),
                'aggregator_share_amount' => $money($take('aggregator_share')),
                'validation_status' => $result['validation'],
                'available_amount' => $money($net->minus($pending)),
                'pending_settlement_amount' => $money($pending),
                'person_type' => $fiscal?->person_type,
                'tax_residency' => $fiscal?->tax_residency,
                'is_vat_registered' => $fiscal?->vat_status === FiscalStatus::PAYER,
                'vat_status' => $fiscal?->vat_status,
                'vat_deductible' => $fiscal?->vat_deductible,
                'invoice_vat_rate' => $fiscal?->vat_status === FiscalStatus::PAYER ? $fiscal->vat_rate : 0,
                'contract_snapshot' => $contract->only(['id', 'content_creator_id', 'content_id', 'share_percent', 'territories', 'exploitation_models', 'effective_from', 'effective_until', 'contract_reference', 'contract_code']),
                'fiscal_snapshot' => $fiscal?->only(['id', 'person_type', 'tax_residency', 'vat_status', 'is_vat_registered', 'vat_rate', 'vat_deductible', 'withholding_enabled', 'withholding_rate', 'tax_identifier', 'iban', 'payment_currency', 'min_payout_amount', 'effective_from', 'effective_until']),
            ]);

            $totals['rt'] = $totals['rt']->plus($take('remuneration'));
            $totals['tvat'] = $totals['tvat']->plus($take('invoice_vat'));
            $totals['tvad'] = $totals['tvad']->plus($take('vat_deductible'));
            $totals['ir'] = $totals['ir']->plus($take('withholding'));
            $totals['st'] = $totals['st']->plus($net);
        }

        // The film's base is shared out once: what the holders do not get is the aggregator's part
        // (with one holder this is RA = BR − RT; several holders — question Î12 — share the same base).
        $platformShare = $distributionBase !== null ? $distributionBase->minus($totals['rt']) : $zero;
        $firstExcluded = $sale->allocations()->where('validation_status', HolderRemunerationCalculator::OK)->orderBy('id')->value('vat_excluded_amount');
        // AB = V − D − TVAc − Σ RT − Σ TVAt + Σ TVAd: the invoice VAT paid to the titulari is a cost, recovered when deductible.
        $aggregatorResult = $calc['monetary_net']->minus($calc['deductions'])->minus($calc['vat_collected'])->minus($totals['rt'])->minus($totals['tvat'])->plus($totals['tvad']);

        $sale->forceFill([
            'calculation_status' => $calculationStatus,
            'calculation_version' => self::CALCULATION_VERSION,
            'validation_reasons' => $reasons ?: null,
            'market' => $market,
            'fiscal_regime' => $regime,
            'refund_amount' => $money($calc['refund']),
            'monetary_net_amount' => $money($calc['monetary_net']),
            'deductions_amount' => $money($calc['deductions']),
            'vat_rate' => (float) (string) $calc['vat_rate']->multipliedBy(100),
            'vat_base_amount' => $money($calc['vat_base']),
            'vat_amount' => $money($calc['vat_collected']),
            'net_ex_vat_amount' => $money($calc['monetary_net']->minus($calc['vat_collected'])),
            'distribution_base_amount' => $money($distributionBase ?? $zero),
            'holders_gross_amount' => $money($totals['rt']),
            'holders_vat_amount' => $money($totals['tvat']),
            'holders_vat_deductible_amount' => $money($totals['tvad']),
            'withholding_amount' => $money($totals['ir']),
            'holders_net_amount' => $money($totals['st']),
            'platform_share_amount' => $money($platformShare),
            'platform_vat_amount' => $money($calc['vat_collected']->minus($totals['tvad'])),
            'aggregator_result_amount' => $money($aggregatorResult),
            'settlement_status' => $pendingRatio > 0 ? 'pending' : 'settled',
            'calculation_snapshot' => [
                ...(($sale->calculation_snapshot['version'] ?? null) !== null && ($sale->calculation_snapshot['version'] ?? null) !== self::CALCULATION_VERSION
                    ? ['previous' => $sale->calculation_snapshot] : []),
                'version' => self::CALCULATION_VERSION,
                'formula' => 'Schema de recuperare v4 (aceeași regulă pentru toți titularii): V = P − B − R; D = comision magazin + conversie + alte; '
                    .'BF = P − R − B(dacă bonusul nu intră în baza TVA); TVAc = BF × cota / (1 + cota) (fără partea cu TVA remisă de magazin); '
                    .'BR = V − D − TVAc; RT = BR × CT (fără TVA); TVAt = RT × cota factură (adăugată peste); TVAd = TVAt dacă e deductibilă; '
                    .'IR = RT × cota; total factură = RT + TVAt; ST = RT + TVAt − IR; RA = BR − RT',
                'settings_version_id' => $settings?->id,
                'regime' => $regime,
                'bonus_in_vat_base' => (bool) ($settings?->bonus_in_vat_base ?? false),
                'unknown_country_regime' => $settings?->unknown_country_regime ?? 'export',
                'foreign_country_regime' => $settings?->foreign_country_regime ?? 'export',
                'country_rule_id' => $this->countryRuleFor($countryCode, $purchasedAt)?->id,
                'store_remits_vat' => (bool) ($settings?->store_remits_vat ?? false),
                'store_vat_base' => (float) $money($calc['store_vat_base']),
                'store_vat' => (float) $money($calc['store_vat']),
                'pending_settlement_ratio' => round($pendingRatio, 6),
                'rounding' => '2 zecimale, jumătate în sus, după fiecare înmulțire/împărțire; aritmetică zecimală',
                // V = D + TVAc + Σ RT + partea agregatorului (checks the waterfall closes)
                'reconciled_amount' => (float) $money($calc['deductions']->plus(HolderRemunerationCalculator::dec($firstExcluded ?? 0))->plus($totals['rt'])->plus($platformShare)),
            ],
        ])->save();

        return $calculationStatus;
    }

    /**
     * RM or EXPORT for a delivery country (spec §16.16). A viewer abroad is not presumed to be an
     * export without VAT: online access may be taxed differently, so a sale to a foreign country
     * follows the rule in force (export, taxed as in RM, or not classified until validated). A sale
     * with no known country follows its own rule (question Î9). The market stays "export" for a
     * foreign country whatever its fiscal regime.
     *
     * A rule for the country itself (reporting_country_rules, in force at the sale date) comes
     * first, so the VAT of each jurisdiction can be configured later without changing the engine.
     *
     * @return array{0: ?string, 1: string, 2: ?float} [fiscal regime, market, VAT rate % of the country rule (null = domestic rate)]
     */
    public function regimeFor(?string $countryCode, ?ReportingSettingsVersion $settings, ?CarbonInterface $at = null): array
    {
        $domestic = strtoupper((string) ($settings?->domestic_country_code ?: 'MD'));
        $country = strtoupper((string) $countryCode);
        if ($country !== '' && $country !== 'XX') {
            if ($country === $domestic) {
                return [HolderRemunerationCalculator::REGIME_DOMESTIC, 'domestic', null];
            }
            $rule = $this->countryRuleFor($country, $at ?? now());

            return match ($rule?->regime ?? $settings?->foreign_country_regime ?? 'export') {
                'domestic' => [HolderRemunerationCalculator::REGIME_DOMESTIC, 'export', $rule?->vat_rate],
                'unvalidated' => [null, 'export', null],
                default => [HolderRemunerationCalculator::REGIME_EXPORT, 'export', null],
            };
        }

        return match ($settings?->unknown_country_regime ?? 'export') {
            'domestic' => [HolderRemunerationCalculator::REGIME_DOMESTIC, 'domestic', null],
            'unvalidated' => [null, 'unknown', null],
            default => [HolderRemunerationCalculator::REGIME_EXPORT, 'export', null],
        };
    }

    /** The VAT rule of a delivery country in force at a date, if one was configured. */
    public function countryRuleFor(?string $countryCode, CarbonInterface $at): ?ReportingCountryRule
    {
        $country = strtoupper((string) $countryCode);
        if ($country === '' || $country === 'XX') {
            return null;
        }

        return ReportingCountryRule::query()->where('is_active', true)->where('country_code', $country)
            ->where('effective_from', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $at))
            ->latest('effective_from')->first();
    }

    /**
     * The access period of a purchase in days: the offer's, else the entitlement's own window for a
     * rental (a purchase without an offer, e.g. a manual grant), else null (permanent).
     */
    protected function rentalDaysOf(ContentEntitlement $entitlement): ?int
    {
        if ($entitlement->offer?->rental_days) {
            return (int) $entitlement->offer->rental_days;
        }
        if ($entitlement->access_type === 'rental' && $entitlement->expires_at !== null) {
            $start = Carbon::parse($entitlement->starts_at ?? $entitlement->granted_at ?? $entitlement->created_at ?? now());

            return max(1, (int) round($start->diffInHours(Carbon::parse($entitlement->expires_at)) / 24));
        }

        return null;
    }

    /** "2" (days), "rental" (a rental whose length is unknown) or "permanent" — never a rental shown as permanent. */
    protected function durationOf(ReportingSale $sale): string
    {
        if ($sale->rental_days) {
            return (string) $sale->rental_days;
        }

        return ($sale->source_snapshot['offer_type'] ?? null) === 'rental' ? 'rental' : 'permanent';
    }

    /**
     * Repairs sales captured before their titular had a contract/fiscal profile set up.
     * Sales already at calculation_status "calculated" are never touched.
     *
     * @return array{repaired: int, still_pending: int}
     */
    public function recalculatePending(): array
    {
        $repaired = 0;
        $stillPending = 0;

        ReportingSale::query()
            ->whereIn('calculation_status', ['missing_contract', 'missing_fiscal_profile', 'unvalidated'])
            ->orderBy('id')
            ->chunkById(200, function (Collection $sales) use (&$repaired, &$stillPending): void {
                foreach ($sales as $sale) {
                    if ($this->isFrozen($sale)) {
                        $stillPending++;

                        continue;
                    }
                    DB::transaction(function () use ($sale, &$repaired, &$stillPending): void {
                        $status = $this->applyAllocations($sale, Carbon::parse($sale->purchased_at), $sale->country_code);
                        $status === 'calculated' ? $repaired++ : $stillPending++;
                    });
                }
            });

        return ['repaired' => $repaired, 'still_pending' => $stillPending];
    }

    /**
     * Full sync: captures any purchase that isn't in the ledger yet, then repairs anything
     * still stuck without a contract/fiscal profile. Called on a schedule (see routes/console.php)
     * so the reporting numbers keep themselves current without an admin having to trigger it.
     *
     * @return array{captured: int, repaired: int, still_pending: int}
     */
    public function syncAll(): array
    {
        $captured = 0;

        ContentEntitlement::query()->whereDoesntHave('reportingSale')->with(['content', 'offer', 'user.defaultBillingAddress'])
            ->orderBy('id')->chunkById(100, function (Collection $entitlements) use (&$captured): void {
                foreach ($entitlements as $entitlement) {
                    $this->capturePurchase($entitlement);
                    $captured++;
                }
            });

        return ['captured' => $captured, ...$this->recalculatePending()];
    }

    public function dashboard(User $user, array $filters): array
    {
        $query = $this->filteredSalesQuery($user, $filters)->with('allocations');
        $sales = $query->orderBy('purchased_at')->get();
        $visibleCreatorIds = $this->visibleCreatorIds($user);

        if ($visibleCreatorIds !== null) {
            $sales->each(fn (ReportingSale $sale) => $sale->setRelation(
                'allocations',
                $sale->allocations->whereIn('content_creator_id', $visibleCreatorIds)->values(),
            ));
        }

        $summary = $this->summary($sales, $visibleCreatorIds !== null);
        $byFilm = $sales->groupBy('content_id')->map(function (Collection $rows): array {
            $first = $rows->first();

            return [
                'content_id' => $first?->content_id,
                'title' => $first?->content_title,
                'purchases' => $rows->where('gross_amount', '>', 0)->count(),
                'gross_amount' => $this->money($rows->sum('gross_amount')),
                'holder_gross_amount' => $this->money($rows->sum(fn (ReportingSale $s) => $s->allocations->sum('gross_share_amount'))),
                'withholding_amount' => $this->money($rows->sum(fn (ReportingSale $s) => $s->allocations->sum('withholding_amount'))),
                'net_payable_amount' => $this->money($rows->sum(fn (ReportingSale $s) => $s->allocations->sum('net_payable_amount'))),
            ];
        })->sortByDesc('gross_amount')->values();

        return [
            'scope' => ['is_holder' => $visibleCreatorIds !== null, 'creator_ids' => $visibleCreatorIds ?? []],
            'summary' => $summary,
            'by_film' => $byFilm,
            'timeline' => $this->dimension($sales, fn (ReportingSale $s) => $s->purchased_at?->format('Y-m-d') ?? 'N/A'),
            'countries' => $this->dimension($sales, fn (ReportingSale $s) => $s->country_code ?: 'N/A'),
            'qualities' => $this->dimension($sales, fn (ReportingSale $s) => $s->quality ?: 'N/A'),
            'durations' => $this->dimension($sales, fn (ReportingSale $s) => match ($key = $this->durationOf($s)) { 'permanent' => 'Permanent', 'rental' => 'Închiriere', default => $key.' zile' }),
            'channels' => $this->dimension($sales, fn (ReportingSale $s) => $s->sales_channel ?: 'N/A'),
            'payment_methods' => $this->dimension($sales, fn (ReportingSale $s) => $s->payment_method ?: 'N/A'),
            'transactions' => $sales->sortByDesc('purchased_at')->take(100)->map(fn (ReportingSale $sale) => $this->saleData($sale))->values(),
            'options' => [
                'contents' => $byFilm->map(fn (array $row) => ['id' => $row['content_id'], 'title' => $row['title']])->values(),
                'countries' => $sales->pluck('country_code')->filter()->unique()->sort()->values(),
            ],
        ];
    }

    /**
     * Everything the finance report needs in one pass over the sales: the
     * dashboard figures plus a per-holder breakdown and the full transaction
     * list. Buyer identity is deliberately left out so the report can be
     * forwarded to holders and management as-is.
     */
    public function financeReport(User $user, array $filters): array
    {
        $sales = $this->filteredSalesQuery($user, $filters)->with(['allocations', 'fundings'])->orderBy('purchased_at')->get();
        $visibleCreatorIds = $this->visibleCreatorIds($user);

        if ($visibleCreatorIds !== null) {
            $sales->each(fn (ReportingSale $sale) => $sale->setRelation(
                'allocations',
                $sale->allocations->whereIn('content_creator_id', $visibleCreatorIds)->values(),
            ));
        }

        $paid = $sales->where('gross_amount', '>', 0);
        $allocationSum = fn (Collection $rows, string $field): float => $this->money(
            (float) $rows->sum(fn (ReportingSale $s) => $s->allocations->sum($field)),
        );

        $byFilm = $sales->groupBy('content_id')->map(function (Collection $rows) use ($allocationSum): array {
            $first = $rows->first();

            return [
                'content_id' => $first?->content_id,
                'title' => $first?->content_title,
                'purchases' => $rows->where('gross_amount', '>', 0)->count(),
                'buyers' => $rows->pluck('buyer_user_id')->filter()->unique()->count(),
                'gross_amount' => $this->money($rows->sum('gross_amount')),
                'vat_amount' => $this->money($rows->sum('vat_amount')),
                'net_ex_vat_amount' => $this->money($rows->sum('net_ex_vat_amount')),
                'platform_share_amount' => $this->money($rows->sum('platform_share_amount')),
                'holder_gross_amount' => $allocationSum($rows, 'gross_share_amount'),
                'withholding_amount' => $allocationSum($rows, 'withholding_amount'),
                'net_payable_amount' => $allocationSum($rows, 'net_payable_amount'),
                'refund_amount' => $this->money($rows->sum('refund_amount')),
                'returned' => $rows->where('status', 'refunded')->count(),
                'base_amount' => $this->money($rows->where('status', '!=', 'refunded')->sum('distribution_base_amount')),
                'share_percents' => $rows->flatMap(fn (ReportingSale $s) => $s->allocations->pluck('share_percent'))
                    ->map(fn ($percent) => (float) $percent)->unique()->sort()->values(),
                'holders' => $rows->flatMap(fn (ReportingSale $s) => $s->allocations->pluck('holder_name'))->filter()->unique()->values(),
            ];
        })->sortByDesc('gross_amount')->values();

        $byHolder = $sales
            ->flatMap(fn (ReportingSale $sale) => $sale->allocations->map(fn ($allocation) => [$sale, $allocation]))
            ->groupBy(fn (array $pair) => $pair[1]->content_creator_id ?: $pair[1]->holder_name)
            ->map(function (Collection $pairs): array {
                $allocation = $pairs->first()[1];

                return [
                    'name' => $allocation->holder_name,
                    'person_type' => $allocation->person_type,
                    'is_vat_registered' => (bool) $allocation->is_vat_registered,
                    'share_percent' => $allocation->share_percent,
                    'films' => $pairs->map(fn (array $pair) => $pair[0]->content_title)->filter()->unique()->values(),
                    'purchases' => $pairs->filter(fn (array $pair) => $pair[0]->gross_amount > 0)->count(),
                    'gross_amount' => $this->money($pairs->sum(fn (array $pair) => $pair[0]->gross_amount)),
                    'gross_share_amount' => $this->money($pairs->sum(fn (array $pair) => $pair[1]->gross_share_amount)),
                    'withholding_amount' => $this->money($pairs->sum(fn (array $pair) => $pair[1]->withholding_amount)),
                    'net_payable_amount' => $this->money($pairs->sum(fn (array $pair) => $pair[1]->net_payable_amount)),
                ];
            })->sortByDesc('net_payable_amount')->values();

        return [
            'scope' => ['is_holder' => $visibleCreatorIds !== null],
            'summary' => [
                ...$this->summary($sales, $visibleCreatorIds !== null),
                'buyers' => $paid->pluck('buyer_user_id')->filter()->unique()->count(),
                'films_sold' => $paid->pluck('content_id')->unique()->count(),
                'refunds' => $sales->where('refund_amount', '>', 0)->count(),
                'without_holder' => $paid->filter(fn (ReportingSale $s) => $s->allocations->isEmpty())->count(),
            ],
            'money_flow' => $this->moneyFlow($sales, $visibleCreatorIds !== null),
            'recovery' => $this->recoveryReport($sales, $visibleCreatorIds, $filters),
            'by_channel' => $this->byPaymentChannel($sales),
            'by_film' => $byFilm,
            'by_holder' => $byHolder,
            'timeline' => $this->dimension($sales, fn (ReportingSale $s) => $s->purchased_at?->format('Y-m-d') ?? 'N/A'),
            'countries' => $this->dimension($sales, fn (ReportingSale $s) => $s->country_code ?: 'N/A'),
            'markets' => $this->dimension($sales, fn (ReportingSale $s) => $s->market ?: 'N/A'),
            'qualities' => $this->dimension($sales, fn (ReportingSale $s) => $s->quality ?: 'N/A'),
            'durations' => $this->dimension($sales, fn (ReportingSale $s) => $this->durationOf($s)),
            'payment_methods' => $this->dimension($sales, fn (ReportingSale $s) => $s->payment_method ?: 'N/A'),
            'transactions' => $sales->sortByDesc('purchased_at')->take(5000)->map(fn (ReportingSale $sale) => [
                'purchased_at' => $sale->purchased_at?->toIso8601String(),
                'film' => $sale->content_title,
                'offer' => $sale->offer_name,
                'quality' => $sale->quality,
                'rental_days' => $sale->rental_days,
                'access_type' => $this->accessOf($sale)['access_type'],
                'access_label' => $this->accessOf($sale)['label'],
                'country_code' => $sale->country_code,
                'market' => $sale->market,
                'payment_method' => $sale->payment_method,
                'gross_amount' => $sale->gross_amount,
                'vat_amount' => $sale->vat_amount,
                'platform_share_amount' => $sale->platform_share_amount,
                'holder_share_amount' => $this->money($sale->allocations->sum('gross_share_amount')),
                'holders' => $sale->allocations->pluck('holder_name')->filter()->implode(', '),
                'refund_amount' => $sale->refund_amount,
                'returned' => $sale->status === 'refunded',
                'promo_amount' => (float) $sale->promo_credits,
                'store_fees_amount' => $this->money((float) $sale->channel_commission_amount + (float) $sale->fx_cost_amount),
                'share_percent' => $sale->allocations->first()?->share_percent !== null ? (float) $sale->allocations->first()->share_percent : null,
                'calculation_status' => $sale->calculation_status,
            ])->values(),
        ];
    }

    /**
     * The holder report on the recovery schema (spec §14): the titular's fiscal data, the 13 steps
     * from sales to the net due, the films, one row per sale and titular with every input and every
     * result (the "Calcul tranzacții" sheet), the regularisations and the month's settlement.
     * Holder amounts are those of the titulari the user may see; unvalidated shares count as 0.
     *
     * @param  array<int, int>|null  $visibleCreatorIds
     * @return array<string, mixed>
     */
    protected function recoveryReport(Collection $sales, ?array $visibleCreatorIds, array $filters): array
    {
        $holderView = $visibleCreatorIds !== null;
        $from = Carbon::parse($filters['from'] ?? $sales->min('purchased_at') ?? now())->startOfDay();
        $to = Carbon::parse($filters['to'] ?? now())->endOfDay();
        $settings = $this->settingsFor($to);
        $dec = fn (mixed $v): BigDecimal => HolderRemunerationCalculator::dec($v);
        $sumSales = fn (string $field, ?callable $filter = null): float => (float) HolderRemunerationCalculator::money(
            ($filter ? $sales->filter($filter) : $sales)->reduce(fn (BigDecimal $c, ReportingSale $s) => $c->plus($dec($s->{$field})), BigDecimal::zero()));
        $pairs = $sales->flatMap(fn (ReportingSale $sale) => $sale->allocations->map(fn ($allocation) => [$sale, $allocation]));
        $sumAlloc = fn (string $field, ?Collection $rows = null): float => (float) HolderRemunerationCalculator::money(
            ($rows ?? $pairs)->reduce(fn (BigDecimal $c, array $pair) => $c->plus($dec($pair[1]->{$field})), BigDecimal::zero()));

        $holderIds = $holderView ? $visibleCreatorIds : $pairs->pluck('1.content_creator_id')->filter()->unique()->values()->all();
        if (! empty($filters['content_creator_id'])) {
            $holderIds = array_values(array_intersect($holderIds, [(int) $filters['content_creator_id']]));
        }
        $holders = ContentCreator::query()->whereIn('id', $holderIds)->orderBy('name')->get()->map(function (ContentCreator $holder) use ($to, $holderView): array {
            $fiscal = $this->fiscalProfileFor($holder->id, $to);

            return [
                'id' => $holder->id, 'code' => $holder->code, 'name' => $holder->name, 'company_name' => $holder->company_name,
                'person_type' => $fiscal?->person_type ?? $holder->person_type,
                'tax_residency' => $fiscal?->tax_residency ?? $holder->tax_residency,
                'vat_status' => $fiscal?->vat_status, 'vat_deductible' => $fiscal?->vat_deductible,
                'invoice_vat_rate' => $fiscal?->vat_status === FiscalStatus::PAYER ? (float) $fiscal->vat_rate : 0.0,
                'withholding_rate' => $fiscal?->withholding_enabled ? (float) $fiscal->withholding_rate : 0.0,
                'tax_identifier' => $fiscal?->tax_identifier ?? $holder->idno,
                'iban' => $fiscal?->iban ?? $holder->iban,
                'min_payout' => app(HolderSettlementService::class)->thresholdFor($holder, $to),
                'fiscal_effective_from' => $fiscal?->effective_from?->toDateString(),
                'diagnostics' => $holderView ? [] : $this->diagnostics($holder),
            ];
        })->values();
        $holders = $holders->map(fn (array $holder) => [
            ...$holder,
            'fiscal_periods' => $this->fiscalPeriods($holder['id'], $from, $to, $pairs->filter(fn (array $p) => (int) $p[1]->content_creator_id === $holder['id'])),
            ...$this->audience($pairs->filter(fn (array $p) => (int) $p[1]->content_creator_id === $holder['id'])),
        ])->values();

        $versions = $this->versionKeys($pairs);

        $rows = $sales->sortBy('purchased_at')->flatMap(function (ReportingSale $sale) use ($dec, $versions): Collection {
            $allocations = $sale->allocations->isNotEmpty() ? $sale->allocations : collect([null]);
            $access = $this->accessOf($sale);

            return $allocations->values()->map(fn ($a, int $i) => [
                'transaction_id' => strtoupper(substr((string) $sale->uuid, 0, 8)),
                'purchased_at' => $sale->purchased_at?->toIso8601String(),
                'content_id' => $sale->content_id,
                'film' => $sale->content_title,
                'holder_id' => $a?->content_creator_id,
                'contract_code' => $a !== null ? ($versions['contracts'][$a->contract_version_id]['code'] ?? $a->contract_snapshot['contract_code'] ?? null) : null,
                'contract_version_key' => $a !== null ? ($versions['contracts'][$a->contract_version_id]['key'] ?? null) : null,
                'fiscal_version_key' => $a !== null ? ($versions['fiscal'][$a->fiscal_profile_id]['key'] ?? null) : null,
                'contract_reference' => $a?->contract_snapshot['contract_reference'] ?? null,
                'person_type' => $a?->person_type,
                'tax_residency' => $a?->tax_residency,
                'vat_payer' => $a?->vat_status === null ? null : ($a->vat_status === FiscalStatus::PAYER ? 'DA' : 'NU'),
                'vat_deductible' => $a === null || $a->vat_status === null ? null : ($a->vat_status === FiscalStatus::PAYER ? ($a->vat_deductible === null ? null : ($a->vat_deductible ? 'DA' : 'NU')) : 'NU'),
                'regime' => $sale->fiscal_regime,
                'price' => (float) $sale->gross_amount,
                'bonus' => (float) $sale->promo_credits,
                'refund' => (float) $sale->refund_amount,
                'store_commission' => $sale->status === 'refunded' ? 0.0 : (float) $sale->channel_commission_amount,
                'fx_cost' => $sale->status === 'refunded' ? 0.0 : (float) $sale->fx_cost_amount,
                'other_deductions' => $sale->status === 'refunded' ? 0.0 : (float) $sale->other_deductions_amount,
                'vat_base' => (float) $sale->vat_base_amount,
                'vat_rate' => (float) $sale->vat_rate / 100,
                'vat_collected' => (float) $sale->vat_amount,
                'store_vat_base' => (float) ($sale->calculation_snapshot['store_vat_base'] ?? 0),
                'store_vat' => (float) ($sale->calculation_snapshot['store_vat'] ?? 0),
                'share' => $a !== null ? (float) $a->share_percent / 100 : null,
                'invoice_vat_rate' => $a !== null ? (float) $a->invoice_vat_rate / 100 : 0.0,
                'withholding_rate' => $a !== null ? (float) $a->withholding_rate / 100 : 0.0,
                'vat_excluded' => (float) ($a?->vat_excluded_amount ?? 0),
                'distribution_base' => (float) ($a?->distribution_base_amount ?? 0),
                'remuneration' => (float) ($a?->gross_share_amount ?? 0),
                'invoice_vat' => (float) ($a?->vat_amount ?? 0),
                'invoice_total' => (float) HolderRemunerationCalculator::money($dec($a?->gross_share_amount ?? 0)->plus($dec($a?->vat_amount ?? 0))),
                'vat_deductible_amount' => (float) ($a?->vat_deductible_amount ?? 0),
                'withholding' => (float) ($a?->withholding_amount ?? 0),
                'net' => (float) ($a?->net_payable_amount ?? 0),
                'aggregator_share' => (float) ($a?->aggregator_share_amount ?? 0),
                'aggregator_result' => $i === 0 ? (float) $sale->aggregator_result_amount : 0.0,
                'validation' => $a?->validation_status ?? 'missing_contract',
                'validation_label' => $a === null ? 'fără contract' : (HolderRemunerationCalculator::REASON_LABELS[$a->validation_status] ?? null),
                'channel' => $sale->payment_method,
                'settlement' => $sale->settlement_status,
                'status' => $sale->status === 'refunded' ? 'returned' : 'completed',
                'viewer' => $a?->viewer_code,
                'offer' => $sale->offer_name,
                'quality' => $access['quality'],
                'access_type' => $access['access_type'],
                'access_duration' => $access['duration'],
                'access_label' => $access['label'],
                'bonus_only' => $this->isBonusOnly($sale),
            ]);
        })->values();

        $valid = $pairs->filter(fn (array $pair) => $pair[1]->validation_status === HolderRemunerationCalculator::OK);
        $films = $sales->groupBy('content_id')->map(function (Collection $filmSales) use ($dec, $sumAlloc): array {
            $first = $filmSales->first();
            $filmPairs = $filmSales->flatMap(fn (ReportingSale $s) => $s->allocations->map(fn ($a) => [$s, $a]));
            $sum = fn (string $field, ?callable $filter = null): float => (float) HolderRemunerationCalculator::money(
                ($filter ? $filmSales->filter($filter) : $filmSales)->reduce(fn (BigDecimal $c, ReportingSale $s) => $c->plus($dec($s->{$field})), BigDecimal::zero()));

            return [
                'content_id' => $first->content_id,
                'title' => $first->content_title,
                'holders' => $filmPairs->pluck('1.holder_name')->filter()->unique()->values(),
                'share_percents' => $filmPairs->pluck('1.share_percent')->map(fn ($p) => (float) $p)->unique()->sort()->values(),
                'purchases' => $filmSales->count(),
                'gross_amount' => $sum('gross_amount'),
                'domestic_amount' => $sum('gross_amount', fn (ReportingSale $s) => $s->fiscal_regime === HolderRemunerationCalculator::REGIME_DOMESTIC),
                'export_amount' => $sum('gross_amount', fn (ReportingSale $s) => $s->fiscal_regime === HolderRemunerationCalculator::REGIME_EXPORT),
                'bonus_amount' => $sum('promo_credits'),
                'refund_amount' => $sum('refund_amount'),
                'deductions_amount' => $sum('deductions_amount'),
                'distribution_base_amount' => $sumAlloc('distribution_base_amount', $filmPairs),
                'remuneration_amount' => $sumAlloc('gross_share_amount', $filmPairs),
                'invoice_vat_amount' => $sumAlloc('vat_amount', $filmPairs),
                'invoice_total_amount' => (float) HolderRemunerationCalculator::money($dec($sumAlloc('gross_share_amount', $filmPairs))->plus($dec($sumAlloc('vat_amount', $filmPairs)))),
                'withholding_amount' => $sumAlloc('withholding_amount', $filmPairs),
                'net_amount' => $sumAlloc('net_payable_amount', $filmPairs),
                'aggregator_share_amount' => $sumAlloc('aggregator_share_amount', $filmPairs),
                'unvalidated' => $filmPairs->filter(fn (array $p) => $p[1]->validation_status !== HolderRemunerationCalculator::OK)->count(),
                'returned' => $filmSales->where('status', 'refunded')->count(),
            ];
        })->sortByDesc('gross_amount')->values();

        $adjustments = ReportingAdjustment::query()
            ->whereBetween('month', [$from->format('Y-m'), $to->format('Y-m')])
            ->when($holderView, fn ($q) => $q->whereIn('content_creator_id', $visibleCreatorIds))
            ->orderBy('id')->get();
        $singleMonth = $from->format('Y-m') === $to->format('Y-m') && $from->day === 1;
        $settlements = $singleMonth ? app(HolderSettlementService::class)->statements($from->format('Y-m'), $holderIds) : collect();

        return [
            'parameters' => [
                'vat_rate' => (float) ($settings?->domestic_vat_rate ?? 20) / 100,
                'bonus_in_vat_base' => (bool) ($settings?->bonus_in_vat_base ?? false),
                'unknown_country_regime' => $settings?->unknown_country_regime ?? 'export',
                'foreign_country_regime' => $settings?->foreign_country_regime ?? 'export',
                'store_remits_vat' => (bool) ($settings?->store_remits_vat ?? false),
                'min_payout' => (float) ($settings?->min_payout_amount ?? HolderSettlementService::DEFAULT_MIN_PAYOUT),
                'calculation_version' => self::CALCULATION_VERSION,
            ],
            'holders' => $holders,
            'waterfall' => [
                'domestic_amount' => $sumSales('gross_amount', fn (ReportingSale $s) => $s->fiscal_regime === HolderRemunerationCalculator::REGIME_DOMESTIC),
                'export_amount' => $sumSales('gross_amount', fn (ReportingSale $s) => $s->fiscal_regime === HolderRemunerationCalculator::REGIME_EXPORT),
                'unclassified_amount' => $sumSales('gross_amount', fn (ReportingSale $s) => $s->fiscal_regime === null),
                'price' => $sumSales('gross_amount'),
                'bonus' => $sumSales('promo_credits'),
                'refund' => $sumSales('refund_amount'),
                'monetary_net' => $sumSales('monetary_net_amount'),
                'store_commission' => $sumSales('channel_commission_amount', fn (ReportingSale $s) => $s->status !== 'refunded'),
                'fx_cost' => $sumSales('fx_cost_amount', fn (ReportingSale $s) => $s->status !== 'refunded'),
                'other_deductions' => $sumSales('other_deductions_amount', fn (ReportingSale $s) => $s->status !== 'refunded'),
                'deductions' => $sumSales('deductions_amount'),
                'vat_collected' => $sumSales('vat_amount'),
                'vat_excluded' => $sumAlloc('vat_excluded_amount', $valid),
                'distribution_base' => $sumAlloc('distribution_base_amount', $valid),
                'remuneration' => $sumAlloc('gross_share_amount', $valid),
                'invoice_vat' => $sumAlloc('vat_amount', $valid),
                'invoice_total' => (float) HolderRemunerationCalculator::money($dec($sumAlloc('gross_share_amount', $valid))->plus($dec($sumAlloc('vat_amount', $valid)))),
                'store_vat' => (float) HolderRemunerationCalculator::money($sales->reduce(fn (BigDecimal $c, ReportingSale $s) => $c->plus($dec($s->calculation_snapshot['store_vat'] ?? 0)), BigDecimal::zero())),
                'vat_deductible' => $sumAlloc('vat_deductible_amount', $valid),
                'withholding' => $sumAlloc('withholding_amount', $valid),
                'net' => $sumAlloc('net_payable_amount', $valid),
                'aggregator_share' => $holderView ? null : $sumSales('platform_share_amount'),
                'aggregator_result' => $holderView ? null : $sumSales('aggregator_result_amount'),
                'adjustments_net' => (float) HolderRemunerationCalculator::money($adjustments->reduce(fn (BigDecimal $c, $a) => $c->plus($dec($a->net_amount)), BigDecimal::zero())),
                'share_percents' => $valid->pluck('1.share_percent')->map(fn ($p) => (float) $p)->unique()->sort()->values(),
                'unvalidated' => $pairs->count() - $valid->count(),
                'without_contract' => $sales->filter(fn (ReportingSale $s) => $s->allocations->isEmpty())->count(),
                ...$this->audience($pairs, $sales),
                // Informative (point 10): the platform's contractual part of the base, whatever VAT or tax applies.
                'platform_contract_share' => $sumAlloc('aggregator_share_amount', $valid),
            ],
            'fiscal_versions' => array_values($versions['fiscal']),
            'contract_versions' => array_values($versions['contracts']),
            'films' => $films,
            'rows' => $rows,
            'adjustments' => $adjustments->map(fn (ReportingAdjustment $a) => [
                'month' => $a->month, 'original_month' => $a->original_month, 'kind' => $a->kind, 'film' => $a->content_title,
                'holder_id' => $a->content_creator_id, 'reason' => $a->reason, 'price' => $a->price_amount, 'refund' => $a->refund_amount,
                'vat_collected' => $a->vat_collected_amount, 'distribution_base' => $a->distribution_base_amount,
                'remuneration' => $a->remuneration_amount, 'withholding' => $a->withholding_amount, 'net' => $a->net_amount,
            ])->values(),
            'settlements' => $settlements,
        ];
    }

    /**
     * From what viewers paid to what the holder receives, step by step (contract cap. 6):
     * returned purchases out, promotional credit out (not money), App Store commission and
     * conversion cost out, VAT on the money actually paid out → distribution base × contract %.
     * Card / MIA bank fees are not deducted from holders (6.7): the platform carries them.
     */
    protected function moneyFlow(Collection $sales, bool $holderView): array
    {
        $active = $sales->where('status', '!=', 'refunded');
        $vatOnPaid = $active->sum(function (ReportingSale $sale): float {
            $price = (float) $sale->gross_amount;
            $paid = (float) $sale->own_credits + (float) $sale->apple_credits;

            return $price > 0 ? (float) $sale->vat_amount * min(1, $paid / $price) : 0.0;
        });
        $allocations = fn (string $field): float => $this->money((float) $active->sum(fn (ReportingSale $s) => $s->allocations->sum($field)));

        return [
            'gross_amount' => $this->money($sales->sum('gross_amount')),
            'returned_amount' => $this->money($sales->where('status', 'refunded')->sum('gross_amount')),
            'returned_count' => $sales->where('status', 'refunded')->count(),
            'promo_amount' => $this->money($active->sum('promo_credits')),
            'paid_amount' => $this->money($active->sum(fn (ReportingSale $s) => (float) $s->own_credits + (float) $s->apple_credits)),
            'app_store_amount' => $this->money($active->sum('apple_credits')),
            'bank_amount' => $this->money($active->sum('own_credits')),
            'store_commission_amount' => $this->money($active->sum('channel_commission_amount')),
            'fx_cost_amount' => $this->money($active->sum('fx_cost_amount')),
            'bank_fees_amount' => 0.0,
            // Shown as the remainder so every step of the flow adds up to the cent (per-sale rounding).
            'vat_amount' => $this->money(max(0, (float) $active->sum(fn (ReportingSale $s) => (float) $s->own_credits + (float) $s->apple_credits)
                - (float) $active->sum('channel_commission_amount') - (float) $active->sum('fx_cost_amount')
                - (float) $active->sum('distribution_base_amount'))),
            'vat_on_paid_exact' => $this->money($vatOnPaid),
            'distribution_base_amount' => $this->money($active->sum('distribution_base_amount')),
            'holder_gross_amount' => $allocations('gross_share_amount'),
            'withholding_amount' => $allocations('withholding_amount'),
            'holder_net_amount' => $allocations('net_payable_amount'),
            'platform_share_amount' => $holderView ? null : $this->money($active->sum('platform_share_amount')),
        ];
    }

    /**
     * How viewers paid for the sales (returned purchases left out): card, Apple Pay, Google Pay,
     * MIA, App Store packs, promotional credit — with what each channel costs before the split.
     */
    protected function byPaymentChannel(Collection $sales): Collection
    {
        $fundings = $sales->where('status', '!=', 'refunded')
            ->flatMap(fn (ReportingSale $sale) => $sale->fundings->map(fn (ReportingSaleFunding $funding) => [$sale->id, $funding]));

        $lots = WalletFundingLot::query()->whereIn('id', $fundings->map(fn (array $pair) => $pair[1]->lot_id)->filter()->unique())->get()->keyBy('id');

        return $fundings
            ->groupBy(function (array $pair) use ($lots): string {
                $funding = $pair[1];

                return match ($funding->source) {
                    WalletFundingLot::SOURCE_PLATFORM => PaymentChannel::BONUS,
                    WalletFundingLot::SOURCE_APPLE => PaymentChannel::APP_STORE,
                    default => ($funding->lot_id !== null && $lots->has($funding->lot_id) ? $this->channelOfLot($lots[$funding->lot_id]) : null)
                        ?? PaymentTopUp::CHANNEL_CARD_LEGACY,
                };
            })
            ->map(function (Collection $pairs, string $channel): array {
                $fundings = $pairs->map(fn (array $pair) => $pair[1]);
                $storeFees = (float) $fundings->sum('commission_value') + (float) $fundings->sum('fx_cost_value');

                return [
                    'channel' => $channel,
                    'label' => match ($channel) {
                        PaymentTopUp::CHANNEL_CARD => 'Card bancar (Visa / Mastercard)',
                        PaymentChannel::BONUS => 'Bonus de bun venit (credit promoțional)',
                        default => PaymentChannel::label($channel),
                    },
                    'purchases' => $pairs->pluck(0)->unique()->count(),
                    'amount' => $this->money($fundings->sum('credits')),
                    'store_fees_amount' => $this->money($storeFees),
                    // Contract 6.7: bank / acquiring fees are carried by the platform, not deducted.
                    'bank_fees_amount' => 0.0,
                    'counted_amount' => $this->money($channel === PaymentChannel::BONUS ? 0 : (float) $fundings->sum('gross_value') - $storeFees),
                ];
            })
            ->sortByDesc('amount')
            ->values();
    }

    /** Payouts below this accumulate into the next months (contract 6.34). */
    public const MIN_PAYOUT = 1000.0;

    /**
     * The monthly commercial report per titular (contract 6.27–6.29), a)–j): the titular's works,
     * then one line per work × app × money source × fiscal regime with the transactions, revenue,
     * VAT, admitted deductions, distribution base, share, remuneration (its VAT apart), withholding
     * and net — the net split into "în curs de decontare" (App Store money not yet settled) and
     * "disponibil pentru plată". A sale paid from several sources is split pro rata to the money
     * each source actually brought in; promotional credit brings none (6.4).
     *
     * @param  array{month?: string, from?: string, to?: string, content_creator_id?: int}  $filters
     */
    public function commercialReport(User $user, array $filters): array
    {
        [$from, $to] = $this->reportPeriod($filters);
        $visibleCreatorIds = $this->visibleCreatorIds($user);
        $requested = isset($filters['content_creator_id']) ? [(int) $filters['content_creator_id']] : null;
        $holderIds = $visibleCreatorIds !== null
            ? ($requested !== null ? array_values(array_intersect($visibleCreatorIds, $requested)) : $visibleCreatorIds)
            : $requested;

        $sales = $this->filteredSalesQuery($user, ['from' => $from->toDateString(), 'to' => $to->toDateString()])
            ->with(['allocations' => fn ($query) => $query->when($holderIds !== null, fn ($q) => $q->whereIn('content_creator_id', $holderIds)), 'fundings'])
            ->orderBy('purchased_at')
            ->get();

        $pairs = $sales->flatMap(fn (ReportingSale $sale) => $sale->allocations->map(fn ($allocation) => [$sale, $allocation]));
        $ids = $holderIds ?? $pairs->pluck('1.content_creator_id')->filter()->unique()->values()->all();
        $holders = ContentCreator::query()->with('contents:id,original_title')->whereIn('id', $ids)->orderBy('name')->get();

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString(), 'month' => $from->format('Y-m')],
            'generated_at' => now()->toIso8601String(),
            'currency' => 'MDL',
            'holders' => $holders->map(fn (ContentCreator $holder) => $this->holderStatement(
                $holder,
                $pairs->filter(fn (array $pair) => (int) $pair[1]->content_creator_id === $holder->id)->values(),
            ))->values(),
            'notes' => [
                'App Store: valori estimate (preț × curs − comision Apple − cost conversie) până la reconcilierea decontării Apple; devin disponibile pentru plată după încasare (art. 6.29).',
                'Credit promoțional (bonus): nu constituie venit încasat și nu intră în Baza de Repartizare (art. 6.4).',
                'Comisioanele bancare și de procesare (MAIB, Visa, Mastercard) nu diminuează Baza de Repartizare (art. 6.7).',
            ],
        ];
    }

    /** @return array{0: Carbon, 1: Carbon} */
    protected function reportPeriod(array $filters): array
    {
        if (! empty($filters['month'])) {
            $start = Carbon::createFromFormat('Y-m', (string) $filters['month'])->startOfMonth();

            return [$start, $start->copy()->endOfMonth()];
        }
        if (! empty($filters['from']) || ! empty($filters['to'])) {
            return [
                Carbon::parse($filters['from'] ?? '2000-01-01')->startOfDay(),
                Carbon::parse($filters['to'] ?? now()->toDateString())->endOfDay(),
            ];
        }
        $previous = now()->subMonthNoOverflow()->startOfMonth(); // 6.27: the previous calendar month

        return [$previous, $previous->copy()->endOfMonth()];
    }

    /** @param  Collection<int, array{0: ReportingSale, 1: ReportingSaleAllocation}>  $pairs */
    protected function holderStatement(ContentCreator $holder, Collection $pairs): array
    {
        $lines = [];
        foreach ($pairs as [$sale, $allocation]) {
            $price = (float) $sale->gross_amount;
            $paidNet = (float) $sale->fundings->where('source', '!=', WalletFundingLot::SOURCE_PLATFORM)->sum('net_value');
            $fundings = $sale->fundings->isNotEmpty() ? $sale->fundings : collect([null]);

            foreach ($fundings as $funding) {
                $source = $funding?->source ?? WalletFundingLot::SOURCE_OWN;
                $isPromo = $source === WalletFundingLot::SOURCE_PLATFORM;
                $weight = $isPromo || $funding === null ? ($funding === null ? 1.0 : 0.0) : ($paidNet > 0 ? (float) $funding->net_value / $paidNet : 0.0);
                $credits = $funding !== null ? (float) $funding->credits : $price;
                $pending = $source === WalletFundingLot::SOURCE_APPLE && $funding?->valuation_status === WalletFundingLot::VALUATION_ESTIMATED;
                $key = implode('|', [$sale->content_id, $sale->sales_channel ?: 'web', $source, $sale->market]);

                $line = $lines[$key] ?? [
                    'content_id' => $sale->content_id, 'film' => $sale->content_title, 'channel' => $sale->sales_channel ?: 'web',
                    'money_source' => $source, 'market' => $sale->market, 'sale_ids' => [],
                    'credits' => 0.0, 'promo_credits' => 0.0, 'revenue_gross' => 0.0, 'vat_collected' => 0.0, 'commission' => 0.0,
                    'fx_cost' => 0.0, 'refunds' => 0.0, 'deductions' => 0.0, 'base' => 0.0, 'share_percent' => (float) $allocation->share_percent,
                    'remuneration_total' => 0.0, 'remuneration_vat' => 0.0, 'withholding' => 0.0, 'net' => 0.0,
                    'pending_settlement' => 0.0, 'available' => 0.0, 'estimated' => false,
                ];
                $line['sale_ids'][$sale->id] = true;
                $line['credits'] += $credits;
                $line['estimated'] = $line['estimated'] || $pending;
                if ($isPromo) {
                    $line['promo_credits'] += $credits;
                } else {
                    $line['revenue_gross'] += (float) ($funding?->gross_value ?? $sale->revenue_gross_amount);
                    $line['vat_collected'] += $price > 0 ? (float) $sale->vat_amount * $credits / $price : 0.0;
                    $line['commission'] += (float) ($funding?->commission_value ?? $sale->channel_commission_amount);
                    $line['fx_cost'] += (float) ($funding?->fx_cost_value ?? $sale->fx_cost_amount);
                    $line['refunds'] += (float) $sale->refund_amount * $weight;
                    $line['base'] += (float) $sale->distribution_base_amount * $weight;
                    $line['remuneration_total'] += (float) $allocation->gross_share_amount * $weight;
                    $line['remuneration_vat'] += (float) $allocation->vat_amount * $weight;
                    $line['withholding'] += (float) $allocation->withholding_amount * $weight;
                    $net = (float) $allocation->net_payable_amount * $weight;
                    $line['net'] += $net;
                    $line[$pending ? 'pending_settlement' : 'available'] += $net;
                }
                $lines[$key] = $line;
            }
        }

        $lines = collect($lines)->map(function (array $line): array {
            $line['transactions'] = count($line['sale_ids']);
            unset($line['sale_ids']);
            $line['deductions'] = $line['commission'] + $line['fx_cost'] + $line['refunds'];
            foreach (['credits', 'promo_credits', 'revenue_gross', 'vat_collected', 'commission', 'fx_cost', 'refunds', 'deductions', 'base',
                'remuneration_total', 'remuneration_vat', 'withholding', 'net', 'pending_settlement', 'available'] as $field) {
                $line[$field] = $this->money($line[$field]);
            }

            return $line;
        })->sortBy([['film', 'asc'], ['channel', 'asc'], ['money_source', 'asc']])->values();

        $sum = fn (string $field): float => $this->money((float) $lines->sum($field));
        $available = $sum('available');
        $soldIds = $lines->pluck('content_id')->unique();

        return [
            'holder' => [
                'id' => $holder->id, 'name' => $holder->name, 'company_name' => $holder->company_name,
                'person_type' => $holder->person_type, 'idno' => $holder->idno, 'is_vat_payer' => (bool) $holder->is_vat_payer,
                'vat_code' => $holder->vat_code, 'legal_address' => $holder->legal_address,
            ],
            // a) the works: everything the titular holds, sold this month or not
            'works' => $holder->contents->map(fn ($content) => [
                'content_id' => $content->id, 'title' => $content->original_title, 'had_sales' => $soldIds->contains($content->id),
            ])->sortBy('title')->values(),
            'lines' => $lines,
            'totals' => [
                'transactions' => $pairs->count(),                         // b)
                'credits' => $sum('credits'),
                'promo_credits' => $sum('promo_credits'),
                'revenue_gross' => $sum('revenue_gross'),                  // c)
                'vat_collected' => $sum('vat_collected'),                  // d)
                'commission' => $sum('commission'),                        // e)
                'fx_cost' => $sum('fx_cost'),
                'refunds' => $sum('refunds'),
                'deductions' => $sum('deductions'),
                'base' => $sum('base'),                                    // f)
                'share_percent' => $lines->pluck('share_percent')->unique()->count() === 1 ? $lines->first()['share_percent'] : null, // g)
                'remuneration_total' => $sum('remuneration_total'),        // h)
                'remuneration_vat' => $sum('remuneration_vat'),
                'withholding' => $sum('withholding'),                      // i)
                'net' => $sum('net'),
                'pending_settlement' => $sum('pending_settlement'),        // 6.29
                'available' => $available,
                'carried_over' => null,                                    // j) needs the payout register (stage 2)
                'below_minimum' => $available > 0 && $available < self::MIN_PAYOUT, // 6.34
                'min_payout' => self::MIN_PAYOUT,
            ],
        ];
    }

    public function exportRows(User $user, array $filters): Collection
    {
        $visibleCreatorIds = $this->visibleCreatorIds($user);

        return $this->filteredSalesQuery($user, $filters)
            ->with('allocations')
            ->orderBy('purchased_at')
            ->get()
            ->flatMap(function (ReportingSale $sale) use ($visibleCreatorIds): Collection {
                $allocations = $sale->allocations;
                if ($visibleCreatorIds !== null) {
                    $allocations = $allocations->whereIn('content_creator_id', $visibleCreatorIds);
                }
                if ($allocations->isEmpty()) {
                    return collect([$this->exportRow($sale, null)]);
                }

                return $allocations->values()->map(fn ($allocation, int $index) => $this->exportRow($sale, $allocation, $index === 0));
            })->values();
    }

    /**
     * Duration, type of access and quality of a purchase, kept apart; the label joins duration and
     * quality ("48 ore · HD", "7 zile · 4K", "Nelimitat · HD"), never the offer name (which may
     * already contain the quality).
     *
     * @return array{access_type: string, duration: string, quality: ?string, label: string}
     */
    public function accessOf(ReportingSale $sale): array
    {
        $duration = $this->durationOf($sale);
        $rental = $duration !== 'permanent';
        $days = ctype_digit($duration) ? (int) $duration : null;
        $durationLabel = match (true) {
            ! $rental => 'Nelimitat',
            $days === null => 'Închiriere',
            $days <= 3 => ($days * 24).' ore',
            default => $days.' zile',
        };
        $quality = $sale->quality !== null && trim((string) $sale->quality) !== '' ? strtoupper(trim((string) $sale->quality)) : null;

        return [
            'access_type' => $rental ? 'Închiriere' : 'Cumpărare',
            'duration' => $durationLabel,
            'quality' => $quality,
            'label' => implode(' · ', array_filter([$durationLabel, $quality])),
        ];
    }

    /** A purchase paid entirely with promotional bonus (no money of the viewer in it). */
    protected function isBonusOnly(ReportingSale $sale): bool
    {
        return (float) $sale->gross_amount > 0 && (float) $sale->promo_credits >= (float) $sale->gross_amount;
    }

    /**
     * Viewers and purchases (point 5): unique viewers, unique paying viewers (money actually kept,
     * after refunds), all purchases, refunded purchases, purchases paid only with bonus. A viewer is
     * the titular's pseudonym when the sale has titulari, else the buyer account.
     *
     * @param  Collection<int, array{0: ReportingSale, 1: ReportingSaleAllocation}>  $pairs
     * @return array{viewers: int, paying_viewers: int, purchases: int, refunded_purchases: int, bonus_only_purchases: int}
     */
    protected function audience(Collection $pairs, ?Collection $sales = null): array
    {
        $sales ??= $pairs->map(fn (array $p) => $p[0])->unique('id');
        $codeOfSale = $pairs->mapWithKeys(fn (array $p) => [$p[0]->id => $p[1]->content_creator_id.':'.$p[1]->viewer_code])->all();
        $viewerOf = fn (ReportingSale $sale): string => $sale->buyer_user_id !== null
            ? 'u'.$sale->buyer_user_id
            : ($codeOfSale[$sale->id] ?? 's'.$sale->id);
        $paying = $sales->filter(fn (ReportingSale $s) => (float) $s->monetary_net_amount > 0 && $s->status !== 'refunded');

        return [
            'viewers' => $sales->map($viewerOf)->unique()->count(),
            'paying_viewers' => $paying->map($viewerOf)->unique()->count(),
            'purchases' => $sales->count(),
            'refunded_purchases' => $sales->filter(fn (ReportingSale $s) => $s->status === 'refunded' || (float) $s->refund_amount > 0)->count(),
            'bonus_only_purchases' => $sales->filter(fn (ReportingSale $s) => $this->isBonusOnly($s))->count(),
        ];
    }

    /**
     * Stable keys of the fiscal profile and contract versions the report's shares were computed
     * with: T0001/F2 is the titular's 2nd fiscal profile, T0001-C001/V2 the 2nd version of a contract.
     * The Excel looks the fiscal data and the share up by these keys, so a change of status or of
     * percentage inside the period keeps every row on the version in force at its date.
     *
     * @return array{fiscal: array<int, array<string, mixed>>, contracts: array<int, array<string, mixed>>}
     */
    protected function versionKeys(Collection $pairs): array
    {
        $allocations = $pairs->map(fn (array $p) => $p[1]);
        $holderIds = $allocations->pluck('content_creator_id')->filter()->unique();
        $holderCodes = ContentCreator::query()->whereIn('id', $holderIds)->pluck('code', 'id');
        $fiscal = [];
        CreatorFiscalProfile::query()->whereIn('content_creator_id', $holderIds)->orderBy('effective_from')->orderBy('id')->get()
            ->groupBy('content_creator_id')->each(function (Collection $profiles, $holderId) use (&$fiscal, $holderCodes, $allocations): void {
                $profiles->values()->each(function (CreatorFiscalProfile $p, int $i) use (&$fiscal, $holderId, $holderCodes, $allocations): void {
                    if (! $allocations->contains('fiscal_profile_id', $p->id)) {
                        return;
                    }
                    $fiscal[$p->id] = [
                        'key' => ($holderCodes[$holderId] ?? sprintf('T%04d', $holderId)).'/F'.($i + 1),
                        'holder_id' => (int) $holderId, 'effective_from' => $p->effective_from?->toDateString(), 'effective_until' => $p->effective_until?->toDateString(),
                        'person_type' => $p->person_type, 'tax_residency' => $p->tax_residency, 'vat_status' => $p->vat_status, 'vat_deductible' => $p->vat_deductible,
                        'invoice_vat_rate' => $p->vat_status === FiscalStatus::PAYER ? (float) $p->vat_rate / 100 : 0.0,
                        'withholding_rate' => $p->withholding_enabled ? (float) $p->withholding_rate / 100 : 0.0,
                    ];
                });
            });
        $contracts = [];
        $codes = CreatorContractVersion::query()->whereIn('id', $allocations->pluck('contract_version_id')->filter()->unique())->pluck('contract_code')->filter()->unique();
        CreatorContractVersion::query()->whereIn('contract_code', $codes)->orderBy('effective_from')->orderBy('id')->get()
            ->groupBy(fn (CreatorContractVersion $c) => $c->contract_code.'|'.$c->content_id)
            ->each(function (Collection $versions) use (&$contracts, $allocations): void {
                $versions->values()->each(function (CreatorContractVersion $c, int $i) use (&$contracts, $allocations): void {
                    if (! $allocations->contains('contract_version_id', $c->id)) {
                        return;
                    }
                    $contracts[$c->id] = [
                        'key' => $c->contract_code.'/F'.str_pad((string) $c->content_id, 4, '0', STR_PAD_LEFT).'/V'.($i + 1),
                        'code' => $c->contract_code, 'holder_id' => (int) $c->content_creator_id, 'content_id' => (int) $c->content_id,
                        'share' => (float) $c->share_percent / 100, 'effective_from' => $c->effective_from?->toDateString(),
                        'effective_until' => $c->effective_until?->toDateString(), 'contract_reference' => $c->contract_reference,
                    ];
                });
            });

        return ['fiscal' => $fiscal, 'contracts' => $contracts];
    }

    /**
     * The report period cut where the titular's fiscal status, one of its contract shares or the
     * legal parameters change (point 1): each fiscal period shows what was in force and its own
     * subtotals, so a year with a change of status reads as distinct periods.
     *
     * @param  Collection<int, array{0: ReportingSale, 1: ReportingSaleAllocation}>  $pairs  the titular's shares in the period
     * @return array<int, array<string, mixed>>
     */
    protected function fiscalPeriods(int $holderId, Carbon $from, Carbon $to, Collection $pairs): array
    {
        $cuts = collect([$from->copy()->startOfDay()]);
        $addCut = function ($start, $until) use (&$cuts, $from, $to): void {
            if ($start !== null && ($d = Carbon::parse($start)->startOfDay())->gt($from) && $d->lte($to)) {
                $cuts->push($d);
            }
            if ($until !== null && ($d = Carbon::parse($until)->addDay()->startOfDay())->gt($from) && $d->lte($to)) {
                $cuts->push($d);
            }
        };
        CreatorFiscalProfile::query()->where('content_creator_id', $holderId)->where('status', 'active')->get()->each(fn ($p) => $addCut($p->effective_from, $p->effective_until));
        CreatorContractVersion::query()->where('content_creator_id', $holderId)->where('status', 'active')->get()->each(fn ($c) => $addCut($c->effective_from, $c->effective_until));
        ReportingSettingsVersion::query()->where('is_active', true)->get()->each(fn ($v) => $addCut($v->effective_from, $v->effective_until));
        $cuts = $cuts->unique(fn (Carbon $d) => $d->toDateString())->sortBy(fn (Carbon $d) => $d->timestamp)->values();
        $dec = fn (mixed $v): BigDecimal => HolderRemunerationCalculator::dec($v);
        $sum = fn (Collection $rows, callable $value): float => (float) HolderRemunerationCalculator::money($rows->reduce(fn (BigDecimal $c, array $p) => $c->plus($dec($value($p))), BigDecimal::zero()));

        return $cuts->map(function (Carbon $start, int $i) use ($cuts, $to, $holderId, $pairs, $sum): array {
            $end = isset($cuts[$i + 1]) ? $cuts[$i + 1]->copy()->subDay()->endOfDay() : $to->copy();
            $fiscal = $this->fiscalProfileFor($holderId, $start);
            $settings = $this->settingsFor($start);
            $shares = CreatorContractVersion::query()->with('content:id,original_title')->where('content_creator_id', $holderId)->where('status', 'active')
                ->whereDate('effective_from', '<=', $start)->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $start))
                ->orderBy('content_id')->get()->map(fn (CreatorContractVersion $c) => [
                    'contract_code' => $c->contract_code, 'content_id' => $c->content_id, 'film' => $c->content?->original_title, 'share' => (float) $c->share_percent / 100,
                ])->values();
            $in = $pairs->filter(fn (array $p) => $p[0]->purchased_at !== null && $p[0]->purchased_at->between($start, $end));
            $valid = $in->filter(fn (array $p) => $p[1]->validation_status === HolderRemunerationCalculator::OK);

            return [
                'from' => $start->toDateString(), 'to' => $end->toDateString(),
                'person_type' => $fiscal?->person_type, 'tax_residency' => $fiscal?->tax_residency, 'vat_status' => $fiscal?->vat_status,
                'invoice_vat_rate' => $fiscal?->vat_status === FiscalStatus::PAYER ? (float) $fiscal->vat_rate / 100 : 0.0,
                'withholding_rate' => $fiscal?->withholding_enabled ? (float) $fiscal->withholding_rate / 100 : 0.0,
                'domestic_vat_rate' => (float) ($settings?->domestic_vat_rate ?? 20) / 100,
                'shares' => $shares,
                'purchases' => $in->count(),
                'monetary_net' => $sum($in, fn (array $p) => $p[0]->monetary_net_amount),
                'distribution_base' => $sum($valid, fn (array $p) => $p[1]->distribution_base_amount),
                'remuneration' => $sum($valid, fn (array $p) => $p[1]->gross_share_amount),
                'invoice_vat' => $sum($valid, fn (array $p) => $p[1]->vat_amount),
                'withholding' => $sum($valid, fn (array $p) => $p[1]->withholding_amount),
                'net' => $sum($valid, fn (array $p) => $p[1]->net_payable_amount),
                'platform_contract_share' => $sum($valid, fn (array $p) => $p[1]->aggregator_share_amount),
            ];
        })->values()->all();
    }

    public function settingsFor(CarbonInterface $at): ?ReportingSettingsVersion
    {
        return ReportingSettingsVersion::query()->where('is_active', true)
            ->where('effective_from', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhere('effective_until', '>=', $at))
            ->latest('effective_from')->first();
    }

    protected function contractsFor(int $contentId, CarbonInterface $at, ?string $countryCode): Collection
    {
        return CreatorContractVersion::query()->with('creator')->where('content_id', $contentId)->where('status', 'active')
            ->whereDate('effective_from', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $at))
            ->get()->filter(function (CreatorContractVersion $contract) use ($countryCode): bool {
                $territories = collect($contract->territories)->map(fn ($value) => strtoupper((string) $value))->filter();

                return $territories->isEmpty() || ($countryCode !== null && $territories->contains(strtoupper($countryCode)));
            })->values();
    }

    protected function fiscalProfileFor(int $creatorId, CarbonInterface $at): ?CreatorFiscalProfile
    {
        return CreatorFiscalProfile::query()->where('content_creator_id', $creatorId)->where('status', 'active')
            ->whereDate('effective_from', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $at))
            ->latest('effective_from')->first();
    }

    protected function filteredSalesQuery(User $user, array $filters): Builder
    {
        $query = ReportingSale::query();
        $this->contentScope->scopeContentQuery($user, $query, 'reporting_sales.content_id');
        $query->when(Arr::get($filters, 'from'), fn (Builder $q, $date) => $q->where('purchased_at', '>=', Carbon::parse($date)->startOfDay()))
            ->when(Arr::get($filters, 'to'), fn (Builder $q, $date) => $q->where('purchased_at', '<=', Carbon::parse($date)->endOfDay()))
            ->when(Arr::get($filters, 'content_id'), fn (Builder $q, $id) => $q->where('content_id', (int) $id))
            ->when(Arr::get($filters, 'country_code'), fn (Builder $q, $code) => $q->where('country_code', strtoupper((string) $code)))
            ->when(Arr::get($filters, 'market'), fn (Builder $q, $market) => $market !== 'all' ? $q->where('market', $market) : $q)
            ->when(Arr::get($filters, 'quality'), fn (Builder $q, $quality) => $q->where('quality', $quality));

        return $query;
    }

    public function visibleCreatorIds(User $user): ?array
    {
        if (! $this->contentScope->isScoped($user)) {
            return null;
        }

        return $user->relationLoaded('roles') || $user->exists
            ? ContentCreator::query()->where('user_id', $user->id)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
    }

    protected function summary(Collection $sales, bool $holderView): array
    {
        $allocationSum = fn (string $field): float => (float) $sales->sum(fn (ReportingSale $s) => $s->allocations->sum($field));

        return [
            'purchases' => $sales->where('gross_amount', '>', 0)->count(),
            'gross_amount' => $this->money($sales->sum('gross_amount')),
            'vat_amount' => $this->money($sales->sum('vat_amount')),
            'net_ex_vat_amount' => $this->money($sales->sum('net_ex_vat_amount')),
            'holder_gross_amount' => $this->money($allocationSum('gross_share_amount')),
            'withholding_amount' => $this->money($allocationSum('withholding_amount')),
            'holder_net_amount' => $this->money($allocationSum('net_payable_amount')),
            'platform_share_amount' => $this->money($holderView ? 0 : $sales->sum('platform_share_amount')),
            'refund_amount' => $this->money($sales->sum('refund_amount')),
            'domestic_amount' => $this->money($sales->where('market', 'domestic')->sum('gross_amount')),
            'export_amount' => $this->money($sales->where('market', 'export')->sum('gross_amount')),
            'needs_review' => $sales->where('calculation_status', '!=', 'calculated')->count(),
            'currency' => $sales->first()?->currency ?? 'MDL',
        ];
    }

    protected function dimension(Collection $sales, callable $key): Collection
    {
        return $sales->groupBy($key)->map(fn (Collection $rows, string $label) => [
            'label' => $label,
            'purchases' => $rows->where('gross_amount', '>', 0)->count(),
            'amount' => $this->money($rows->sum('gross_amount')),
        ])->sortByDesc('amount')->values();
    }

    protected function saleData(ReportingSale $sale): array
    {
        return [
            'id' => $sale->uuid, 'purchased_at' => $sale->purchased_at?->toIso8601String(), 'content_id' => $sale->content_id,
            'film' => $sale->content_title, 'country_code' => $sale->country_code, 'market' => $sale->market,
            'offer' => $sale->offer_name, 'quality' => $sale->quality, 'rental_days' => $sale->rental_days,
            'gross_amount' => $sale->gross_amount, 'vat_amount' => $sale->vat_amount, 'net_ex_vat_amount' => $sale->net_ex_vat_amount,
            'platform_share_amount' => $sale->platform_share_amount, 'payment_method' => $sale->payment_method,
            'sales_channel' => $sale->sales_channel, 'currency' => $sale->currency, 'calculation_status' => $sale->calculation_status,
            'allocations' => $sale->allocations->map(fn ($a) => [
                'holder' => $a->holder_name, 'share_percent' => $a->share_percent, 'person_type' => $a->person_type,
                'is_vat_registered' => $a->is_vat_registered, 'gross_share_amount' => $a->gross_share_amount,
                'withholding_amount' => $a->withholding_amount, 'net_payable_amount' => $a->net_payable_amount,
            ])->values(),
        ];
    }

    protected function exportRow(ReportingSale $sale, mixed $allocation, bool $includeSaleAmounts = true): array
    {
        return [
            'data' => $sale->purchased_at?->format('Y-m-d H:i:s'), 'id_tranzactie' => $sale->uuid, 'film' => $sale->content_title,
            'titular' => $allocation?->holder_name, 'tara' => $sale->country_code, 'piata' => strtoupper($sale->market),
            'oferta' => $sale->offer_name, 'calitate' => $sale->quality, 'durata_zile' => $sale->rental_days,
            'suma_achitata' => $includeSaleAmounts ? $sale->gross_amount : 0, 'tva_vanzare' => $includeSaleAmounts ? $sale->vat_amount : 0,
            'suma_fara_tva' => $includeSaleAmounts ? $sale->net_ex_vat_amount : 0,
            'cota_609_film' => $includeSaleAmounts ? $sale->platform_share_amount : 0, 'cota_titular' => $allocation?->gross_share_amount ?? 0,
            'tip_persoana' => $allocation?->person_type, 'statut_tva' => $allocation ? ($allocation->is_vat_registered ? 'TVA' : 'NTVA') : null,
            'retinere_la_sursa' => $allocation?->withholding_amount ?? 0, 'net_titular' => $allocation?->net_payable_amount ?? 0,
            'procesator_plata' => $sale->payment_processor, 'metoda_plata' => $sale->payment_method,
            'refund' => $includeSaleAmounts ? $sale->refund_amount : 0, 'status_calcul' => $sale->calculation_status, 'versiune_calcul' => $sale->calculation_version,
        ];
    }

    /**
     * What the delivery classification rests on (spec §16.16): the spectator's declaration at
     * purchase, the billing country and, when recorded, the country of the purchase IP.
     *
     * @return array<string, mixed>
     */
    protected function deliveryEvidence(ContentEntitlement $entitlement, ?string $countryCode): array
    {
        return array_filter([
            'declared_location' => $entitlement->access_location,
            'billing_country' => $entitlement->user?->defaultBillingAddress?->country_code ? strtoupper((string) $entitlement->user->defaultBillingAddress->country_code) : null,
            'ip_country' => Arr::get($entitlement->meta ?? [], 'ip_country'),
            'resolved_country' => $countryCode,
        ], fn ($value) => $value !== null);
    }

    protected function resolveCountryCode(ContentEntitlement $entitlement): ?string
    {
        if ($entitlement->access_location === ContentEntitlement::ACCESS_LOCATION_MOLDOVA) {
            return 'MD';
        }
        $billingCountry = $entitlement->user?->defaultBillingAddress?->country_code;
        if ($billingCountry) {
            return strtoupper((string) $billingCountry);
        }
        if ($entitlement->access_location === ContentEntitlement::ACCESS_LOCATION_OUTSIDE_MOLDOVA) {
            return 'XX';
        }

        return null;
    }

    protected function money(float $value): float
    {
        return round($value, 2, PHP_ROUND_HALF_UP);
    }

    public function createContractVersion(array $payload, ?int $createdBy): CreatorContractVersion
    {
        $from = Carbon::parse($payload['effective_from'])->startOfDay();
        $until = isset($payload['effective_until']) ? Carbon::parse($payload['effective_until'])->endOfDay() : null;

        return DB::transaction(function () use ($payload, $createdBy, $from, $until) {
            $sameHolder = CreatorContractVersion::query()
                ->where('content_id', $payload['content_id'])
                ->where('content_creator_id', $payload['content_creator_id'])
                ->where('status', 'active')
                ->whereDate('effective_from', '<=', $until ?? Carbon::create(9999, 12, 31))
                ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
                ->lockForUpdate()->get();

            foreach ($sameHolder as $current) {
                if (Carbon::parse($current->effective_from)->startOfDay()->gte($from)) {
                    throw ValidationException::withMessages(['effective_from' => ['Data trebuie să fie după începutul versiunii contractuale existente.']]);
                }
                $current->update(['effective_until' => $from->copy()->subDay()->endOfDay()]);
            }

            $overlappingShare = CreatorContractVersion::query()->where('content_id', $payload['content_id'])->where('status', 'active')
                ->whereDate('effective_from', '<=', $until ?? Carbon::create(9999, 12, 31))
                ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
                ->lockForUpdate()->sum('share_percent');
            if ((float) $overlappingShare + (float) $payload['share_percent'] > 100.0001) {
                throw ValidationException::withMessages(['share_percent' => ['Cotele contractelor active suprapuse pentru acest film depășesc 100%.']]);
            }

            return CreatorContractVersion::query()->create([
                ...$payload, 'territories' => collect($payload['territories'] ?? [])->map(fn ($code) => strtoupper($code))->unique()->values()->all(),
                'contract_code' => $this->contractCodeFor($payload),
                'status' => 'active', 'created_by' => $createdBy,
            ]);
        });
    }

    /**
     * A contract code given explicitly (one signed contract covering several films) must belong to
     * the titular: T0001-C001. Without one, the model gives the next code or the existing one.
     */
    protected function contractCodeFor(array $payload): ?string
    {
        $given = strtoupper(trim((string) ($payload['contract_code'] ?? '')));
        if ($given === '') {
            return null;
        }
        $holder = ContentCreator::query()->findOrFail((int) $payload['content_creator_id']);
        $prefix = ($holder->code ?: sprintf('T%04d', $holder->id)).'-C';
        if (! preg_match('/^'.preg_quote($prefix, '/').'\\d{3,}$/', $given)) {
            throw ValidationException::withMessages(['contract_code' => ["Codul contractului trebuie să fie de forma {$prefix}001."]]);
        }

        return $given;
    }

    public function createFiscalProfile(array $payload, ?int $createdBy): CreatorFiscalProfile
    {
        $from = Carbon::parse($payload['effective_from'])->startOfDay();
        $until = isset($payload['effective_until']) ? Carbon::parse($payload['effective_until'])->endOfDay() : null;

        $payload = FiscalStatus::normalise($payload);

        return DB::transaction(function () use ($payload, $createdBy, $from, $until) {
            $overlapping = CreatorFiscalProfile::query()->where('content_creator_id', $payload['content_creator_id'])->where('status', 'active')
                ->whereDate('effective_from', '<=', $until ?? Carbon::create(9999, 12, 31))
                ->where(fn (Builder $q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
                ->lockForUpdate()->get();
            foreach ($overlapping as $current) {
                if (Carbon::parse($current->effective_from)->startOfDay()->gte($from)) {
                    throw ValidationException::withMessages(['effective_from' => ['Data trebuie să fie după începutul profilului fiscal existent.']]);
                }
                $current->update(['effective_until' => $from->copy()->subDay()->endOfDay()]);
            }

            $profile = CreatorFiscalProfile::query()->create([
                ...$payload, 'tax_residency' => strtoupper($payload['tax_residency']), 'payment_currency' => strtoupper($payload['payment_currency']),
                'withholding_rate' => $payload['withholding_enabled'] ? $payload['withholding_rate'] : 0,
                'status' => 'active', 'created_by' => $createdBy,
            ]);

            // The titular is the single source of these fields: a profile in force from today
            // (entered here in reporting) is written back to it.
            if ($this->isCurrentlyActive($profile)) {
                ContentCreator::query()->whereKey($profile->content_creator_id)->update([
                    'person_type' => $profile->person_type,
                    'tax_residency' => $profile->tax_residency,
                    'vat_status' => $profile->vat_status,
                    'is_vat_payer' => $profile->vat_status === FiscalStatus::PAYER,
                    'vat_deductible' => $profile->vat_deductible,
                    'invoice_vat_rate' => $profile->vat_status === FiscalStatus::PAYER ? $profile->vat_rate : null,
                    'idno' => $profile->tax_identifier,
                    'iban' => $profile->iban,
                ]);
            }

            return $profile;
        });
    }

    /**
     * One-shot setup for a titular: links (or invites) a login user, grants it the access it
     * needs to see its own reporting, and creates the contract + fiscal profile versions.
     * Fixes the previous multi-screen flow where those pieces were easy to leave out of sync
     * with each other, which is what made a titular's numbers look wrong or come out at zero.
     */
    public function onboardHolder(array $payload, User $actor): ContentCreator
    {
        return DB::transaction(function () use ($payload, $actor): ContentCreator {
            $user = isset($payload['user_id']) ? User::query()->findOrFail($payload['user_id']) : null;

            $creator = isset($payload['content_creator_id'])
                ? ContentCreator::query()->findOrFail($payload['content_creator_id'])
                : new ContentCreator;

            $creator->fill([
                'name' => $payload['name'],
                'email' => $payload['email'] ?? $user?->email ?? ($payload['invite_email'] ?? $creator->email),
                'company_name' => $payload['company_name'] ?? $creator->company_name,
                'is_active' => true,
            ]);
            if ($user !== null) {
                $creator->user_id = $user->id;
            }
            $creator->save();

            // One titular per title: these titles move to this holder.
            $creator->assignTitles($payload['content_ids']);

            if ($user !== null) {
                $this->ensureHolderAccess($user);
            } elseif (! empty($payload['invite_email'])) {
                $this->sendHolderInvite($payload['invite_email'], $payload['invite_name'] ?? $payload['name'], $payload['content_ids'], $actor);
            }

            // One signed contract for every title chosen here: they share its code.
            $contractCode = $payload['contract']['contract_code'] ?? null;
            foreach ($payload['content_ids'] as $contentId) {
                $contractCode = $this->createContractVersion([
                    'contract_code' => $contractCode,
                    'content_creator_id' => $creator->id,
                    'content_id' => (int) $contentId,
                    'share_percent' => $payload['contract']['share_percent'],
                    'territories' => $payload['contract']['territories'] ?? [],
                    'effective_from' => $payload['contract']['effective_from'],
                    'effective_until' => $payload['contract']['effective_until'] ?? null,
                    'contract_reference' => $payload['contract']['contract_reference'] ?? null,
                    'notes' => $payload['contract']['notes'] ?? null,
                    'exploitation_models' => $payload['contract']['exploitation_models'] ?? null,
                ], $actor->id)->contract_code;
            }

            $this->createFiscalProfile([
                'content_creator_id' => $creator->id,
                ...$payload['fiscal'],
            ], $actor->id);

            return $creator->fresh(['user', 'contents', 'contractVersions', 'fiscalProfiles']);
        });
    }

    /**
     * Grants the Producer role (scoped admin access + financial visibility) without touching
     * any role the user already has — merges, never overwrites, existing role assignments.
     */
    protected function ensureHolderAccess(User $user): void
    {
        $user->loadMissing('roles.permissions');
        if ($user->hasAdminPanelAccess() && $user->hasPermission('content.scope_assigned') && $user->hasPermission('content.view_financials')) {
            return;
        }

        $producerRoleId = Role::query()->where('name', 'Producer')->value('id');
        if ($producerRoleId === null) {
            return;
        }

        $currentRoleIds = $user->roles->pluck('id')->all();
        if (! in_array($producerRoleId, $currentRoleIds, true)) {
            $user->syncRoleIds([...$currentRoleIds, $producerRoleId]);
        }
    }

    /**
     * Invites a not-yet-existing titular with the Producer role and the selected films
     * pre-assigned. InvitationController::accept links the ContentCreator back to the new
     * user by matching this email once they accept.
     */
    protected function sendHolderInvite(string $email, ?string $name, array $contentIds, User $actor): void
    {
        $producerRoleId = Role::query()->where('name', 'Producer')->value('id');
        if ($producerRoleId === null) {
            return;
        }

        $plainTextToken = Str::random(64);
        $invitation = Invitation::query()->create([
            'email' => strtolower($email),
            'name' => $name,
            'token_hash' => hash('sha256', $plainTextToken),
            'role_ids' => [$producerRoleId],
            'assigned_content_ids' => collect($contentIds)->map(fn ($id) => (int) $id)->unique()->values()->all(),
            'status' => 'pending',
            'invited_by' => $actor->id,
            'expires_at' => now()->addHours(72),
        ]);

        $acceptUrl = rtrim((string) config('services.frontend.admin_url'), '/').'/accept-invite?token='.$plainTextToken;

        Mail::to($invitation->email)->send(new UserInvitationMail(
            appName: config('app.name'),
            inviteeName: $invitation->name,
            inviterName: $actor->name,
            acceptUrl: $acceptUrl,
            expiresAt: $invitation->expires_at,
            roleNames: ['Producer'],
        ));
    }

    /**
     * Setup issues for a titular card in the admin UI, so a broken link between the user's
     * access, the creator record and its contract/fiscal versions is visible immediately
     * instead of silently producing zeroed-out or missing numbers.
     *
     * @return list<string>
     */
    public function diagnostics(ContentCreator $creator): array
    {
        $issues = [];

        if (! $creator->is_active) {
            $issues[] = 'creator_inactive';
        }

        if ($creator->user_id === null) {
            $issues[] = $creator->email && Invitation::query()->where('email', strtolower($creator->email))->where('status', 'pending')->exists()
                ? 'pending_invitation'
                : 'no_user';
        } else {
            $user = $creator->relationLoaded('user') ? $creator->user : User::find($creator->user_id);
            if ($user === null) {
                $issues[] = 'no_user';
            } else {
                $user->loadMissing('roles.permissions');
                if (! $user->hasAdminPanelAccess() || ! $user->hasPermission('content.scope_assigned') || ! $user->hasPermission('content.view_financials')) {
                    $issues[] = 'missing_role_access';
                }
            }
        }

        $contracts = $creator->relationLoaded('contractVersions') ? $creator->contractVersions : $creator->contractVersions()->get();
        if (! $contracts->contains(fn (CreatorContractVersion $c) => $this->isCurrentlyActive($c))) {
            $issues[] = 'no_active_contract';
        }

        $fiscalProfiles = $creator->relationLoaded('fiscalProfiles') ? $creator->fiscalProfiles : $creator->fiscalProfiles()->get();
        $currentFiscal = $fiscalProfiles->filter(fn (CreatorFiscalProfile $p) => $this->isCurrentlyActive($p))->sortByDesc('effective_from')->first();
        if ($currentFiscal === null) {
            $issues[] = 'no_fiscal_profile';
        } else {
            if ($currentFiscal->vat_status === null) {
                $issues[] = 'vat_status_missing';
            } elseif ($currentFiscal->vat_status === FiscalStatus::PAYER && $currentFiscal->vat_deductible === null) {
                $issues[] = 'vat_deductible_missing';
            }
            if (! $currentFiscal->isResident()) {
                $issues[] = 'non_resident';
            }
        }

        return $issues;
    }

    protected function isCurrentlyActive(CreatorContractVersion|CreatorFiscalProfile $version): bool
    {
        if ($version->status !== 'active') {
            return false;
        }
        $today = Carbon::now()->startOfDay();
        if (Carbon::parse($version->effective_from)->gt($today)) {
            return false;
        }
        if ($version->effective_until !== null && Carbon::parse($version->effective_until)->lt($today)) {
            return false;
        }

        return true;
    }
}
