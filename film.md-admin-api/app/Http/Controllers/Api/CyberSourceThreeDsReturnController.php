<?php

namespace App\Http\Controllers\Api;

use App\Models\PaymentTopUp;
use App\Services\Payments\CyberSource\CyberSourcePaymentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * returnUrl of a saved-card 3-D Secure challenge. The issuer's page (inside the storefront's iframe)
 * posts here when the customer finished; we validate the authentication and authorize from the
 * server, then a tiny page tells the storefront to check the top-up. Nothing here trusts the post:
 * the outcome comes from CyberSource (validate + GET /tss/v2/transactions).
 */
class CyberSourceThreeDsReturnController extends ApiController
{
    public function __construct(protected CyberSourcePaymentService $cyberSource) {}

    public function __invoke(Request $request, PaymentTopUp $topUp): Response
    {
        if ($topUp->provider === PaymentTopUp::PROVIDER_CYBERSOURCE && $request->isMethod('post')) {
            $posted = array_filter(
                $request->only(['TransactionId', 'transactionId', 'MD', 'Response']),
                fn ($value): bool => is_string($value) && strlen($value) <= 4096,
            );
            $topUp = $this->cyberSource->threeDsReturn($topUp, $posted);
        }

        $origin = $this->cyberSource->storefrontOrigin($topUp);
        $message = json_encode(['source' => 'filmoteca-3ds', 'topUp' => $topUp->uuid, 'status' => $topUp->status], JSON_UNESCAPED_SLASHES);
        $target = json_encode($origin !== '' ? $origin : '*', JSON_UNESCAPED_SLASHES);

        $html = <<<HTML
<!DOCTYPE html>
<html lang="ro"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Filmoteca.md</title></head>
<body style="margin:0;display:flex;align-items:center;justify-content:center;min-height:100vh;background:#fff;color:#111;font-family:Arial,sans-serif;font-size:15px">
<p>Se verifică plata…</p>
<script>try{window.parent.postMessage({$message},{$target});}catch(e){}</script>
</body></html>
HTML;

        $ancestors = implode(' ', array_filter((array) config('services.cybersource.target_origins', [])));

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; frame-ancestors ".($ancestors !== '' ? $ancestors : "'self'"),
        ]);
    }
}
