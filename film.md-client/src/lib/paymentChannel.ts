import type { WalletTransaction } from '../types';

type Translate = (key: string, values?: Record<string, string | number>) => string;

const BRANDS: Record<string, string> = { visa: 'Visa', mastercard: 'Mastercard' };

/** "Card Visa •••• 2701", "Apple Pay", "MIA", "App Store"… or null when unknown. */
export function paymentChannelLabel(
  t: Translate,
  channel?: string | null,
  brand?: string | null,
  last4?: string | null,
  fundingSource?: string | null,
): string | null {
  const card = [brand ? BRANDS[brand] ?? brand : null, last4 ? `•••• ${last4}` : null].filter(Boolean).join(' ');

  switch (channel) {
    case 'card':
    case 'card_legacy':
      return card ? `${t('wallet.channel_card')} ${card}` : t('wallet.channel_card');
    case 'apple_pay':
      return card ? `Apple Pay · ${card}` : 'Apple Pay';
    case 'google_pay':
      return card ? `Google Pay · ${card}` : 'Google Pay';
    case 'mia':
      return t('wallet.channel_mia');
    default:
      if (fundingSource === 'apple') {
        return 'App Store';
      }
      return null;
  }
}

/** Title of a wallet history row, in the customer's language (never the stored technical text). */
export function walletTransactionTitle(t: Translate, transaction: WalletTransaction): string {
  const channel = paymentChannelLabel(t, transaction.channel, transaction.cardBrand, transaction.cardLast4, transaction.fundingSource);

  switch (transaction.type) {
    case 'welcome_bonus':
      return t('dashboard.welcome_credit');
    case 'topup':
    case 'top_up':
      return channel ? `${t('dashboard.wallet_topup')} · ${channel}` : t('dashboard.wallet_topup');
    case 'refund':
      return channel ? `${t('dashboard.refund')} · ${channel}` : t('dashboard.refund');
    case 'purchase':
      return transaction.description || t('dashboard.purchase');
    default:
      return transaction.description || t('dashboard.purchase');
  }
}
