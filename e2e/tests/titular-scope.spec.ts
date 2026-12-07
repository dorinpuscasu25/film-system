import { expect, test } from '@playwright/test';
import { apiAs } from '../support/auth';
import { expectJsonFreeOf, expectPageFreeOf, forbiddenForA, showSeedMonth } from '../support/scope';
import { seed } from '../support/seed';

/**
 * Signed in as titular A (login with role Titular, linked to titular A): only film A, only A's sales,
 * never B, never the buyer, never platform or wallet totals — in the screens and in the API behind them.
 */
const m = seed();
const A = m.holders.A;
const B = m.holders.B;
const hasSales = m.buyer !== null;

test.describe('titular A sees only its own film', () => {
  test('the film list shows film A and nothing else', async ({ page }) => {
    await page.goto('/movies');
    const rows = page.getByRole('row').filter({ hasText: /E2E Film Titular/ });
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(A.film!.title);
    await expect(page.getByText('Afișezi 1 până la 1 din 1 rezultate')).toBeVisible();
    await expectPageFreeOf(page, [B.film!.title]);

    const list = await apiAs(page, 'GET', '/admin/content');
    expect(list.status()).toBe(200);
    const items = (await list.json()).items as { id: number }[];
    expect(items.map((item) => item.id)).toEqual([A.film!.id]);
  });

  test('film A opens', async ({ page }) => {
    await page.goto(`/movies/${A.film!.id}`);
    await expect(page.getByText('Nu ai acces la acest film.')).toHaveCount(0);
    await expect(page.locator('main input').first()).toBeVisible();
    expect((await apiAs(page, 'GET', `/admin/content/${A.film!.id}`)).status()).toBe(200);
  });

  test('film B by URL is refused by the API, not just hidden', async ({ page }) => {
    const refused = page.waitForResponse((r) => r.url().endsWith(`/admin/content/${B.film!.id}`));
    await page.goto(`/movies/${B.film!.id}`);
    expect((await refused).status()).toBe(403);
    await expect(page.getByText('Nu ai acces la acest film.')).toBeVisible();
    await expectPageFreeOf(page, [B.film!.title, B.film!.slug]);

    for (const route of [
      `/admin/content/${B.film!.id}`,
      `/admin/content/${B.film!.id}/financials`,
      `/admin/content/${B.film!.id}/subtitles`,
      `/admin/content/${B.film!.id}/availability`,
    ]) {
      const response = await apiAs(page, 'GET', route);
      expect([403, 404], `${route} answered ${response.status()}`).toContain(response.status());
      expectJsonFreeOf(await response.json().catch(() => ({})), [B.film!.title], route);
    }

    // This route does not bind {content}: it answers 200 with the titular's own scoped reviews, never B's.
    const reviews = await apiAs(page, 'GET', `/admin/content/${B.film!.id}/reviews`);
    if (reviews.status() === 200) {
      const items = ((await reviews.json()).items ?? []) as { content?: { id: number } }[];
      expect(items.filter((item) => item.content?.id === B.film!.id)).toEqual([]);
    } else {
      expect([403, 404]).toContain(reviews.status());
    }
  });
});

