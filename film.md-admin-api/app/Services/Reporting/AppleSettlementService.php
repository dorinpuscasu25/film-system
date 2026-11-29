<?php

namespace App\Services\Reporting;

use App\Models\AppleIapTransaction;
use App\Models\AppleSettlementImport;
use App\Models\CostSettingsVersion;
use App\Models\ReportingAdjustment;
use App\Models\ReportingSale;
use App\Models\ReportingSaleFunding;
use App\Models\User;
use App\Models\WalletFundingLot;
use App\Models\WalletTransaction;
use App\Services\RightsReportingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Replaces the estimated App Store valuation with what Apple actually paid (spec §8.2: the
 * effective commission, not a fixed 30%; question Î4). Input: Apple's monthly Financial Report
 * (App Store Connect → Payments and Financial Reports, tab-separated) and the MDL that reached the
 * bank account for it. For every pack sold that month:
 *
 *   net (MDL)        = its partner share × (MDL received / total partner share)    — the money that came in
 *   conversion cost  = partner share × (official rate − effective rate), when the official rate is known
 *   store commission = credits granted − net − conversion cost                     — what Apple kept
 *
 * so V − D = the real money. The packs become "final"; their sales are recalculated (open month)
 * or regularised in the current month (closed month), and stop being "în curs de decontare".
 */
class AppleSettlementService
{
    public function __construct(protected RightsReportingService $reporting) {}

    public function import(string $content, string $month, float $receivedMdl, ?string $fileName, ?User $actor): AppleSettlementImport
    {
        $products = $this->parse($content);
        if ($products->isEmpty()) {
            throw ValidationException::withMessages(['file' => ['Fișierul nu pare un raport financiar Apple (lipsesc coloanele „Vendor Identifier” și „Extended Partner Share”).']]);
        }
        $currencies = $products->pluck('partner_currency')->unique()->values();
        if ($currencies->count() > 1) {
            throw ValidationException::withMessages(['file' => ['Raportul are mai multe monede de plată ('.$currencies->implode(', ').'); importă câte un raport pe monedă.']]);
        }
        $partnerTotal = round((float) $products->sum('partner_share'), 4);
        if ($partnerTotal <= 0 || $receivedMdl <= 0) {
            throw ValidationException::withMessages(['received_mdl' => ['Suma primită și partea Apple trebuie să fie pozitive.']]);
        }
        $rate = $receivedMdl / $partnerTotal;
        $officialRate = $currencies->first() === 'USD' ? $this->usdRate(Carbon::createFromFormat('Y-m-d', $month.'-01')->endOfMonth()) : null;
        [$start, $end] = HolderSettlementService::monthBounds($month);

        return DB::transaction(function () use ($products, $partnerTotal, $receivedMdl, $rate, $officialRate, $start, $end, $month, $fileName, $actor, $currencies): AppleSettlementImport {
            $import = AppleSettlementImport::query()->create([
                'month' => $month, 'file_name' => $fileName, 'partner_currency' => $currencies->first(), 'partner_share_total' => $partnerTotal,
                'received_mdl' => $receivedMdl, 'effective_rate' => round($rate, 6), 'products' => $products->values()->all(), 'created_by' => $actor?->id,
            ]);

            $lots = collect();
            foreach ($products as $product) {
                if ($product['units'] <= 0) {
                    continue;
                }
                $shareUnit = $product['partner_share'] / $product['units'];
                $netUnit = round($shareUnit * $rate, 4);
                $fxUnit = $officialRate !== null ? max(0, round($shareUnit * ($officialRate - $rate), 4)) : 0.0;
                $transactionIds = AppleIapTransaction::query()->where('product_id', $product['product_id'])
                    ->whereBetween('credited_at', [$start, $end])->pluck('id');
                WalletFundingLot::query()->where('source', WalletFundingLot::SOURCE_APPLE)
                    ->where('source_type', (new AppleIapTransaction)->getMorphClass())->whereIn('source_id', $transactionIds)
                    ->get()->each(function (WalletFundingLot $lot) use ($netUnit, $fxUnit, $import, $lots): void {
                        $credits = (float) $lot->amount;
                        $lot->forceFill([
                            'gross_value' => $credits,
                            'commission_value' => round(max(0, $credits - $netUnit - $fxUnit), 4),
                            'fx_cost_value' => $fxUnit,
                            'net_value' => $netUnit,
                            'valuation_status' => WalletFundingLot::VALUATION_FINAL,
                            'valuation_meta' => [...($lot->valuation_meta ?? []), 'rule' => 'Apple financial report: net = partner share × MDL received / total partner share', 'settlement_import_id' => $import->id],
                        ])->save();
                        $lots->push($lot->id);
                    });
            }

            $saleIds = ReportingSaleFunding::query()->whereIn('lot_id', $lots)->distinct()->pluck('reporting_sale_id');
            $revalued = 0;
            $regularised = 0;
            ReportingSale::query()->whereIn('id', $saleIds)->orderBy('id')->get()->each(function (ReportingSale $sale) use (&$revalued, &$regularised, $import, $actor): void {
                $this->revalue($sale, $import, $actor) ? $regularised++ : $revalued++;
            });

            $import->forceFill(['matched_lots' => $lots->count(), 'revalued_sales' => $revalued, 'regularised_sales' => $regularised])->save();

            return $import;
        });
    }

