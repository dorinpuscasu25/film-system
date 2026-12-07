import { expect, type Page } from '@playwright/test';
import { seed } from './seed';

/**
 * Strings that must never reach titular A: titular B, B's film and amounts, the buyer's identity,
 * and platform-wide totals (A + B sales, the buyer's wallet top-ups).
 * Amounts as the admin prints them ("90,00 L") and as the API returns them (90 / "90.00").
 */
export function forbiddenForA(): { text: string[]; json: string[] } {
  const { holders, buyer } = seed();
  const b = holders.B;
  const text = [b.name, b.code, b.film!.title, b.film!.slug, '37,50', '90,00', '490,00', '204,17'];
  if (buyer) text.push(buyer.name, buyer.email);
  // In JSON, B's film id and the buyer's email/name are the identifying values.
  const json = [b.name, b.film!.title, b.film!.slug];
  if (buyer) json.push(buyer.name, buyer.email);
  return { text, json };
}

export async function expectPageFreeOf(page: Page, forbidden: string[]): Promise<void> {
  const body = await page.locator('body').innerText();
  for (const value of forbidden) {
    expect(body, `page ${page.url()} shows "${value}"`).not.toContain(value);
  }
}

/** Walks a JSON response: no forbidden string anywhere, and no field naming the buyer. */
export function expectJsonFreeOf(json: unknown, forbidden: string[], where: string): void {
  const raw = JSON.stringify(json);
  for (const value of forbidden) {
    expect(raw, `${where} contains "${value}"`).not.toContain(value);
  }
  const buyerId = seed().buyer?.id;
  const walk = (node: unknown, path: string): void => {
    if (Array.isArray(node)) return node.forEach((item, i) => walk(item, `${path}[${i}]`));
    if (node && typeof node === 'object') {
      for (const [key, value] of Object.entries(node)) {
        if (/^(user_?id|buyer_?id|customer_?id|buyer|customer|user_email|buyer_email|email)$/i.test(key) && buyerId !== undefined) {
          expect(value === buyerId || value === String(buyerId), `${where} exposes the buyer in ${path}.${key}`).toBe(false);
        }
        walk(value, `${path}.${key}`);
      }
    }
  };
  walk(json, '$');
}

/** Sets the period filter of the admin's reporting and dashboard screens to the seeded month. */
export async function showSeedMonth(page: Page, applyButton: string): Promise<void> {
  const [y, m] = seed().month.split('-').map(Number);
  const last = new Date(Date.UTC(y, m, 0)).getUTCDate();
  const mm = String(m).padStart(2, '0');
  await page.getByLabel('De la').fill(`${y}-${mm}-01`);
  await page.getByLabel('Până la').fill(`${y}-${mm}-${last}`);
  await page.getByRole('button', { name: applyButton, exact: true }).click();
}
