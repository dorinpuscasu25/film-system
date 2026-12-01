<?php

namespace App\Services\Reporting;

use App\Models\ContentCreator;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\HolderPayout;
use App\Models\ReportingAdjustment;
use App\Models\ReportingPeriod;
use App\Models\ReportingSaleAllocation;
use App\Models\ReportingSettingsVersion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The settlement of each titular for a month (spec §14.5, art. 6.29 and 6.34), as in the
 * "Titulari" sheet of the holder report Excel:
 *
 *   Sold precedent   = net due from earlier months (sales + regularisations) − payouts made before the month
 *   Total acumulat   = sold precedent + net of the month − payouts made in the month
 *   Exigibil         = total acumulat − amounts still pending from intermediaries (App Store)
 *   Disponibil       = exigibil, if it reaches the payout threshold (or the contract ended), else 0
 *   Plătit pentru lună = payouts recorded for this month and actually executed after its end (by the 20th)
 *   Rest de plată    = disponibil − plătit pentru lună (never below 0)
 *   Sold reportat    = total acumulat − plătit pentru lună: what is really carried, updated with the
 *                      payouts actually executed — not with the amount that is only available. Until the
 *                      payout is made the whole total stays carried; "sold după plata disponibilului"
 *                      (total − disponibil) is given apart as a projection.
 *
 * A titular with sales that are not validated (fiscal data missing) is paid nothing until fixed.
 */
class HolderSettlementService
{
    public const DEFAULT_MIN_PAYOUT = 1000.0;

    /** @return array{0: Carbon, 1: Carbon} */
    public static function monthBounds(string $month): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();

