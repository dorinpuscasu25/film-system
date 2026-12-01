import type { StorefrontSavedCard } from './session';

/** "Visa •••• 2503": all we know of a saved card. */
export function savedCardLabel(card: Pick<StorefrontSavedCard, 'brand' | 'last4'>): string {
  const brand = card.brand === 'visa' ? 'Visa' : card.brand === 'mastercard' ? 'Mastercard' : 'Card';

  return `${brand} •••• ${card.last4 ?? '????'}`;
}
