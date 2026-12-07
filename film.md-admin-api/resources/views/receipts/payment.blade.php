<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="UTF-8">
    <title>{{ __('emails.payment_receipt.pdf_title') }} {{ $r['reference'] }}</title>
    <style>
        @page { margin: 36px 42px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #18181b; }
        .brand { font-size: 10px; letter-spacing: 2px; text-transform: uppercase; color: #71717a; margin: 0 0 6px; }
        h1 { font-size: 20px; margin: 0 0 4px; }
        .sub { color: #52525b; margin: 0 0 18px; }
        .total { border: 1px solid #d4d4d8; border-radius: 8px; padding: 14px; text-align: center; margin: 0 0 18px; }
        .total .amount { font-size: 22px; font-weight: bold; }
        .total .status { color: #15803d; margin-top: 4px; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 7px 0; border-bottom: 1px solid #e4e4e7; vertical-align: top; }
        td.label { color: #71717a; width: 42%; padding-right: 10px; }
        td.value { text-align: right; word-wrap: break-word; }
        .foot { margin-top: 18px; color: #52525b; font-size: 10px; line-height: 1.5; }
    </style>
</head>
<body>
    <p class="brand">filmoteca.md</p>
    <h1>{{ __('emails.payment_receipt.pdf_title') }}</h1>
    <p class="sub">{{ $r['reference'] }} · {{ $r['paid_at'] }}</p>

    <div class="total">
        <div class="amount">{{ $r['amount'] }} {{ $r['currency'] }}</div>
        <div class="status">{{ __('emails.payment_receipt.status_paid') }}</div>
    </div>

    @php
        $rows = [
            'merchant' => $r['merchant'],
            'merchant_id' => $r['merchant_idno'],
            'address' => $r['merchant_address'],
            'website' => $r['merchant_website'],
            'customer' => $r['customer_name'] ?? null,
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
    <table>
        @foreach ($rows as $label => $value)
            @if (filled($value))
                <tr>
                    <td class="label">{{ __('emails.payment_receipt.'.$label) }}</td>
                    <td class="value">{{ $value }}</td>
                </tr>
            @endif
        @endforeach
    </table>

    <div class="foot">
        <p>{{ __('emails.payment_receipt.refund_policy') }}</p>
        @if (filled($r['support_email']))
            <p>{{ __('emails.payment_receipt.support', ['email' => $r['support_email']]) }}</p>
        @endif
    </div>
</body>
</html>
