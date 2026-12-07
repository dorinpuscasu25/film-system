import { expect, test, type Page } from '@playwright/test';
import { mayMutate } from '../support/env';
import { storageState } from '../support/auth';
import { expectPageFreeOf, forbiddenForA } from '../support/scope';
import { adminCredentials, seed } from '../support/seed';

/**
 * Admin side: sees both titulari, records a payout to A, closes the month; titular A then sees its
 * own settlement (with the payout, month closed) and still nothing of B.
 */
const m = seed();
const A = m.holders.A;
const B = m.holders.B;
const PAYOUT = '100.00';

test.skip(!mayMutate, 'Closes a month and records a payout: not run in production');
test.skip(adminCredentials() === null, 'Needs an admin login');
test.skip(m.buyer === null, 'Needs the seeded sales');

async function openSettlements(page: Page): Promise<void> {
  await page.goto('/reporting');
  await page.getByRole('tab', { name: /Decontări|Plăți/ }).click();
  await page.getByLabel('Luna raportului', { exact: true }).fill(m.month);
  await expect(page.getByText(/Situația decontărilor/)).toBeVisible();
}

test('admin records a payout, closes the month, titular A sees its settlement', async ({ browser }) => {
  const adminContext = await browser.newContext({ storageState: storageState.admin });
  const admin = await adminContext.newPage();
  await openSettlements(admin);

  const rowA = admin.getByRole('row').filter({ hasText: A.name });
  const rowB = admin.getByRole('row').filter({ hasText: B.name });
  await expect(rowA).toContainText('166,67 L');
  await expect(rowB).toContainText('37,50 L');

  const alreadyClosed = await admin.getByText(/^Închisă/).isVisible();
  test.skip(alreadyClosed, `The month ${m.month} was closed by an earlier run (staging): reseed to repeat`);

  // Payout to A (in practice made after the 5th; recorded before closing so the closed statement carries it).
  await rowA.getByRole('button', { name: 'Marchează plătit' }).click();
  const dialog = admin.getByRole('dialog');
  await expect(dialog).toContainText(`Plată către ${A.name}`);
  await dialog.getByLabel('Suma (MDL)').fill(PAYOUT);
  await dialog.getByLabel('Referința plății (ordin de plată)').fill(`E2E-${Date.now()}`);
  await dialog.getByRole('button', { name: 'Salvează plata' }).click();
  await expect(dialog).toBeHidden();
  await expect(rowA).toContainText('100,00 L ·');
  await expect(rowA).toContainText('66,67 L'); // rest to pay

  // Close the month (confirm dialog of the browser).
  admin.once('dialog', (d) => void d.accept());
  await admin.getByRole('button', { name: 'Închide luna' }).click();
  await expect(admin.getByText(/^Închisă/)).toBeVisible();
  await expect(admin.getByRole('button', { name: 'Închide luna' })).toHaveCount(0);
  await expect(rowA).toContainText('100,00 L ·');
  await adminContext.close();

  // Titular A: its own statement, frozen at closing, with the payout; nothing of B.
  const titularContext = await browser.newContext({ storageState: storageState.producer });
  const titular = await titularContext.newPage();
  await openSettlements(titular);
  await expect(titular.getByText(/^Închisă/)).toBeVisible();
  const own = titular.getByRole('row').filter({ hasText: /E2E Titular/ });
  await expect(own).toHaveCount(1);
  await expect(own.first()).toContainText(A.name);
  await expect(own.first()).toContainText('166,67 L');
  await expect(own.first()).toContainText('100,00 L ·');
  await expect(own.first()).toContainText('factură în așteptare');
  await expectPageFreeOf(titular, forbiddenForA().text);
  await titularContext.close();
});
