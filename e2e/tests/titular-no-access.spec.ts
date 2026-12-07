import { expect, test } from '@playwright/test';
import { apiAs } from '../support/auth';
import { seed } from '../support/seed';

/** Titular A has no way into users, payments, settings or other titulari — not in the menu, not by URL, not by API. */
const m = seed();

const adminOnlyPages = ['/users', '/creators', '/roles', '/settings', '/billing', '/prices', '/price-plans', '/coupons', '/geo-stats', '/cms', '/menus', '/home-curation', '/backups', '/moderation', '/taxonomies', '/media'];

test('the menu offers only the titular screens', async ({ page }) => {
  await page.goto('/dashboard');
  const nav = page.getByRole('navigation');
  await expect(nav.getByRole('button', { name: 'Raportare' })).toBeVisible();
  await expect(nav.getByRole('button', { name: 'Filme' })).toBeVisible();
  for (const label of ['Utilizatori', 'Titulari', 'Roluri', 'Setări', 'Costuri & venituri', 'Setări prețuri', 'Cupoane', 'Distribuție geografică', 'Taxonomii']) {
    await expect(nav.getByRole('button', { name: label, exact: true }), `menu shows "${label}"`).toHaveCount(0);
  }
  await expect(page.getByText('Titular', { exact: true })).toBeVisible();
});

for (const path of adminOnlyPages) {
  test(`opening ${path} by URL lands back on the dashboard`, async ({ page }) => {
    await page.goto(path);
    await expect(page).toHaveURL(/\/dashboard$/);
  });
}

test('the admin-only API refuses titular A', async ({ page }) => {
  await page.goto('/dashboard');
  const forbidden: [string, 'GET' | 'POST', unknown?][] = [
    ['/admin/users', 'GET'],
    ['/admin/roles', 'GET'],
    ['/admin/content-creators', 'GET'],
    [`/admin/content-creators/${m.holders.B.id}/statements`, 'GET'],
    ['/admin/payments/top-ups', 'GET'],
    ['/admin/accounting/transactions', 'GET'],
    ['/admin/financial-summary', 'GET'],
    ['/admin/cost-settings', 'GET'],
    ['/admin/geo-stats', 'GET'],
    ['/admin/exports', 'GET'],
    ['/admin/platform-settings', 'GET'],
    ['/admin/backups', 'GET'],
    ['/admin/audit-logs', 'GET'],
    ['/admin/reporting/profiles', 'GET'],
    ['/admin/coupons', 'GET'],
    // Changes: none of them may go through.
    ['/admin/users/invite', 'POST', { email: 'intruder@example.com', role_ids: [] }],
    ['/admin/reporting/payouts', 'POST', { content_creator_id: m.holders.A.id, month: m.month, amount: 1, paid_at: '2026-01-01' }],
    [`/admin/reporting/periods/${m.month}/close`, 'POST'],
    ['/admin/reporting/holders', 'POST', {}],
    ['/admin/content', 'POST', {}],
  ];
  for (const [route, method, data] of forbidden) {
    const response = await apiAs(page, method, route, data);
    expect(response.status(), `${method} ${route} answered ${response.status()}`).toBe(403);
  }
});

test('as a Titular, A can also use the storefront like a client', async ({ page }) => {
  await page.goto('/dashboard');
  for (const route of ['/storefront/account', '/storefront/continue-watching']) {
    const response = await apiAs(page, 'GET', route);
    expect(response.status(), `GET ${route} answered ${response.status()}`).toBe(200);
  }
});