        return [$start, $start->copy()->endOfMonth()];
    }

    /**
     * @param  array<int, int>|null  $holderIds  null = every titular
     * @return Collection<int, array<string, mixed>>
     */
    public function statements(string $month, ?array $holderIds = null): Collection
    {
        $holders = ContentCreator::query()
            ->when($holderIds !== null, fn ($query) => $query->whereIn('id', $holderIds))
            ->orderBy('name')
            ->get();

        return $holders->map(fn (ContentCreator $holder) => $this->statement($holder, $month))->values();
    }

    /** @return array<string, mixed> */
    public function statement(ContentCreator $holder, string $month): array
    {
        [$start, $end] = self::monthBounds($month);
        $money = fn (BigDecimal $value): float => (float) HolderRemunerationCalculator::money($value);
        $sum = fn (iterable $values): BigDecimal => collect($values)->reduce(
            fn (BigDecimal $carry, mixed $value) => $carry->plus(HolderRemunerationCalculator::dec($value)),
            BigDecimal::zero(),
        );

        $allocations = ReportingSaleAllocation::query()
            ->join('reporting_sales', 'reporting_sales.id', '=', 'reporting_sale_allocations.reporting_sale_id')
            ->where('reporting_sale_allocations.content_creator_id', $holder->id)
            ->where('reporting_sales.purchased_at', '<=', $end)
            ->get([
                'reporting_sale_allocations.net_payable_amount', 'reporting_sale_allocations.pending_settlement_amount',
                'reporting_sale_allocations.validation_status', 'reporting_sales.purchased_at', 'reporting_sales.settlement_status',
                'reporting_sales.calculation_status',
            ]);
        $before = $allocations->filter(fn ($row) => Carbon::parse($row->purchased_at)->lt($start));
        $current = $allocations->filter(fn ($row) => Carbon::parse($row->purchased_at)->gte($start));

        $adjustments = ReportingAdjustment::query()->where('content_creator_id', $holder->id)->where('month', '<=', $month)->get();
        $payouts = HolderPayout::query()->where('content_creator_id', $holder->id)->whereDate('paid_at', '<=', $end->toDateString())->orderBy('paid_at')->get();
        $payoutsBefore = $payouts->filter(fn (HolderPayout $p) => Carbon::parse($p->paid_at)->lt($start));
        $payoutsInMonth = $payouts->filter(fn (HolderPayout $p) => Carbon::parse($p->paid_at)->gte($start));

        $previous = $sum($before->pluck('net_payable_amount'))
            ->plus($sum($adjustments->where('month', '<', $month)->pluck('net_amount')))
            ->minus($sum($payoutsBefore->pluck('amount')));
        $currentNet = $sum($current->pluck('net_payable_amount'))->plus($sum($adjustments->where('month', $month)->pluck('net_amount')));
        $paidInMonth = $sum($payoutsInMonth->pluck('amount'));
        $total = $previous->plus($currentNet)->minus($paidInMonth);
        $pending = $sum($allocations->where('settlement_status', 'pending')->pluck('pending_settlement_amount'));
        $exigible = $total->minus($pending);

        $unvalidated = $allocations->filter(fn ($row) => $row->validation_status !== HolderRemunerationCalculator::OK || $row->calculation_status !== 'calculated')->count();
        $threshold = $this->thresholdFor($holder, $end);
        $terminated = $this->contractEnded($holder, $end);
        $available = $unvalidated === 0 && ($terminated || $exigible->isGreaterThanOrEqualTo(HolderRemunerationCalculator::dec($threshold)))
            ? BigDecimal::max($exigible, BigDecimal::zero())
            : BigDecimal::zero();
        // Payouts that settle this report month (often made in the next month, by the 20th). Those
        // paid inside the month are already in "plăți efectuate"; the later ones lower the carried balance.
        $monthPayouts = HolderPayout::query()->where('content_creator_id', $holder->id)->where('month', $month)->orderBy('paid_at')->get();
        $monthPayout = $monthPayouts->last();
        $paidAfter = $sum($monthPayouts->filter(fn (HolderPayout $p) => $p->paid_at !== null && Carbon::parse($p->paid_at)->gt($end))->pluck('amount'));
        $carried = $total->minus($paidAfter);
        $toPay = BigDecimal::max($available->minus($paidAfter), BigDecimal::zero());

        return [
            'holder' => ['id' => $holder->id, 'code' => $holder->code, 'name' => $holder->name],
            'month' => $month,
            'previous_balance' => $money($previous),
            'current_net' => $money($currentNet),
            'current_adjustments' => $money($sum($adjustments->where('month', $month)->pluck('net_amount'))),
            'paid_in_month' => $money($paidInMonth),
            'total' => $money($total),
            'pending_settlement' => $money($pending),
            'exigible' => $money($exigible),
            'min_payout' => $threshold,
            'contract_ended' => $terminated,
            'unvalidated_sales' => $unvalidated,
            'available' => $money($available),
            'paid_for_month' => $money($paidAfter),
            'remaining_to_pay' => $money($toPay),
            'carried_over' => $money($carried),
            'carried_over_after_payment' => $money($total->minus($available)),
            'below_minimum' => $unvalidated === 0 && ! $terminated && $exigible->isPositive() && $available->isZero(),
            'payouts' => $monthPayouts->map(fn (HolderPayout $p) => [
                'id' => $p->id, 'amount' => $p->amount, 'paid_at' => $p->paid_at?->toDateString(), 'reference' => $p->reference,
                'fiscal_document_received' => $p->fiscal_document_received, 'fiscal_document_reference' => $p->fiscal_document_reference,
            ])->values(),
            'fiscal_document_received' => (bool) $monthPayout?->fiscal_document_received,
        ];
    }

    /**
     * What may still be paid to a titular for a month: everything due up to the end of the month
     * (sales and regularisations), minus what the stores have not settled yet, minus every payout
     * already recorded (for any month). A payout above it would pay a sum twice or pay money that
     * has not come in yet.
     */
    public function payableBalance(ContentCreator $holder, string $month): float
    {
        [, $end] = self::monthBounds($month);
        $sum = fn (iterable $values): BigDecimal => collect($values)->reduce(
            fn (BigDecimal $carry, mixed $value) => $carry->plus(HolderRemunerationCalculator::dec($value)),
            BigDecimal::zero(),
        );
        $allocations = ReportingSaleAllocation::query()
            ->join('reporting_sales', 'reporting_sales.id', '=', 'reporting_sale_allocations.reporting_sale_id')
            ->where('reporting_sale_allocations.content_creator_id', $holder->id)
            ->where('reporting_sales.purchased_at', '<=', $end)
            ->get(['reporting_sale_allocations.net_payable_amount', 'reporting_sale_allocations.pending_settlement_amount', 'reporting_sales.settlement_status']);
        $due = $sum($allocations->pluck('net_payable_amount'))
            ->plus($sum(ReportingAdjustment::query()->where('content_creator_id', $holder->id)->where('month', '<=', $month)->pluck('net_amount')))
            ->minus($sum($allocations->where('settlement_status', 'pending')->pluck('pending_settlement_amount')))
            ->minus($sum(HolderPayout::query()->where('content_creator_id', $holder->id)->pluck('amount')));

        return (float) HolderRemunerationCalculator::money(BigDecimal::max($due, BigDecimal::zero()));
    }

    public function thresholdFor(ContentCreator $holder, Carbon $at): float
    {
        $profile = CreatorFiscalProfile::query()->where('content_creator_id', $holder->id)->where('status', 'active')
            ->whereDate('effective_from', '<=', $at)->where(fn ($q) => $q->whereNull('effective_until')->orWhereDate('effective_until', '>=', $at))
            ->latest('effective_from')->first();
        if ($profile?->min_payout_amount !== null) {
            return (float) $profile->min_payout_amount;
        }
        $settings = ReportingSettingsVersion::query()->where('is_active', true)->where('effective_from', '<=', $at)->latest('effective_from')->first();

        return (float) ($settings?->min_payout_amount ?? self::DEFAULT_MIN_PAYOUT);
    }

    /** All amounts due are paid regardless of the threshold once the titular has no contract in force (contract end). */
    public function contractEnded(ContentCreator $holder, Carbon $at): bool
    {
        $contracts = CreatorContractVersion::query()->where('content_creator_id', $holder->id)->get();
        if ($contracts->isEmpty()) {
            return false;
        }

        return ! $contracts->contains(fn (CreatorContractVersion $c) => $c->status === 'active'
            && Carbon::parse($c->effective_from)->lte($at)
            && ($c->effective_until === null || Carbon::parse($c->effective_until)->gte($at)));
    }

    /**
     * Closes a month: its sales are frozen and the statements are kept as they were sent.
     * Refused while a sale of the month still has no complete calculation.
     */
    public function close(string $month, ?User $actor): ReportingPeriod
    {
        [$start, $end] = self::monthBounds($month);
        if ($end->isFuture()) {
            throw ValidationException::withMessages(['month' => ['Luna nu s-a încheiat încă.']]);
        }
        $blocking = DB::table('reporting_sales')->whereBetween('purchased_at', [$start, $end])
            ->where('calculation_status', '!=', 'calculated')->count();
        if ($blocking > 0) {
            throw ValidationException::withMessages(['month' => ["{$blocking} vânzări din lună nu sunt calculate complet (date fiscale sau contract lipsă). Completează-le înainte de închidere."]]);
        }

        return DB::transaction(function () use ($month, $actor): ReportingPeriod {
            $period = ReportingPeriod::query()->lockForUpdate()->firstOrNew(['month' => $month]);
            if ($period->status === ReportingPeriod::CLOSED) {
                throw ValidationException::withMessages(['month' => ['Luna este deja închisă.']]);
            }
            $period->fill([
                'status' => ReportingPeriod::CLOSED,
                'closed_at' => now(),
                'closed_by' => $actor?->id,
                'statements' => $this->statements($month)->all(),
            ])->save();

            return $period;
        });
    }

    /** The open month a regularisation made now is reported in. */
    public static function adjustmentMonth(): string
    {
        $month = ReportingPeriod::monthOf(now());
        while (ReportingPeriod::isClosed($month)) {
            $month = Carbon::createFromFormat('Y-m-d', $month.'-01')->addMonthNoOverflow()->format('Y-m');
        }

        return $month;
    }
}
