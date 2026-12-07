import { expect, test } from '@playwright/test';
import { randomBytes } from 'node:crypto';
import { apiURL, mayMutate } from '../support/env';
import { storageState, TOKEN_KEY } from '../support/auth';
import { acceptLinkFrom, mailbox } from '../support/mail';
import { adminCredentials, seed } from '../support/seed';

/**
 * Admin invites a new titular by email → the email's accept link → the titular sets a password →
 * lands in the scoped portal (role Titular, no films, no admin screens).
 */
const m = seed();
const C = m.holders.C;

test.skip(!mayMutate, 'Sends a real invitation: not run in production');
test.skip(adminCredentials() === null, 'Needs an admin login');

test('admin invites titular C, who accepts and lands in the scoped portal', async ({ browser }) => {
  const domain = m.producer.email.split('@')[1];
  const email = `e2e-invite-${Date.now()}@${domain}`;
  // A fresh strong password for the new account; it lives only for this run.
  const password = `Inv-${randomBytes(9).toString('base64url')}-9a!`;

  // --- admin side: Titulari → C → access → send invitation
  const adminContext = await browser.newContext({ storageState: storageState.admin });
  const admin = await adminContext.newPage();
  await admin.goto('/creators');
  const row = admin.getByRole('row').filter({ hasText: C.name });
  await expect(row).toContainText('Fără cont');
  await row.getByRole('button', { name: 'Editează' }).click();

  const mark = await mailbox.mark();
  const invitationField = admin.getByPlaceholder('nume@companie.md');
  if (!(await invitationField.isVisible())) {
    await admin.getByText('Creează cont și trimite invitație').first().click();
  }
  await invitationField.fill(email);
  await admin.getByRole('button', { name: 'Trimite invitația' }).click();
  await expect(admin.getByText(`a plecat pe ${email}`)).toBeVisible();

  const mail = await mailbox.waitFor({ to: email, after: mark, subject: /invitation/i });
  const link = acceptLinkFrom(mail);
  expect(new URL(link).pathname).toBe('/accept-invite');

  // --- the titular, in a browser with no session
  const titularContext = await browser.newContext();
  const titular = await titularContext.newPage();
  // The link points at the admin URL the API knows; open the same path on the admin under test.
  await titular.goto(new URL(link).pathname + new URL(link).search);
  await expect(titular.getByRole('heading', { name: 'Acceptă invitația' })).toBeVisible();
  await expect(titular.getByText(email)).toBeVisible();
  await expect(titular.getByText('Titular')).toBeVisible();
  await titular.getByPlaceholder('Nume').fill('E2E Titular C (persoana)');
  await titular.getByPlaceholder('Parolă nouă').fill(password);
  await titular.getByPlaceholder('Confirmă parola').fill(password);
  await titular.getByRole('button', { name: 'Creează contul' }).click();

  await expect(titular).toHaveURL(/\/dashboard$/);
  await expect(titular.getByText('Vezi exclusiv datele filmelor care ți-au fost atribuite.')).toBeVisible();
  await expect(titular.getByText('Titular', { exact: true })).toBeVisible();
  const nav = titular.getByRole('navigation');
  for (const label of ['Utilizatori', 'Titulari', 'Costuri & venituri']) {
    await expect(nav.getByRole('button', { name: label, exact: true })).toHaveCount(0);
  }

  // C has no films: an empty catalog, and A's film is refused.
  await titular.goto('/movies');
  await expect(titular.getByRole('row').filter({ hasText: /E2E Film Titular/ })).toHaveCount(0);
  const token = await titular.evaluate((key) => localStorage.getItem(key), TOKEN_KEY);
  const headers = { Authorization: `Bearer ${token}`, Accept: 'application/json' };
  const list = await titular.request.get(`${apiURL}/admin/content`, { headers });
  expect((await list.json()).items).toEqual([]);
  expect((await titular.request.get(`${apiURL}/admin/content/${m.holders.A.film!.id}`, { headers })).status()).toBe(403);

  // The link is single-use.
  const again = await titularContext.newPage();
  await again.goto(new URL(link).pathname + new URL(link).search);
  await expect(again.getByRole('button', { name: 'Creează contul' })).toHaveCount(0);

  // --- back on the admin side, C is now linked to that account
  await admin.goto('/creators');
  await expect(admin.getByRole('row').filter({ hasText: C.name })).toContainText(email);

  await adminContext.close();
  await titularContext.close();
});
