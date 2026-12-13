import { defineConfig } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');

// Isolated browser regressions: API responses are mocked; no database or account is used.
export default defineConfig({
  testDir: './tests',
  testMatch: 'cms-formatting.spec.ts',
  workers: 1,
  use: { headless: true, screenshot: 'only-on-failure' },
  webServer: [
    {
      command: 'npx vite --host 127.0.0.1 --port 5196 --strictPort',
      cwd: path.join(root, 'film.md-admin'),
      url: 'http://127.0.0.1:5196',
    },
    {
      command: 'npx vite --host 127.0.0.1 --port 5197 --strictPort',
      cwd: path.join(root, 'film.md-client'),
      url: 'http://127.0.0.1:5197',
    },
  ],
});
