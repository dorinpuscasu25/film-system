import { defineConfig, devices } from '@playwright/test';
import path from 'node:path';
import { ADMIN_DIR, API_DIR, adminURL, apiURL, isLocal, localApiEnv, ports, target } from './support/env';
import { storageState } from './support/auth';

/**
 * E2E_TARGET=local (default): starts its own API on :8100 (SQLite in e2e/.tmp, mail to a file) and
 * the admin panel on :5180, so a developer's own servers and database are never touched.
 * E2E_TARGET=staging|production: runs against E2E_ADMIN_URL / E2E_API_URL (see README).
 */
export default defineConfig({
  testDir: './tests',
  outputDir: './test-results',
  globalSetup: './support/global-setup.ts',
  // One worker: the scenarios share one seeded database and read one mailbox.
  workers: 1,
  fullyParallel: false,
  retries: 0,
  timeout: 60_000,
  expect: { timeout: 10_000 },
  reporter: [['list'], ['html', { open: 'never', outputFolder: 'playwright-report' }]],
  use: {
    baseURL: adminURL,
    locale: 'ro-RO',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
    extraHTTPHeaders: { Accept: 'application/json' },
  },
  metadata: { target, adminURL, apiURL },
  projects: [
    { name: 'setup', testMatch: /auth\.setup\.ts/ },
    {
      name: 'titular',
      testMatch: /titular-.*\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'], storageState: storageState.producer },
    },
    {
      name: 'flows',
      testMatch: /(invitation|monthly-report|admin-settlement)\.spec\.ts/,
      dependencies: ['setup'],
      use: { ...devices['Desktop Chrome'] },
    },
  ],
  webServer: isLocal
    ? [
        {
          // php -S directly: `artisan serve` drops most environment variables, and these must reach the app.
          command: `php -S 127.0.0.1:${ports.api} ${path.join(API_DIR, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php')}`,
          cwd: path.join(API_DIR, 'public'),
          env: localApiEnv(),
          url: `http://127.0.0.1:${ports.api}/up`,
          reuseExistingServer: false,
          timeout: 60_000,
          stdout: 'ignore',
          stderr: 'ignore',
        },
        {
          command: `npm run dev -- --port ${ports.admin} --strictPort`,
          cwd: ADMIN_DIR,
          env: { VITE_API_URL: apiURL },
          url: adminURL,
          reuseExistingServer: false,
          timeout: 120_000,
          stdout: 'ignore',
          stderr: 'pipe',
        },
      ]
    : undefined,
});
