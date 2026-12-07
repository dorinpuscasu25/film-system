import { expect, type APIRequestContext, type Page } from '@playwright/test';
import path from 'node:path';
import { E2E_DIR, TMP_DIR, apiURL, isLocal } from './env';
import { loginCodeFrom, mailbox } from './mail';

export const TOKEN_KEY = 'film_admin_access_token';

const stateDir = isLocal ? TMP_DIR : path.join(E2E_DIR, '.auth');
export const storageState = {
  producer: path.join(stateDir, 'state-producer.json'),
  admin: path.join(stateDir, 'state-admin.json'),
};

/** Signs in through the real login screen, including the emailed 6-digit code. */
export async function loginThroughUi(page: Page, email: string, password: string): Promise<void> {
  await page.goto('/');
  await page.getByPlaceholder('name@example.com').fill(email);
  await page.getByPlaceholder('Parolă').fill(password);
  const mark = await mailbox.mark();
  await page.getByRole('button', { name: 'Intră cu email' }).click();

  const codeInput = page.getByPlaceholder('000000');
  const outcome = await Promise.race([
    codeInput.waitFor().then(() => 'code' as const),
    page.waitForFunction((key) => Boolean(localStorage.getItem(key)), TOKEN_KEY).then(() => 'in' as const),
  ]);
  if (outcome === 'code') {
    const mail = await mailbox.waitFor({ to: email, after: mark, subject: /cod|code|код/i });
    await codeInput.fill(loginCodeFrom(mail));
    await page.getByRole('button', { name: 'Confirmă codul' }).click();
  }
  await expect.poll(() => page.evaluate((key) => localStorage.getItem(key), TOKEN_KEY), { timeout: 15_000 }).toBeTruthy();
}

/** An API token for direct calls, through the same login + emailed code steps. */
export async function apiToken(request: APIRequestContext, email: string, password: string): Promise<string> {
  const mark = await mailbox.mark();
  const login = await request.post(`${apiURL}/auth/login`, { data: { email, password, app: 'admin' } });
  expect(login.status(), await login.text()).toBe(200);
  let body = await login.json();
  if (!body.token && body.challenge_token) {
    const mail = await mailbox.waitFor({ to: email, after: mark, subject: /cod|code|код/i });
    const verify = await request.post(`${apiURL}/auth/login/verify`, {
      data: { challenge_token: body.challenge_token, code: loginCodeFrom(mail) },
    });
    expect(verify.status(), await verify.text()).toBe(200);
    body = await verify.json();
  }
  expect(body.token, 'login returned no token').toBeTruthy();
  return body.token as string;
}

/** The token the signed-in page holds (the browser's own session). */
export async function pageToken(page: Page): Promise<string> {
  const token = await page.evaluate((key) => localStorage.getItem(key), TOKEN_KEY);
  if (!token) throw new Error('The page is not signed in');
  return token;
}

/** Calls the API with the page's session, as the admin panel does. */
export async function apiAs(page: Page, method: 'GET' | 'POST', route: string, data?: unknown) {
  const token = await pageToken(page);
  return page.request.fetch(`${apiURL}${route}`, {
    method,
    headers: { Authorization: `Bearer ${token}`, Accept: 'application/json' },
    data,
  });
}
