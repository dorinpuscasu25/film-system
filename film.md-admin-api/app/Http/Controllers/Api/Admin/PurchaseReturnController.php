<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Api\ApiController;
use App\Models\WalletTransaction;
use App\Services\AuditLogService;
use App\Services\PurchaseReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Admin → Billing → transactions: give a film purchase back to the customer's wallet. */
class PurchaseReturnController extends ApiController
{
    public function __construct(
        protected PurchaseReturnService $returns,
        protected AuditLogService $auditLog,
    ) {}

    public function __invoke(Request $request, WalletTransaction $transaction): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $entitlement = $this->returns->entitlementForPurchase($transaction);
        if ($entitlement === null) {
            return response()->json([
                'message' => 'Nu am găsit accesul la film plătit de această tranzacție.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $result = $this->returns->returnPurchase($entitlement, (string) $data['reason'], $request->user());

        $this->auditLog->record('purchase.returned', 'content_entitlement', $entitlement->id, [
            'purchase_transaction_id' => $transaction->id,
            'return_transaction_id' => $result['transaction']->id,
            'amount' => $result['transaction']->amount,
            'reporting_sale_id' => $result['sale']?->id,
            'reason' => $data['reason'],
        ], $request->user(), $request);

        return response()->json([
            'returned' => true,
            'transaction' => $this->walletTransactionData($result['transaction']),
            'entitlement_status' => $result['entitlement']->status,
        ]);
    }
}
