import { expect, test, type Page } from '@playwright/test';

async function mockStorefront(page: Page, owned = false, refusePlayback = true) {
  await page.addInitScript(() => {
    localStorage.setItem('filmoteca_maintenance_access', 'true');
    localStorage.setItem('film_auth_token', 'mock-viewer');
    localStorage.setItem('storefront_locale', 'ro');
  });
  const user = { id: 999, name: 'Viewer', email: 'viewer@example.test', preferred_locale: 'ro', profiles: [{ id: 1, name: 'Viewer', is_default: true }] };
  const movie = { id: '999', slug: 'rental-qa', type: 'movie', title: 'Filmul de test', original_title: 'Filmul de test', lowest_price: 49, currency: 'MDL', offers: [{ id: '999', name: '48 ore Full HD', offer_type: 'rental', quality: 'Full HD', price_amount: 49, currency: 'MDL', rental_hours: 48 }] };
  let purchased = owned;
  let playbackRequests = 0;
  let played = false;
  await page.route('**/api/v1/**', async (route) => {
    const url = new URL(route.request().url());
    let body: unknown = { items: [], menus: [], menu: null };
    let status = 200;
    if (url.pathname.endsWith('/auth/me')) body = { user };
    else if (url.pathname.endsWith('/storefront/account')) body = {
      user, wallet: { balance_amount: 500, currency: 'MDL' }, transactions: [],
      library: purchased ? [{ id: 1, content_id: 999, content_slug: 'rental-qa', content_title: movie.title, access_type: 'rental', quality: 'Full HD', currency: 'MDL', price_amount: 49, is_active: true, expires_at: null, activation_deadline_at: new Date(Date.now() + 30 * 86400000).toISOString() }] : [],
    };
    else if (url.pathname.endsWith('/public/content/rental-qa')) body = movie;
    else if (url.pathname.endsWith('/offers/999/purchase')) { purchased = true; body = { already_owned: false }; }
    else if (url.pathname.endsWith('/rental-qa/playback')) {
      playbackRequests++;
      body = { content: movie, playback: { url: 'http://127.0.0.1:5197/mock-video.mp4', quality: 'Full HD', is_lifetime: false, session_token: 'session-qa' } };
    } else if (url.pathname.endsWith('/tracking/watch-progress')) {
      const event = route.request().postDataJSON().event_type;
      if (event === 'play') { played = true; status = refusePlayback ? 409 : 200; body = refusePlayback ? { code: 'concurrent_playback', message: 'Contul redă deja un film pe alt dispozitiv.' } : { session: { id: 1, status: 'started', expires_at: new Date(Date.now() + 48 * 3600000).toISOString() } }; }
      else body = { session: { id: 1, status: event, watch_time_seconds: 0, max_position_seconds: 0 } };
    } else if (url.pathname.endsWith('/reviews')) body = { items: [], summary: { count: 0, average_rating: 0 } };
    await route.fulfill({ status, json: body });
  });
  return { requests: () => playbackRequests, played: () => played };
}

test('purchase explains deferred access and stays on the detail page', async ({ page }) => {
  const state = await mockStorefront(page);
  await page.goto('http://127.0.0.1:5197/movie/rental-qa');
  await page.getByRole('button', { name: /Cumpără acces/ }).click();
  await expect(page.getByText('Cumpără acum. Privește când vrei.', { exact: true })).toBeVisible();
  await expect(page.getByText(/Ai 30 de zile de la cumpărare/)).toBeVisible();
  await page.getByRole('button', { name: /Confirmă/ }).click();
  await page.getByRole('radio', { name: 'În Republica Moldova', exact: true }).click();
  await page.getByRole('button', { name: /Confirmă/ }).last().click();
  await expect(page.getByRole('button', { name: 'Vizionează acum', exact: true })).toBeVisible();
  await expect(page).toHaveURL(/\/movie\/rental-qa$/);
  expect(state.requests()).toBe(0);
});

test('an explicit server refusal removes the playing media', async ({ page }) => {
  const state = await mockStorefront(page, true);
  await page.goto('http://127.0.0.1:5197/watch/rental-qa');
  const video = page.locator('video');
  await expect(video).toBeAttached();
  // A failed/stalled preload must not start the purchased viewing period.
  expect(state.played()).toBe(false);
  await video.dispatchEvent('playing');
  await expect(page.getByText('Contul redă deja un film pe alt dispozitiv.', { exact: true })).toBeVisible();
  await expect(video).toHaveCount(0);
});


test('playback stops when access verification stays offline', async ({ page }) => {
  await page.clock.install();
  await mockStorefront(page, true, false);
  await page.goto('http://127.0.0.1:5197/watch/rental-qa');
  const video = page.locator('video');
  await expect(video).toBeAttached();
  const response = page.waitForResponse((res) => res.url().includes('/tracking/watch-progress') && res.request().postDataJSON().event_type === 'play');
  await video.dispatchEvent('playing');
  await response;
  await page.route('**/api/v1/storefront/tracking/watch-progress', (route) => route.abort());
  await page.clock.fastForward(90_000);
  await expect(page.getByText('Conexiunea pentru verificarea accesului s-a întrerupt. Încearcă din nou.', { exact: true })).toBeVisible();
  await expect(video).toHaveCount(0);
});
