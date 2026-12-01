<?php

namespace App\Http\Controllers\Api;

use App\Models\SavedPaymentCard;
use App\Services\Payments\CyberSource\SavedCardService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The customer's saved cards (CyberSource TMS tokens). A card is saved during a top-up
 * (save_card = true); here it is listed, made the default, or deleted.
 */
class StorefrontSavedCardController extends ApiController
{
    public function __construct(protected SavedCardService $cards) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'cards' => $this->cards->activeCards($request->user())->map->toClientArray()->values(),
        ]);
    }

    public function makeDefault(Request $request, SavedPaymentCard $card): JsonResponse
    {
        if (! $this->owns($request, $card)) {
            return response()->json(['message' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        $card = $this->cards->makeDefault($card);

        return response()->json(['card' => $card->toClientArray()]);
    }

    public function destroy(Request $request, SavedPaymentCard $card): JsonResponse
    {
        if (! $this->owns($request, $card)) {
            return response()->json(['message' => 'Not found'], Response::HTTP_NOT_FOUND);
        }

        $this->cards->delete($card);

        return response()->json([
            'cards' => $this->cards->activeCards($request->user())->map->toClientArray()->values(),
        ]);
    }

    protected function owns(Request $request, SavedPaymentCard $card): bool
    {
        return (int) $card->user_id === (int) $request->user()->id && $card->status !== SavedPaymentCard::STATUS_DELETED;
    }
}
