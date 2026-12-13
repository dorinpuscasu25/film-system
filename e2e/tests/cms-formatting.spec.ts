import { expect, test } from '@playwright/test';

const cards = '<div class="cms-cards"><div class="cms-card"><h2>Start</h2><p style="color:#d4af37">Full HD</p></div><div class="cms-card cms-card-gold"><h2>Premium</h2><p>4K</p></div></div>';
const content = '<div class="cms-callout"><p class="cms-gold">Cumpără acum. Privește când vrei.</p></div><p>[[price-plans]]</p>' + cards;

test('CKEditor preserves formatting and saves edits with source mode open', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('film_admin_access_token', 'mock-cms-qa'));
  let saved: { content: { ro: string } } | undefined;
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    if (url.pathname.endsWith('/auth/me')) {
      return route.fulfill({ json: { user: {
        id: 1, name: 'CMS QA', email: 'qa@example.test', roles: [],
        permission_codes: ['cms.view', 'cms.edit'], admin_panel_access: true,
        assigned_contents: [], assigned_content_ids: [], wallet: {}, content_scope_assigned: false,
      } } });
    }
    if (route.request().method() === 'PATCH') saved = route.request().postDataJSON();
    return route.fulfill({ json: { page: {
      id: 999, status: 'published', title_translations: { ro: 'Prețuri' },
      slug_translations: { ro: 'preturi' }, content_translations: saved?.content ?? { ro: content },
    }, options: {} } });
  });
  await page.goto('http://127.0.0.1:5196/cms/999');
  const editor = page.locator('.ck-editor__editable');
  await expect(editor).toBeVisible();
  await expect(editor).toHaveCSS('background-color', 'rgb(10, 10, 15)');
  await expect(editor.locator('.cms-gold')).toHaveCSS('color', 'rgb(243, 201, 105)');
  await page.getByRole('button', { name: 'Source', exact: true }).click();
  const source = page.locator('.ck-source-editing-area textarea');
  for (const expected of ['cms-cards', 'cms-card-gold', 'color:#d4af37', '[[price-plans]]']) {
    await expect(source).toHaveValue(new RegExp(expected.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')));
  }
  await source.fill(content.replace('Full HD', 'Full HD din sursă'));
  const savedResponse = page.waitForResponse((response) => response.request().method() === 'PATCH');
  await page.getByRole('button', { name: 'Salvează pagina' }).click();
  await savedResponse;
  expect(saved?.content.ro).toContain('Full HD din sursă');
  expect(saved?.content.ro).toContain('[[price-plans]]');

  await source.fill(content.replace('Full HD', 'Modificare înainte de SEO'));
  await page.getByRole('tab', { name: 'SEO', exact: true }).click();
  await page.getByRole('tab', { name: 'DATA', exact: true }).click();
  await expect(page.locator('.ck-editor__editable')).toContainText('Modificare înainte de SEO');
});

test('CMS colors, cards and tables work on desktop and narrow phones', async ({ page }) => {
  await page.addInitScript(() => localStorage.setItem('filmoteca_maintenance_access', 'true'));
  const table = '<section class="cms-pricing"><div class="cms-table-scroll"><table><caption>Tarife</caption><thead><tr><th>Plan</th><th>Calitate</th><th>Durată</th><th>Preț</th></tr></thead><tbody><tr><th>Start</th><td>Full HD</td><td>24 ore</td><td class="cms-price">49 MDL</td></tr></tbody></table></div></section>';
  await page.route('**/api/v1/**', async (route) => route.fulfill({ json: route.request().url().includes('/public/pages/')
    ? { id: 999, title: 'Prețuri', content: content.replace('<p>[[price-plans]]</p>', table) + '<script>window.cmsXss=true</script><img src="x" onerror="window.cmsXss=true">' }
    : { items: [], menus: [], menu: null },
  }));
  for (const width of [1280, 390, 320]) {
    await page.setViewportSize({ width, height: 900 });
    await page.goto('http://127.0.0.1:5197/page/preturi');
    const body = page.locator('.cms-body');
    await expect(body.locator('table')).toBeVisible();
    await expect(body.locator('.cms-gold')).toHaveCSS('color', 'rgb(243, 201, 105)');
    await expect(body.locator('.cms-card p').first()).toHaveCSS('color', 'rgb(212, 175, 55)');
    await expect(body.locator('.cms-cards')).toHaveCSS('display', 'grid');
    await expect(body.locator('script, [onerror]')).toHaveCount(0);
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
    expect(await page.evaluate(() => 'cmsXss' in window)).toBe(false);
    if (width < 640) {
      expect(await body.locator('.cms-table-scroll').evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
      const first = await body.locator('.cms-card').first().boundingBox();
      const second = await body.locator('.cms-card').last().boundingBox();
      expect(second!.y).toBeGreaterThan(first!.y);
    }
  }
});
