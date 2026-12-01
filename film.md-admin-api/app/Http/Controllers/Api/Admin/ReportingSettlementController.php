<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\AppleSettlementImport;
use App\Models\ContentCreator;
use App\Models\HolderPayout;
use App\Models\ReportingAdjustment;
use App\Models\ReportingPeriod;
use App\Models\ReportingSale;
use App\Services\AuditLogService;
use App\Services\Reporting\AppleSettlementService;
use App\Services\Reporting\HolderRemunerationCalculator;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsReportingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/** Monthly settlements, closed months, payouts and the sales waiting for fiscal data (spec §14.5, §16). */
class ReportingSettlementController extends ApiController
{
    public function __construct(
        protected HolderSettlementService $settlements,
        protected RightsReportingService $reporting,
        protected AuditLogService $auditLog,
    ) {}

    /** The settlement of every titular (a titular user sees only its own). */
    public function index(Request $request): JsonResponse
    {
        $month = $request->validate(['month' => ['nullable', 'date_format:Y-m']])['month'] ?? now()->subMonthNoOverflow()->format('Y-m');
        $period = ReportingPeriod::query()->where('month', $month)->first();
        $visible = $this->reporting->visibleCreatorIds($request->user());

        // A closed month shows the statements exactly as they were at closing.
        $statements = $period?->status === ReportingPeriod::CLOSED
            ? collect($period->statements ?? [])->filter(fn (array $s) => $visible === null || in_array((int) $s['holder']['id'], $visible, true))->values()
            : $this->settlements->statements($month, $visible);

        return response()->json([
            'month' => $month,
            'period' => ['status' => $period?->status ?? ReportingPeriod::OPEN, 'closed_at' => $period?->closed_at?->toIso8601String()],
            'statements' => $statements,
            'adjustments' => ReportingAdjustment::query()->where('month', $month)
                ->when($visible !== null, fn ($q) => $q->whereIn('content_creator_id', $visible))
                ->orderBy('id')->get(),
        ]);
    }

    public function periods(): JsonResponse
    {
        return response()->json(['items' => ReportingPeriod::query()->orderByDesc('month')->get(['id', 'month', 'status', 'closed_at', 'closed_by'])]);
    }

    public function close(Request $request, string $month): JsonResponse
    {
        validator(['month' => $month], ['month' => ['required', 'date_format:Y-m']])->validate();
        // Pick up any purchase not captured yet, so the month is closed complete.
        $this->reporting->syncAll();
        $period = $this->settlements->close($month, $request->user());
        $this->auditLog->record('reporting.period.closed', 'reporting_period', $period->id, ['month' => $month], $request->user(), $request);

        return response()->json(['period' => $period->only(['id', 'month', 'status', 'closed_at'])]);
    }

    public function storePayout(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'content_creator_id' => ['required', 'integer', 'exists:content_creators,id'],
            'month' => ['required', 'date_format:Y-m'],
            'amount' => ['required', 'numeric', 'gt:0'],
            'paid_at' => ['required', 'date'],
            'reference' => ['nullable', 'string', 'max:255'],
            'fiscal_document_received' => ['sometimes', 'boolean'],
            'fiscal_document_reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        // Never more than what is due, settled and not paid yet: a sum is never paid twice.
        $payout = DB::transaction(function () use ($payload, $request): HolderPayout {
            $holder = ContentCreator::query()->lockForUpdate()->findOrFail($payload['content_creator_id']);
            $payable = $this->settlements->payableBalance($holder, $payload['month']);
            if ((float) $payload['amount'] > $payable + 0.005) {
                throw ValidationException::withMessages(['amount' => [
                    'Plata depășește suma datorată, decontată și neplătită încă ('.number_format($payable, 2, ',', '.').' MDL până la sfârșitul lunii '.$payload['month'].'). Verifică plățile deja înregistrate.',
                ]]);
            }

            return HolderPayout::query()->create([...$payload, 'currency' => 'MDL', 'created_by' => $request->user()?->id]);
        });
        $this->auditLog->record('reporting.payout.created', 'holder_payout', $payout->id, $payload, $request->user(), $request);

        return response()->json(['payout' => $payout], Response::HTTP_CREATED);
    }

    public function updatePayout(Request $request, HolderPayout $payout): JsonResponse
    {
        $payload = $request->validate([
            'fiscal_document_received' => ['sometimes', 'boolean'],
            'fiscal_document_reference' => ['nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $payout->update($payload);
        $this->auditLog->record('reporting.payout.updated', 'holder_payout', $payout->id, $payload, $request->user(), $request);

        return response()->json(['payout' => $payout->fresh()]);
    }

    public function destroyPayout(Request $request, HolderPayout $payout): JsonResponse
    {
        if (ReportingPeriod::isClosed(Carbon::parse($payout->paid_at)->format('Y-m'))) {
            return response()->json(['message' => 'Plata aparține unei luni închise; corectează printr-o plată nouă.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $id = $payout->id;
        $payout->delete();
        $this->auditLog->record('reporting.payout.deleted', 'holder_payout', $id, [], $request->user(), $request);

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    public function appleImports(): JsonResponse
    {
        return response()->json(['items' => AppleSettlementImport::query()->latest('id')->limit(50)->get()]);
    }

    /** Apple's monthly financial report + the MDL received for it: the effective App Store commission. */
    public function storeAppleImport(Request $request, AppleSettlementService $apple): JsonResponse
    {
        $payload = $request->validate([
            'file' => ['required', 'file', 'max:20480'],
            'month' => ['required', 'date_format:Y-m'],
            'received_mdl' => ['required', 'numeric', 'gt:0'],
        ]);
        $file = $request->file('file');
        $content = (string) file_get_contents($file->getRealPath());
        if (str_ends_with(strtolower($file->getClientOriginalName()), '.gz')) {
            $content = (string) gzdecode($content);
        }
        $import = $apple->import($content, $payload['month'], (float) $payload['received_mdl'], $file->getClientOriginalName(), $request->user());
        $this->auditLog->record('reporting.apple_settlement.imported', 'apple_settlement_import', $import->id, ['month' => $import->month, 'received_mdl' => $import->received_mdl], $request->user(), $request);

        return response()->json(['import' => $import], Response::HTTP_CREATED);
    }

    /** Sales waiting for fiscal data or a contract, with the reason per titular. */
    public function unvalidated(Request $request): JsonResponse
    {
        $visible = $this->reporting->visibleCreatorIds($request->user());
        $sales = ReportingSale::query()
            ->with('allocations:id,reporting_sale_id,content_creator_id,holder_name,validation_status')
            ->where('calculation_status', '!=', 'calculated')
            ->when($visible !== null, fn ($q) => $q->whereHas('allocations', fn ($a) => $a->whereIn('content_creator_id', $visible)))
            ->orderByDesc('purchased_at')->limit(500)->get();

        return response()->json(['items' => $sales->map(fn (ReportingSale $sale) => [
            'id' => $sale->uuid, 'film' => $sale->content_title, 'purchased_at' => $sale->purchased_at?->toIso8601String(),
            'gross_amount' => $sale->gross_amount, 'calculation_status' => $sale->calculation_status,
            'holders' => $sale->allocations->map(fn ($a) => [
                'id' => $a->content_creator_id, 'name' => $a->holder_name, 'reason' => $a->validation_status,
                'reason_label' => HolderRemunerationCalculator::REASON_LABELS[$a->validation_status] ?? null,
            ])->values(),
        ])->values()]);
    }
}
