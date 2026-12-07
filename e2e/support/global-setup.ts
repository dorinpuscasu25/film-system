import { execFileSync } from 'node:child_process';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import path from 'node:path';
import { API_DIR, TMP_DIR, isLocal, localApiEnv, mailLogPath, manifestPath } from './env';
import { seed } from './seed';

function php(args: string[]): string {
  return execFileSync('php', ['artisan', ...args, '--no-interaction'], {
    cwd: API_DIR,
    env: localApiEnv(),
    encoding: 'utf8',
    timeout: 300_000,
  });
}

/**
 * Locally: a fresh database of its own (never the developer's), the standard seeders, then the
 * e2e seed — twice, to prove it is idempotent. Elsewhere: only checks the manifest is readable.
 */
export default async function globalSetup(): Promise<void> {
  if (!isLocal) {
    seed();
    return;
  }

  mkdirSync(TMP_DIR, { recursive: true });
  for (const file of ['db.sqlite', 'analytics.sqlite']) {
    writeFileSync(path.join(TMP_DIR, file), '');
  }
  writeFileSync(mailLogPath, '');

  php(['migrate:fresh', '--seed', '--force']);
  php(['e2e:seed-titular', `--output=${manifestPath}`]);
  const first = readFileSync(manifestPath, 'utf8');
  php(['e2e:seed-titular', `--output=${manifestPath}`]);
  const second = readFileSync(manifestPath, 'utf8');

  const stable = (json: string) => {
    const { generated_at: _g, password: _p, ...rest } = JSON.parse(json);
    return JSON.stringify(rest);
  };
  if (stable(first) !== stable(second)) {
    throw new Error('e2e:seed-titular is not idempotent: a second run changed the seeded data.\n' + first + '\n' + second);
  }
}
