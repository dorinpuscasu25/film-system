import { randomBytes } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

/**
 * Where the suite runs, chosen with E2E_TARGET:
 *   local (default)  starts its own API (:8100, own SQLite DB) and admin (:5180), seeds them,
 *                    reads emails from the API's mail log and runs artisan commands itself;
 *   staging          an existing deployment: E2E_ADMIN_URL, E2E_API_URL, E2E_SEED_MANIFEST,
 *                    MAILPIT_URL (login codes), optional E2E_ARTISAN (to run artisan there);
 *   production       like staging, but only the read-only scope checks run (see README).
 */
export type Target = 'local' | 'staging' | 'production';

export const E2E_DIR = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
export const REPO_DIR = path.resolve(E2E_DIR, '..');
export const API_DIR = path.join(REPO_DIR, 'film.md-admin-api');
export const ADMIN_DIR = path.join(REPO_DIR, 'film.md-admin');
export const TMP_DIR = path.join(E2E_DIR, '.tmp');

export const target: Target = (() => {
  const value = (process.env.E2E_TARGET ?? 'local').toLowerCase();
  if (value !== 'local' && value !== 'staging' && value !== 'production') {
    throw new Error(`E2E_TARGET must be local, staging or production, not "${value}"`);
  }
  return value;
})();

export const isLocal = target === 'local';
/** Scenarios that change data (invitations, closing a month, payouts, sending reports) never run in production. */
export const mayMutate = target !== 'production';

const LOCAL_API_PORT = Number(process.env.E2E_API_PORT ?? 8100);
const LOCAL_ADMIN_PORT = Number(process.env.E2E_ADMIN_PORT ?? 5180);

function required(name: string): string {
  const value = process.env[name];
  if (!value) {
    throw new Error(`${name} is required when E2E_TARGET=${target} (see e2e/README.md)`);
  }
  return value.replace(/\/+$/, '');
}

export const adminURL = isLocal ? `http://localhost:${LOCAL_ADMIN_PORT}` : required('E2E_ADMIN_URL');
/** Base of the JSON API, ending in /api/v1. */
export const apiURL = isLocal ? `http://127.0.0.1:${LOCAL_API_PORT}/api/v1` : required('E2E_API_URL');

export const manifestPath = isLocal
  ? path.join(TMP_DIR, 'seed.json')
  : path.resolve(process.env.E2E_SEED_MANIFEST ?? path.join(E2E_DIR, '.auth', 'seed.json'));

export const mailLogPath = path.join(TMP_DIR, 'mail.log');

/** A stable APP_KEY for the local API, kept in .tmp (never a committed secret). */
function localAppKey(): string {
  const file = path.join(TMP_DIR, 'app-key');
  mkdirSync(TMP_DIR, { recursive: true });
  if (!existsSync(file)) {
    writeFileSync(file, `base64:${randomBytes(32).toString('base64')}`, { mode: 0o600 });
  }
  return readFileSync(file, 'utf8').trim();
}

/** Environment of the local API: everything in .tmp, mail written to a file, no outside services. */
export function localApiEnv(): Record<string, string> {
  return {
    PATH: process.env.PATH ?? '',
    HOME: process.env.HOME ?? '',
    APP_ENV: 'local',
    APP_DEBUG: 'true',
    APP_KEY: localAppKey(),
    APP_URL: `http://127.0.0.1:${LOCAL_API_PORT}`,
    ADMIN_FRONTEND_URL: adminURL,
    DB_CONNECTION: 'sqlite',
    DB_URL: '',
    DB_DATABASE: path.join(TMP_DIR, 'db.sqlite'),
    ANALYTICS_DB_CONNECTION: 'sqlite',
    ANALYTICS_DB_DATABASE: path.join(TMP_DIR, 'analytics.sqlite'),
    CACHE_STORE: 'database',
    SESSION_DRIVER: 'array',
    QUEUE_CONNECTION: 'sync',
    MAIL_MAILER: 'log',
    MAIL_LOG_CHANNEL: 'mail',
    MAIL_LOG_PATH: mailLogPath,
    MAIL_FROM_ADDRESS: 'e2e@filmoteca.test',
    LOG_CHANNEL: 'single',
    SEARCH_DRIVER: 'database',
    BROADCAST_CONNECTION: 'null',
    PULSE_ENABLED: 'false',
    TELESCOPE_ENABLED: 'false',
    NIGHTWATCH_ENABLED: 'false',
    // The admin login sends an emailed code to staff accounts, as in production; the suite reads it.
    AUTH_EMAIL_2FA: 'staff',
    PHP_CLI_SERVER_WORKERS: '4',
  };
}

export const ports = { api: LOCAL_API_PORT, admin: LOCAL_ADMIN_PORT };
