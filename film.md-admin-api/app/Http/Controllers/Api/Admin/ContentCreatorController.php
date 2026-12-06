<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\CreatorContractVersion;
use App\Models\CreatorMonthlyStatement;
use App\Models\Invitation;
use App\Models\User;
use App\Models\VideoMonthlyCost;
use App\Services\AuditLogService;
use App\Services\HolderAccessService;
use App\Services\RightsHolderService;
use App\Support\FiscalStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin CRUD for rights holders ("titulari", stored as content_creators): legal and payment
 * details, an optional login user for the producer portal, and the titles they hold (one
 * holder per title). Saving keeps the reporting fiscal profile in step.
 */
class ContentCreatorController extends ApiController
{
    public function __construct(
        protected AuditLogService $auditLog,
        protected RightsHolderService $rightsHolders,
        protected HolderAccessService $access,
    ) {}

    /** Fields the admin edits directly, in the order the form shows them. */
    private const HOLDER_FIELDS = [
        'code', 'name', 'email', 'company_name', 'person_type', 'tax_residency', 'idno', 'legal_address', 'iban', 'bank_name',
        'bank_swift', 'vat_status', 'is_vat_payer', 'vat_deductible', 'invoice_vat_rate', 'vat_code', 'contact_person', 'phone',
        'platform_fee_percent', 'is_active',
    ];

    /** Legal/fiscal fields written from the form (code: see applyCode()). */
    private const EDITABLE_FIELDS = [
        'name', 'email', 'company_name', 'person_type', 'tax_residency', 'idno', 'legal_address', 'iban', 'bank_name',
        'bank_swift', 'vat_status', 'vat_deductible', 'invoice_vat_rate', 'vat_code', 'contact_person', 'phone',
    ];