test.describe('titular A sees only its own sales', () => {
  test.skip(!hasSales, 'No seeded sales on this target (production: see the manual checklist)');

  test('dashboard: A sales only, no platform totals', async ({ page }) => {
    await page.goto('/dashboard');
    await expect(page.getByText('Vezi exclusiv datele filmelor care ți-au fost atribuite.')).toBeVisible();
    await showSeedMonth(page, 'Aplică filtrele');
    await expect(page.getByText('400,00 L').first()).toBeVisible();
    await expect(page.getByText('2 vânzări plătite')).toBeVisible();
    await expect(page.getByLabel('Film').locator('option')).toHaveText(['Toate filmele', A.film!.title]);
    await expectPageFreeOf(page, forbiddenForA().text);
  });

  test('reporting overview: A amounts only', async ({ page }) => {
    await page.goto('/reporting');
    await expect(page.getByText('fără date personale despre cumpărători')).toBeVisible();
    await showSeedMonth(page, 'Aplică');
    await expect(page.getByText('2 cumpărări').first()).toBeVisible();
    await expect(page.getByText('400,00 L').first()).toBeVisible();
    await expect(page.getByText('166,67 L').first()).toBeVisible();
    const filmRows = page.getByRole('row').filter({ hasText: /E2E Film Titular/ });
    await expect(filmRows).toHaveCount(1);
    await expect(filmRows.first()).toContainText(A.film!.title);
    await expectPageFreeOf(page, forbiddenForA().text);
  });

  test('reporting purchases: A purchases, no buyer identity', async ({ page }) => {
    await page.goto('/reporting');
    await showSeedMonth(page, 'Aplică');
    await page.getByRole('tab', { name: 'Cumpărări' }).click();
    await expect(page.getByText('Cumpărări detaliate')).toBeVisible();
    const rows = page.getByRole('row').filter({ hasText: A.film!.title });
    await expect(rows).toHaveCount(2);
    await expect(page.getByRole('row').filter({ hasText: '250,00 L' })).toContainText('104,17 L');
    await expect(page.getByRole('row').filter({ hasText: '150,00 L' })).toContainText('62,50 L');
    await expectPageFreeOf(page, forbiddenForA().text);
  });

  test('reporting settlements: only titular A', async ({ page }) => {
    await page.goto('/reporting');
    await page.getByRole('tab', { name: 'Plăți' }).click();
    await page.getByLabel('Luna raportului').fill(m.month);
    await expect(page.getByText(/Situația decontărilor/)).toBeVisible();
    const holderRows = page.getByRole('row').filter({ hasText: /E2E Titular/ });
    await expect(holderRows).toHaveCount(1);
    await expect(holderRows.first()).toContainText(A.name);
    await expect(holderRows.first()).toContainText('166,67 L');
    // A titular can look, never record or close.
    await expect(page.getByRole('button', { name: 'Marchează plătit' })).toHaveCount(0);
    await expect(page.getByRole('button', { name: 'Închide luna' })).toHaveCount(0);
    await expectPageFreeOf(page, forbiddenForA().text);
  });

  test('the reporting API answers with A data only', async ({ page }) => {
    await page.goto('/dashboard');
    const [y, mm] = m.month.split('-');
    const from = `${y}-${mm}-01`;
    const to = new Date(Date.UTC(Number(y), Number(mm), 0)).toISOString().slice(0, 10);
    const { json: forbidden } = forbiddenForA();
    const routes = [
      `/admin/reporting?from=${from}&to=${to}&market=all`,
      `/admin/reporting/commercial?from=${from}&to=${to}`,
      `/admin/finance/report?from=${from}&to=${to}`,
      `/admin/reporting/settlements?month=${m.month}`,
      `/admin/reporting/unvalidated`,
      `/admin/analytics?from=${from}&to=${to}&group_by=day`,
      `/admin/content/${A.film!.id}/financials`,
    ];
    for (const route of routes) {
      const response = await apiAs(page, 'GET', route);
      expect(response.status(), `${route}: ${response.status()}`).toBe(200);
      expectJsonFreeOf(await response.json(), forbidden, route);
    }

    const settlements = await (await apiAs(page, 'GET', `/admin/reporting/settlements?month=${m.month}`)).json();
    expect(settlements.statements.map((s: { holder: { id: number } }) => s.holder.id)).toEqual([A.id]);

    // Asking for B's film explicitly gives nothing of B.
    const forB = await apiAs(page, 'GET', `/admin/reporting?from=${from}&to=${to}&market=all&content_id=${B.film!.id}`);
    if (forB.status() === 200) {
      const body = await forB.json();
      expectJsonFreeOf(body, forbidden, 'reporting filtered on film B');
      expect(JSON.stringify(body)).not.toMatch(/"purchases":\s*[1-9]/);
    } else {
      expect([403, 404, 422]).toContain(forB.status());
    }
  });
});

test.describe('known gaps (fail until the API is fixed)', () => {
  test.skip(!hasSales, 'No seeded sales on this target');

  test('GET /admin/dashboard does not expose who bought A\'s film', async ({ page }) => {
    // Found by this suite: DashboardController returns recent_transactions / recent_sales with
    // user {id, name, email} for a scoped Titular account. The panel shows them only on Billing (closed to a
    // titular), but the API hands them out. Remove test.fail() once the API strips the buyer.
    test.fail(true, 'Dashboard API leaks buyer name/email to a titular (follow-up)');
    await page.goto('/dashboard');
    const response = await apiAs(page, 'GET', '/admin/dashboard?range=3months');
    expect(response.status()).toBe(200);
    expectJsonFreeOf(await response.json(), forbiddenForA().json, '/admin/dashboard');
  });
});
