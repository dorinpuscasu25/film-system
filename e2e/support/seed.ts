import { existsSync, readFileSync } from 'node:fs';
import { manifestPath } from './env';

/** What `php artisan e2e:seed-titular --output=…` wrote (see film.md-admin-api/app/Console/Commands/E2eSeedTitular.php). */
export interface SeedHolder {
  id: number;
  code: string;
  name: string;
  email?: string;
  film?: { id: number; slug: string; title: string };
  offers?: { id: number; name: string; price_amount: number }[];
  statement?: { current_net: number; total: number; available: number };
}

export interface SeedManifest {
  environment: string;
  month: string;
  password: string;
  admin: { email: string } | null;
  producer: { email: string; id: number };
  holders: { A: SeedHolder; B: SeedHolder; C: SeedHolder };
  buyer: { email: string; name: string; id: number } | null;
}

let cached: SeedManifest | null = null;

export function seed(): SeedManifest {
  if (cached) return cached;
  if (!existsSync(manifestPath)) {
    throw new Error(`Seed manifest missing at ${manifestPath}. Locally the global setup writes it; elsewhere set E2E_SEED_MANIFEST (see README).`);
  }
  const manifest = JSON.parse(readFileSync(manifestPath, 'utf8')) as SeedManifest;
  // A separate password for the seeded logins may be given without editing the manifest.
  if (process.env.E2E_PASSWORD) manifest.password = process.env.E2E_PASSWORD;
  cached = manifest;
  return manifest;
}

/** The admin login: E2E_ADMIN_EMAIL / E2E_ADMIN_PASSWORD (a real admin on staging), else the seeded one. */
export function adminCredentials(): { email: string; password: string } | null {
  if (process.env.E2E_ADMIN_EMAIL && process.env.E2E_ADMIN_PASSWORD) {
    return { email: process.env.E2E_ADMIN_EMAIL, password: process.env.E2E_ADMIN_PASSWORD };
  }
  const manifest = seed();
  return manifest.admin ? { email: manifest.admin.email, password: manifest.password } : null;
}

/** "166,67 MDL" — how the admin and the emails print an amount. */
export function mdl(value: number): string {
  const [whole, cents] = value.toFixed(2).split('.');
  return `${whole.replace(/\B(?=(\d{3})+(?!\d))/g, '.')},${cents} MDL`;
}
