<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\Content;
use App\Models\Offer;
use App\Models\PricePlan;
use App\Services\AuditLogService;
use App\Services\ContentScopeService;
use App\Services\PricePlanService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

class PricePlanController extends ApiController
{
    public function __construct(
        protected PricePlanService $pricePlans,
        protected ContentScopeService $contentScope,
        protected AuditLogService $auditLog,
    ) {}

    public function index(): JsonResponse
    {
        $plans = PricePlan::query()
            ->withCount([
                'contents',
                'offers' => fn ($query) => $query->where('is_active', true),
            ])
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return response()->json([
            'items' => $plans->map(fn (PricePlan $plan) => $this->present($plan))->values(),
            'options' => [
                'offer_types' => collect(PricePlan::pricedOfferTypes())
                    ->map(fn (string $type) => ['value' => $type, 'label' => Offer::typeLabels()[$type]])
                    ->values(),
                'qualities' => Content::availableQualities(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->assertCanManagePlans($request);
        $attributes = $this->validatePlan($request);
        $plan = PricePlan::query()->create($attributes);

        $this->auditLog->record('price_plan.created', 'price_plan', $plan->id, ['name' => $plan->name, 'items' => $plan->items], $request->user(), $request);

        return response()->json(['plan' => $this->present($plan)], Response::HTTP_CREATED);
    }

    public function update(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $this->assertCanManagePlans($request);
        $attributes = $this->validatePlan($request);
        $before = $pricePlan->items;
        $result = $this->pricePlans->save($pricePlan, $attributes);

        $this->auditLog->record('price_plan.updated', 'price_plan', $pricePlan->id, [
            'name' => $pricePlan->name,
            'items_before' => $before,
            'items_after' => $pricePlan->items,
        ] + $result, $request->user(), $request);

        return response()->json([
            'plan' => $this->present($pricePlan->fresh()),
            'result' => $result,
        ]);
    }

    public function preview(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $attributes = $this->validatePlan($request);

        return response()->json(
            $this->pricePlans->previewChanges($pricePlan, $attributes['items'], $attributes['currency'])
        );
    }

    /** Titles linked to the plan, for the plan screen. */
    public function contents(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $contents = $this->contentScope
            ->scopeContentQuery($request->user(), $pricePlan->contents()->getQuery(), 'contents.id')
            ->with(['offers' => fn ($query) => $query->where('price_plan_id', $pricePlan->id)->where('is_active', true)])
            ->orderBy('original_title')
            ->get();

        return response()->json([
            'items' => $contents->map(fn (Content $content) => [
                'id' => $content->id,
                'title' => $content->original_title,
                'slug' => $content->slug,
                'type' => $content->type,
                'poster_url' => $content->poster_url,
                'live_offers' => $content->offers->count(),
            ])->values(),
        ]);
    }

    /** Links the plan to these titles (on top of the plans they already have). */
    public function apply(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $contents = $this->validatedContents($request);
        $report = $this->pricePlans->attachToContents($pricePlan, $contents);

        $this->auditLog->record('price_plan.applied', 'price_plan', $pricePlan->id, [
            'name' => $pricePlan->name,
            'content_ids' => $contents->pluck('id')->all(),
        ], $request->user(), $request);

        return response()->json([
            'plan' => $this->present($pricePlan->fresh()),
            'results' => $report,
        ]);
    }

    /** Unlinks the plan from these titles; its offers there are switched off. */
    public function detach(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $contents = $this->validatedContents($request);
        $report = $this->pricePlans->detachFromContents($pricePlan, $contents);

        $this->auditLog->record('price_plan.detached', 'price_plan', $pricePlan->id, [
            'name' => $pricePlan->name,
            'content_ids' => $contents->pluck('id')->all(),
        ], $request->user(), $request);

        return response()->json([
            'plan' => $this->present($pricePlan->fresh()),
            'results' => $report,
        ]);
    }

    /** Sets exactly which plans one title sells at, in order (the title editor). */
    public function setForContent(Request $request, Content $content): JsonResponse
    {
        $this->contentScope->assertCanAccessContent($request->user(), $content);
        $data = $request->validate([
            'price_plan_ids' => ['present', 'array', 'max:20'],
            'price_plan_ids.*' => ['integer', Rule::exists('price_plans', 'id')],
        ]);
        $planIds = array_values(array_unique(array_map('intval', $data['price_plan_ids'])));
        $before = $content->pricePlans()->pluck('price_plans.id')->all();
        $report = $this->pricePlans->setContentPlans($content, $planIds);

        $this->auditLog->record('content.price_plans_set', 'content', $content->id, [
            'title' => $content->original_title,
            'price_plan_ids_before' => $before,
            'price_plan_ids_after' => $planIds,
        ], $request->user(), $request);

        return response()->json([
            'price_plan_ids' => $content->pricePlans()->pluck('price_plans.id')->all(),
            'result' => $report,
        ]);
    }

    /** @return Collection<int, Content> */
    protected function validatedContents(Request $request): Collection
    {
        $data = $request->validate([
            'content_ids' => ['required', 'array', 'min:1', 'max:500'],
            'content_ids.*' => ['integer', Rule::exists('contents', 'id')],
        ]);
        $contents = Content::query()->whereIn('id', array_unique($data['content_ids']))->get();
        $contents->each(fn (Content $content) => $this->contentScope->assertCanAccessContent($request->user(), $content));

        return $contents;
    }

    public function destroy(Request $request, PricePlan $pricePlan): JsonResponse
    {
        $this->assertCanManagePlans($request);
        $linkedContents = $this->pricePlans->delete($pricePlan);

        $this->auditLog->record('price_plan.deleted', 'price_plan', $pricePlan->id, [
            'name' => $pricePlan->name,
            'detached_contents' => $linkedContents,
        ], $request->user(), $request);

        return response()->json([], Response::HTTP_NO_CONTENT);
    }

    /** A plan reprices every title linked to it, so producers scoped to their own titles can't edit plans. */
    protected function assertCanManagePlans(Request $request): void
    {
        if ($this->contentScope->isScoped($request->user())) {
            throw new HttpException(403, 'Planurile de preț afectează tot catalogul.');
        }
    }

    /**
     * @return array{name: string, description: ?string, currency: string, sort_order: int, items: array<int, array<string, mixed>>}
     */
    protected function validatePlan(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'display_name' => ['nullable', 'string', 'max:60'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'description' => ['nullable', 'string', 'max:1000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'sort_order' => ['nullable', 'integer', 'min:0'],
            'items' => ['required', 'array', 'min:1', 'max:20'],
            'items.*.offer_type' => ['required', Rule::in(PricePlan::pricedOfferTypes())],
            'items.*.quality' => ['required', Rule::in(Content::availableQualities())],
            'items.*.price_amount' => ['required', 'numeric', 'min:0', 'max:9999.99'],
            'items.*.rental_days' => ['nullable', 'integer', 'min:1', 'max:'.Offer::MAX_RENTAL_DAYS],
            'items.*.rental_hours' => ['nullable', 'integer', 'min:1', 'max:'.Offer::MAX_RENTAL_HOURS],
        ]);

        $items = [];
        $seen = [];
        $errors = [];

        foreach ($data['items'] as $index => $item) {
            $key = $item['offer_type'].'|'.$item['quality'];
            if (isset($seen[$key])) {
                $errors["items.{$index}.quality"] = 'Planul are deja un preț pentru acest tip și această calitate.';
            }
            $seen[$key] = true;

            $isRental = $item['offer_type'] === Offer::TYPE_RENTAL;
            $hours = $isRental && ! empty($item['rental_hours']) ? (int) $item['rental_hours'] : null;
            if ($isRental && $hours === null && empty($item['rental_days'])) {
                $errors["items.{$index}.rental_days"] = 'Închirierea are nevoie de o durată, în zile sau în ore.';
            }

            $items[] = [
                'offer_type' => $item['offer_type'],
                'quality' => $item['quality'],
                'price_amount' => round((float) $item['price_amount'], 2),
                // A rental lasts either some hours or some days.
                'rental_days' => $isRental && $hours === null ? (int) ($item['rental_days'] ?? 0) : null,
                'rental_hours' => $hours,
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'name' => trim($data['name']),
            'display_name' => filled($data['display_name'] ?? null) ? trim($data['display_name']) : trim($data['name']),
            'color' => filled($data['color'] ?? null) ? strtoupper($data['color']) : null,
            'description' => isset($data['description']) ? trim($data['description']) : null,
            'currency' => strtoupper($data['currency'] ?? Content::DEFAULT_CURRENCY),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'items' => $items,
        ];
    }

    protected function present(PricePlan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'display_name' => $plan->publicName(),
            'color' => $plan->color,
            'description' => $plan->description,
            'currency' => $plan->currency,
            'sort_order' => $plan->sort_order,
            'items' => $plan->items ?? [],
            'offers_count' => (int) ($plan->offers_count ?? $plan->offers()->where('is_active', true)->count()),
            'contents_count' => (int) ($plan->contents_count ?? $plan->contents()->count()),
            'created_at' => $plan->created_at?->toIso8601String(),
            'updated_at' => $plan->updated_at?->toIso8601String(),
        ];
    }
}
