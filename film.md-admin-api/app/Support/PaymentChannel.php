<?php

namespace App\Support;

use App\Models\PaymentTopUp;

/**
 * How the money of a top-up reached us, as a person reads it: "Card Visa •••• 2701",
 * "Apple Pay", "MIA", "App Store"… One place so the admin, the ledger and the exports agree.
 */
final class PaymentChannel
{
    public const APP_STORE = 'app_store';

    public const BONUS = 'bonus';

    /** Channel of a top-up row (falls back on the provider for rows saved before the column existed). */
    public static function ofTopUp(PaymentTopUp $topUp): string
    {
        if (filled($topUp->channel)) {
            return (string) $topUp->channel;
        }

        return match ($topUp->provider) {
            PaymentTopUp::PROVIDER_MIA => PaymentTopUp::CHANNEL_MIA,
            PaymentTopUp::PROVIDER_CYBERSOURCE => PaymentTopUp::CHANNEL_CARD,
            default => PaymentTopUp::CHANNEL_CARD_LEGACY,
        };
    }

    public static function label(?string $channel, ?string $brand = null, ?string $last4 = null): string
    {
        $card = trim(implode(' ', array_filter([
            self::brandLabel($brand),
            filled($last4) ? '•••• '.$last4 : null,
        ])));

        return match ($channel) {
            PaymentTopUp::CHANNEL_CARD => 'Card'.($card !== '' ? ' '.$card : '').' (Victoriabank)',
            PaymentTopUp::CHANNEL_APPLE_PAY => 'Apple Pay'.($card !== '' ? ' · '.$card : ''),
            PaymentTopUp::CHANNEL_GOOGLE_PAY => 'Google Pay'.($card !== '' ? ' · '.$card : ''),
            PaymentTopUp::CHANNEL_MIA => 'MIA (plată instant)',
            PaymentTopUp::CHANNEL_CARD_LEGACY => 'Card (MAIB, pay.filmoteca.md)',
            self::APP_STORE => 'App Store',
            self::BONUS => 'Bonus',
            default => 'Necunoscut',
        };
    }

    public static function brandLabel(?string $brand): ?string
    {
        return match ($brand) {
            'visa' => 'Visa',
            'mastercard' => 'Mastercard',
            default => null,
        };
    }

    /** CyberSource card type code → brand. */
    public static function brandFromCardType(?string $type): ?string
    {
        return ['001' => 'visa', '002' => 'mastercard'][$type ?? ''] ?? null;
    }

    /** CyberSource processingInformation.paymentSolution → channel. */
    public static function fromPaymentSolution(?string $solution): string
    {
        return match ($solution) {
            '001' => PaymentTopUp::CHANNEL_APPLE_PAY,
            '012' => PaymentTopUp::CHANNEL_GOOGLE_PAY,
            default => PaymentTopUp::CHANNEL_CARD,
        };
    }
}