    public function index(): JsonResponse
    {
        $creators = ContentCreator::query()
            ->with(['user:id,name,email,status,last_seen_at', 'contents:id,original_title'])
            ->orderBy('name')
            ->get();
        // The latest pending invitation of every titular without an account, in one query.
        $pending = Invitation::query()->whereIn('content_creator_id', $creators->whereNull('user_id')->pluck('id'))
            ->where('status', 'pending')->orderBy('id')->get()->keyBy('content_creator_id');

        return response()->json([
            'items' => $creators->map(fn (ContentCreator $c) => [
                'id' => $c->id,
                ...$c->only(self::HOLDER_FIELDS),
                'user' => $c->user ? [
                    'id' => $c->user->id,
                    'name' => $c->user->name,
                    'email' => $c->user->email,
                ] : null,
                'access' => $this->access->accessData($c, $c->user_id === null ? $pending->get($c->id) : null),
                'content_count' => $c->contents->count(),
                'contents' => $c->contents->map(fn (Content $ct) => [
                    'id' => $ct->id,
                    'title' => $ct->original_title,
                ])->values(),
            ])->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $payload = $this->validatePayload($request);
        $creator = DB::transaction(function () use ($payload, $request): ContentCreator {
            $creator = ContentCreator::query()->create([
                'user_id' => $payload['user_id'] ?? null,
                ...$this->holderAttributes($payload),
                'platform_fee_percent' => $payload['platform_fee_percent'] ?? 0,
                'is_active' => $payload['is_active'] ?? true,
            ]);
            $this->applyCode($creator, $payload);
            if (! empty($payload['content_ids'])) {
                $creator->assignTitles($payload['content_ids']);
            }
            $this->rightsHolders->syncFiscalProfile($creator, $request->user()?->id);
            if (! empty($payload['user_id'])) {
                $this->access->link($creator, User::query()->findOrFail($payload['user_id']), $request->user());
            }

            return $creator;
        });

        $this->auditLog->record('content_creator.created', 'content_creator', $creator->id, [], $request->user(), $request);
        // "Creează cont și trimite invitație": after the titular exists, so the invitation points to it.
        $access = null;
        if (($payload['access_mode'] ?? null) === 'invite' && empty($payload['user_id'])) {
            $access = $this->access->invite($creator, (string) ($payload['access_email'] ?? $creator->email), $creator->contact_person ?: $creator->name, $request->user());
        }

        return response()->json([
            'creator' => $creator->fresh(['contents', 'user']),
            'access' => $this->access->accessData($creator->fresh()),
            'access_result' => $access ? ['mode' => $access['mode'], 'accept_url' => $access['accept_url']] : null,
        ], Response::HTTP_CREATED);
    }

    public function update(Request $request, ContentCreator $creator): JsonResponse
    {
        $payload = $this->validatePayload($request, $creator);
        DB::transaction(function () use ($payload, $creator, $request): void {
            $this->applyCode($creator, $payload);
            $creator->fill([
                ...$this->holderAttributes($payload, $creator),
                'platform_fee_percent' => $payload['platform_fee_percent'] ?? $creator->platform_fee_percent,
                'is_active' => $payload['is_active'] ?? $creator->is_active,
            ])->save();
            if (array_key_exists('content_ids', $payload)) {
                $creator->assignTitles($payload['content_ids'] ?? []);
            }
            $this->rightsHolders->syncFiscalProfile($creator, $request->user()?->id);
            // The account is managed from the "Cont de acces" card; an explicit user_id is still honoured.
            if (array_key_exists('user_id', $payload) && (int) ($payload['user_id'] ?? 0) !== (int) $creator->user_id) {
                $payload['user_id']
                    ? $this->access->link($creator, User::query()->findOrFail($payload['user_id']), $request->user())
                    : $this->access->unlink($creator, $request->user());
            }
        });

        $this->auditLog->record('content_creator.updated', 'content_creator', $creator->id, [], $request->user(), $request);

        return response()->json(['creator' => $creator->fresh(['contents', 'user'])]);
    }

    public function destroy(Request $request, ContentCreator $creator): JsonResponse
    {
        $id = $creator->id;
        $creator->delete();
        $this->auditLog->record('content_creator.deleted', 'content_creator', $id, [], $request->user(), $request);

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    /** Creates the titular's account: an emailed invitation, or a direct link when the email already has an account. */
    public function inviteAccess(Request $request, ContentCreator $creator): JsonResponse
    {
        $payload = $request->validate(['email' => ['nullable', 'email', 'max:255'], 'name' => ['nullable', 'string', 'max:255']]);
        $email = $payload['email'] ?? $creator->email;
        if (! $email) {
            return response()->json(['message' => 'Completează emailul titularului.', 'errors' => ['email' => ['Completează emailul titularului.']]], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $result = $this->access->invite($creator, $email, $payload['name'] ?? ($creator->contact_person ?: $creator->name), $request->user());

        return $this->accessResponse($creator, $result);
    }

    public function resendAccess(Request $request, ContentCreator $creator): JsonResponse
    {
        return $this->accessResponse($creator, $this->access->resend($creator, $request->user()));
    }

    public function linkAccess(Request $request, ContentCreator $creator): JsonResponse
    {
        $payload = $request->validate(['user_id' => ['required', 'integer', 'exists:users,id']]);
        $this->access->link($creator, User::query()->findOrFail($payload['user_id']), $request->user());

        return $this->accessResponse($creator, ['mode' => 'linked', 'accept_url' => null]);
    }

    /** Unlinks the account (it is not deleted) and cancels a pending invitation. */
    public function unlinkAccess(Request $request, ContentCreator $creator): JsonResponse
    {
        $this->access->unlink($creator, $request->user());

        return $this->accessResponse($creator, ['mode' => 'unlinked', 'accept_url' => null]);
    }

    private function accessResponse(ContentCreator $creator, array $result): JsonResponse
    {
        return response()->json([
            'access' => $this->access->accessData($creator->fresh()),
            'access_result' => ['mode' => $result['mode'], 'accept_url' => $result['accept_url'] ?? null],
        ]);
    }

    public function statements(ContentCreator $creator): JsonResponse
    {
        $statements = CreatorMonthlyStatement::query()
            ->where('content_creator_id', $creator->id)
            ->orderByDesc('month')
            ->get();

        return response()->json([
            'creator_id' => $creator->id,
            'items' => $statements->map(fn (CreatorMonthlyStatement $s) => [
                'id' => $s->id,
                'month' => $s->month,
                'revenue_usd' => $s->revenue_usd,
                'costs_usd' => $s->costs_usd,
                'payout_usd' => $s->payout_usd,
                'profit_usd' => $s->profit_usd,
                'is_locked' => $s->is_locked,
            ])->values(),
        ]);
    }

    /**
     * One monthly statement broken down per title and format: views, watch time, revenue, the
     * hosting costs and the titular's payout. The payout is shared out by revenue, so the rows add
     * up to the statement's total.
     */
    public function statementDetail(ContentCreator $creator, CreatorMonthlyStatement $statement): JsonResponse
    {
        abort_unless((int) $statement->content_creator_id === (int) $creator->id, Response::HTTP_NOT_FOUND);

        $contentIds = array_map('intval', (array) data_get($statement->meta, 'content_ids', []));
        $rows = VideoMonthlyCost::query()
            ->with(['content:id,original_title,slug', 'format'])
            ->where('month', $statement->month)
            ->whereIn('content_id', $contentIds)
            ->orderByDesc('revenue_usd')
            ->get();
        $totalRevenue = (float) $rows->sum('revenue_usd');
        $payout = (float) $statement->payout_usd;

        return response()->json([
            'statement' => [
                'id' => $statement->id,
                'month' => $statement->month,
                'revenue_usd' => (float) $statement->revenue_usd,
                'costs_usd' => (float) $statement->costs_usd,
                'payout_usd' => $payout,
                'profit_usd' => (float) $statement->profit_usd,
                'is_locked' => (bool) $statement->is_locked,
                'platform_fee_percent' => (float) $creator->platform_fee_percent,
            ],
            'items' => $rows->map(function (VideoMonthlyCost $row) use ($totalRevenue, $payout): array {
                $costs = $row->storage_cost_usd + $row->delivery_cost_usd + $row->drm_cost_usd;

                return [
                    'id' => $row->id,
                    'content_id' => $row->content_id,
                    'title' => $row->content?->original_title ?? "Film #{$row->content_id}",
                    'format' => data_get($row->meta, 'quality') ?? $row->format?->quality ?? null,
                    'views' => (int) data_get($row->meta, 'views', 0),
                    'watch_time_seconds' => (int) data_get($row->meta, 'watch_time_seconds', 0),
                    'bandwidth_gb' => (float) data_get($row->meta, 'bandwidth_gb', 0),
                    'revenue_usd' => $row->revenue_usd,
                    'storage_cost_usd' => $row->storage_cost_usd,
                    'delivery_cost_usd' => $row->delivery_cost_usd,
                    'drm_cost_usd' => $row->drm_cost_usd,
                    'costs_usd' => round($costs, 4),
                    'payout_usd' => $totalRevenue > 0 ? round($payout * $row->revenue_usd / $totalRevenue, 4) : 0.0,
                    'profit_usd' => $row->profit_usd,
                ];
            })->values(),
        ]);
    }

    /**
     * The submitted legal/payment fields; on update, fields left out keep their value.
     *
     * @return array<string, mixed>
     */
    private function holderAttributes(array $payload, ?ContentCreator $creator = null): array
    {
        // The old yes/no field is still accepted; the status it implies is explicit (never a default).
        if (! array_key_exists('vat_status', $payload) && array_key_exists('is_vat_payer', $payload)) {
            $payload['vat_status'] = FiscalStatus::fromPayload([
                'is_vat_payer' => $payload['is_vat_payer'],
                'person_type' => $payload['person_type'] ?? $creator?->person_type ?? 'PJ',
            ], 'is_vat_payer');
        }

        $attributes = [];
        foreach (self::EDITABLE_FIELDS as $field) {
            if (array_key_exists($field, $payload)) {
                $attributes[$field] = is_string($payload[$field]) ? (trim($payload[$field]) ?: null) : $payload[$field];
            } elseif ($creator === null) {
                $attributes[$field] = match ($field) {
                    'person_type' => 'PJ',
                    'tax_residency' => FiscalStatus::DOMESTIC_RESIDENCY,
                    default => null, // vat_status stays "not filled in"
                };
            }
        }
        if (isset($attributes['tax_residency'])) {
            $attributes['tax_residency'] = strtoupper($attributes['tax_residency']);
        }
        if (array_key_exists('vat_status', $attributes)) {
            $attributes['is_vat_payer'] = $attributes['vat_status'] === FiscalStatus::PAYER;
            if (! $attributes['is_vat_payer']) {
                $attributes['vat_deductible'] = null;
                $attributes['invoice_vat_rate'] = null;
            }
        }
        // Normalised so the fiscal profile compares like for like.
        foreach (['iban', 'bank_swift'] as $field) {
            if (isset($attributes[$field])) {
                $attributes[$field] = strtoupper(preg_replace('/\s+/', '', $attributes[$field]));
            }
        }
        if (array_key_exists('vat_status', $attributes) && $attributes['vat_status'] !== FiscalStatus::PAYER) {
            $attributes['vat_code'] = null;
        }

        return $attributes;
    }

    /**
     * The titular ID (T0001) is generated, but the admin may set their own (e.g. T0609). The
     * titular's contract IDs follow it (T0609-C001); sales already reported keep the contract
     * snapshot they were calculated with.
     */
    private function applyCode(ContentCreator $creator, array $payload): void
    {
        if (! array_key_exists('code', $payload)) {
            return;
        }
        $code = strtoupper(trim((string) $payload['code']));
        if ($code === '' && $creator->exists) {
            $code = sprintf('T%04d', $creator->id);
        }
        if ($code === '' || $code === $creator->code) {
            return;
        }
        $previous = $creator->code;
        $creator->forceFill(['code' => $code])->save();
        if ($previous) {
            CreatorContractVersion::query()
                ->where('content_creator_id', $creator->id)
                ->where('contract_code', 'like', $previous.'-C%')
                ->get()
                ->each(fn (CreatorContractVersion $contract) => $contract->forceFill([
                    'contract_code' => $code.substr((string) $contract->contract_code, strlen($previous)),
                ])->saveQuietly());
        }
    }

    private function validatePayload(Request $request, ?ContentCreator $creator = null): array
    {
        return $request->validate([
            'code' => ['sometimes', 'nullable', 'string', 'max:16', 'regex:/^\s*[A-Za-z0-9]+\s*$/', Rule::unique('content_creators', 'code')->ignore($creator?->id)],
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
            // On create: invite = account + emailed invitation, user = link user_id, none = no login.
            'access_mode' => ['sometimes', 'nullable', Rule::in(['invite', 'user', 'none'])],
            'access_email' => ['nullable', 'email', 'max:255', 'required_if:access_mode,invite'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'company_name' => ['nullable', 'string', 'max:255'],
            'person_type' => ['sometimes', Rule::in(ContentCreator::PERSON_TYPES)],
            'tax_residency' => ['sometimes', 'string', 'size:2'],
            'vat_status' => ['sometimes', 'nullable', Rule::in(FiscalStatus::VALUES)],
            'vat_deductible' => ['sometimes', 'nullable', 'boolean'],
            'invoice_vat_rate' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:100'],
            // IDNO (companies) / IDNP (persons) in Moldova; foreign holders use their own tax code.
            'idno' => ['nullable', 'string', 'max:32'],
            'legal_address' => ['nullable', 'string', 'max:500'],
            'iban' => ['nullable', 'string', 'max:64', 'regex:/^\s*[A-Za-z]{2}\d{2}[A-Za-z0-9 ]{10,40}\s*$/'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_swift' => ['nullable', 'string', 'regex:/^\s*[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?\s*$/'],
            'is_vat_payer' => ['sometimes', 'boolean'],
            'vat_code' => ['nullable', 'string', 'max:32'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:64'],
            'platform_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['sometimes', 'boolean'],
            'content_ids' => ['nullable', 'array'],
            'content_ids.*' => ['integer'],
        ], [
            'code.regex' => 'ID-ul titularului poate conține doar litere și cifre (ex. T0609).',
            'code.unique' => 'Acest ID este deja folosit de alt titular.',
            'iban.regex' => 'IBAN-ul nu pare valid (ex. MD24AG000225100013104168).',
            'bank_swift.regex' => 'Codul SWIFT/BIC are 8 sau 11 caractere (ex. AGRNMD2X).',
        ]);
    }
}
