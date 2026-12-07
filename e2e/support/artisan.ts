import { execFileSync } from 'node:child_process';
import { API_DIR, isLocal, localApiEnv } from './env';

/**
 * Runs an artisan command against the API under test:
 *   - local: `php artisan …` in film.md-admin-api with the e2e environment;
 *   - elsewhere: the command in E2E_ARTISAN, e.g. "ssh staging docker exec film-md-admin-api php artisan".
 * Tests that need it skip when canRunArtisan() is false.
 */
export function canRunArtisan(): boolean {
  return isLocal || Boolean(process.env.E2E_ARTISAN);
}

export function artisan(args: string[]): string {
  if (isLocal) {
    return execFileSync('php', ['artisan', ...args, '--no-interaction'], {
      cwd: API_DIR,
      env: localApiEnv(),
      encoding: 'utf8',
      timeout: 120_000,
    });
  }
  const prefix = process.env.E2E_ARTISAN;
  if (!prefix) throw new Error('E2E_ARTISAN is not set');
  const [command, ...rest] = prefix.split(/\s+/).filter(Boolean);
  return execFileSync(command, [...rest, ...args, '--no-interaction'], { encoding: 'utf8', timeout: 120_000 });
}
