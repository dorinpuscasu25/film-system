<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ __('emails.payment_receipt.subject', ['amount' => $r['amount'], 'currency' => $r['currency']]) }}</title>
</head>
<body style="margin:0;padding:16px;background:#09090b;color:#f4f4f5;font-family:Arial,sans-serif;-webkit-text-size-adjust:100%;">
    <div style="box-sizing:border-box;max-width:560px;margin:0 auto;background:#111114;border:1px solid #27272a;border-radius:20px;padding:clamp(20px,6vw,32px);">
        <p style="margin:0 0 12px;font-size:14px;letter-spacing:0.12em;text-transform:uppercase;color:#a1a1aa;">filmoteca.md</p>
        <h1 style="margin:0 0 16px;font-size:28px;line-height:1.2;">{{ __('emails.payment_receipt.heading') }}</h1>
        <p style="margin:0 0 24px;font-size:16px;line-height:1.7;color:#d4d4d8;">
            {{ __('emails.payment_receipt.intro', ['name' => $r['customer_name']]) }}
        </p>

        <div style="margin:0 0 24px;padding:20px;border-radius:16px;border:1px solid #3f3f46;background:#18181b;text-align:center;">
            <div style="font-size:clamp(28px,9vw,34px);line-height:1.2;font-weight:700;color:#ffffff;">{{ $r['amount'] }} {{ $r['currency'] }}</div>
            <div style="margin-top:6px;font-size:14px;color:#a1a1aa;">{{ __('emails.payment_receipt.status_paid') }}</div>
        </div>

        @php
            $rows = [
                'merchant' => $r['merchant'],
                'merchant_id' => $r['merchant_idno'],
                'address' => $r['merchant_address'],
                'website' => $r['merchant_website'],
                'operation' => __('emails.payment_receipt.operation_top_up'),
                'amount' => $r['amount'].' '.$r['currency'],
                'date' => $r['paid_at'],
                'card' => $r['card'],
                'approval_code' => $r['approval_code'],
                'rrn' => $r['rrn'],
                'transaction_id' => $r['transaction_id'],
                'reference' => $r['reference'],
                'status' => __('emails.payment_receipt.status_paid'),
            ];
        @endphp
        <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;border-collapse:collapse;margin:0 0 24px;font-size:14px;line-height:1.5;">
            @foreach ($rows as $label => $value)
                @if (filled($value))
                    <tr>
                        <td style="padding:8px 12px 8px 0;border-bottom:1px solid #27272a;color:#a1a1aa;vertical-align:top;white-space:nowrap;">{{ __('emails.payment_receipt.'.$label) }}</td>
                        <td style="padding:8px 0;border-bottom:1px solid #27272a;color:#f4f4f5;text-align:right;word-break:break-all;">{{ $value }}</td>
                    </tr>
                @endif
            @endforeach
        </table>

        <p style="margin:0 0 8px;font-size:14px;line-height:1.6;color:#d4d4d8;">{{ __('emails.payment_receipt.attached') }}</p>
        <p style="margin:0 0 8px;font-size:14px;line-height:1.6;color:#a1a1aa;">{{ __('emails.payment_receipt.refund_policy') }}</p>
        @if (filled($r['support_email']))
            <p style="margin:0;font-size:14px;line-height:1.6;color:#a1a1aa;">{{ __('emails.payment_receipt.support', ['email' => $r['support_email']]) }}</p>
        @endif
    </div>
</body>
</html>