    /** @return bool true when the sale was in a closed month and got a regularisation */
    protected function revalue(ReportingSale $sale, AppleSettlementImport $import, ?User $actor): bool
    {
        $transaction = $sale->wallet_transaction_id ? WalletTransaction::query()->find($sale->wallet_transaction_id) : null;
        $refresh = fn (ReportingSale $target) => $this->reporting->recordFundings($target, $transaction, Carbon::parse($target->purchased_at));

        if (! $this->reporting->isFrozen($sale)) {
            $refresh($sale);
            $this->reporting->recalculate($sale);

            return false;
        }

        $this->reporting->regularise($sale, ReportingAdjustment::KIND_APPLE_SETTLEMENT, $refresh,
            "Decontare Apple {$import->month}: comision efectiv în locul celui estimat", $actor?->id, ['apple_settlement_import_id' => $import->id]);
        // The closed figures stay; only the money is no longer pending from Apple.
        $sale->forceFill(['settlement_status' => 'settled'])->save();
        $sale->allocations()->update(['available_amount' => DB::raw('net_payable_amount'), 'pending_settlement_amount' => 0]);

        return true;
    }

    /**
     * Product totals from an Apple Financial Report: units (returns negative), partner share
     * ("Extended Partner Share") and its currency, customer price and currency.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function parse(string $content): Collection
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($content)) ?: [];
        $header = null;
        $rows = collect();
        foreach ($lines as $line) {
            $cells = str_getcsv($line, "\t");
            if ($header === null) {
                if (in_array('Vendor Identifier', $cells, true) && in_array('Extended Partner Share', $cells, true)) {
                    $header = array_flip($cells);
                }

                continue;
            }
            if (count($cells) < count($header) || str_starts_with($line, 'Total') || trim($line) === '') {
                continue;
            }
            $get = fn (string $name) => $cells[$header[$name] ?? -1] ?? null;
            // A return counts against the sales, whether Apple signs its amounts or not.
            $return = strtoupper((string) $get('Sales or Return')) === 'R';
            $quantity = (float) $get('Quantity');
            $share = (float) $get('Extended Partner Share');
            $rows->push([
                'product_id' => (string) $get('Vendor Identifier'),
                'units' => $return ? -abs($quantity) : $quantity,
                'partner_share' => $return ? -abs($share) : $share,
                'partner_currency' => strtoupper((string) $get('Partner Share Currency')),
                'customer_price' => (float) $get('Customer Price'),
                'customer_currency' => strtoupper((string) $get('Customer Currency')),
                'country' => strtoupper((string) $get('Country Of Sale')),
            ]);
        }

        return $rows->groupBy('product_id')->map(fn (Collection $items, string $productId) => [
            'product_id' => $productId,
            'units' => (float) $items->sum('units'),
            'partner_share' => round((float) $items->sum('partner_share'), 4),
            'partner_currency' => $items->first()['partner_currency'],
            'countries' => $items->pluck('country')->filter()->unique()->values()->all(),
        ])->values();
    }

    protected function usdRate(Carbon $at): ?float
    {
        $rate = CostSettingsVersion::query()->where('is_active', true)->where('effective_from', '<=', $at)->latest('effective_from')->value('usd_to_mdl_rate');

        return $rate !== null && (float) $rate > 0 ? (float) $rate : null;
    }
}
