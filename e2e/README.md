# E2E: the titular (rights-holder) portal

The platform has three roles: **Administrator** (the whole admin panel), **Client** (the storefront only)
and **Titular** (in the admin only its own films and what they earn; on the storefront, like a client).

Browser end-to-end tests, in [Playwright](https://playwright.dev), for what a rights holder ("titular",
role `Titular`) sees in the admin panel, and for the admin steps that feed it. They complement the API
feature tests in `film.md-admin-api/tests` (ProducerAccessApiTest, HolderAccessApiTest,
HolderReportIntegrityTest, RightsReportingApiTest, ReportingSettlementTest).

The apps' own builds are not touched: this folder has its own `package.json`.

## What is checked

| File | Signed in as | Checks |
|---|---|---|
| `tests/auth.setup.ts` | titular A, admin | Real login screen: password, then the 6-digit code from the email. |
| `tests/titular-scope.spec.ts` | titular A | Film list = film A only. Film B by URL → API 403 (not just hidden), its financials, subtitles and availability → 403. Dashboard, reporting overview, purchases and settlements show A's sales only (400,00 L gross, 166,67 L net), never titular B, B's film or amounts, the buyer's name or email, platform totals (490,00 / 204,17) or wallet totals. The reporting/analytics API responses behind those screens are scanned too. |
| `tests/titular-no-access.spec.ts` | titular A | No menu entries for users, titulari, roles, settings, billing…; those URLs bounce to the dashboard; the admin-only API answers 403 (reads and writes: invite users, record payouts, close a month, onboard titulari, create content). The same login can use the storefront API like a client. |
| `tests/invitation.spec.ts` | admin, then nobody | Admin invites titular C by email → link from the email → name + password → lands on the scoped dashboard with role Titular, sees no films, A's film is refused, the link cannot be used twice, and C shows as linked in Titulari. |
| `tests/admin-settlement.spec.ts` | admin, then titular A | Admin sees A and B in Decontări, records a 100 MDL payout to A, closes the month; titular A then sees its own statement, closed, with the payout, and still nothing of B. |
| `tests/monthly-report.spec.ts` | (artisan) | `reporting:send-monthly-reports <month> --force`: A receives exactly one report with its own amount, B exactly one with its own; neither mentions the other or the buyer. A second run without `--force` sends nothing. |

`titular-scope.spec.ts` also checks that `GET /api/v1/admin/dashboard` gives a titular its films' sales
without the buyer: `recent_transactions` / `recent_sales` carry `user: {id: null, name: null, email: null}`
and no wallet balance (this suite found that leak; the API now blanks the buyer for scoped accounts).

## The seed: `php artisan e2e:seed-titular`

In `film.md-admin-api`. Creates, through the same services as the admin screens (`RightsReportingService::onboardHolder`,
`HolderAccessService`, `RightsHolderService::syncFiscalProfile`, `StorefrontPurchaseService::purchase`):

- titular **A** and titular **B** (`E2E Titular A SRL`, `E2E Titular B SRL`), each with one published film
  (`E2E Film Titular A` with offers of 150 and 250 MDL, `E2E Film Titular B` with 90 MDL), a 50 % contract
  and a fiscal profile (PJ, not a VAT payer, payout threshold 0) from the start of the test month;
- a **login with role Titular linked to A** (`e2e-titular-a@<domain>`); B has no login, its report goes to its email;
- titular **C** with no account and no film, for the invitation scenario (reset on every run);
- a **buyer** (`e2e-buyer@<domain>`, `E2E Cumpărător Confidențial`) with wallet balance, who bought both
  of A's offers and B's offer on the 10th, 12th and 14th of the test month;
- outside production, an **admin login** (`e2e-admin@<domain>`).

It is idempotent: a second run leaves the same rows (the local run of the suite seeds twice and fails if
anything changed; `tests/Feature/Console/E2eSeedTitularCommandTest.php` checks it too).

| Option | |
|---|---|
| `--output=path.json` | Writes the accounts, ids, amounts and the password for Playwright (mode 0600). Never commit it. |
| `--password=…` | Password of every seeded login. Default: `E2E_PASSWORD`, else a random one (only in `--output`). |
| `--month=YYYY-MM` | Month of the test sales. Default: the previous month (the one the monthly report covers). |
| `--domain=…` | Email domain of the seeded accounts (default `e2e.filmoteca.test`, which never delivers). |
| `--producer-email=…` | Titular A's login/report email, e.g. a mailbox you can read in production. |
| `--actor=email` | Existing admin recorded as the author (required in production). |
| `--force` | Allow production. There it creates **no admin, no buyer, no sales**, and both films stay **drafts at 5 MDL**. |

## Running locally

Needs PHP with the API's `vendor/` installed (`composer install` in `film.md-admin-api`), the admin's
`node_modules` (`npm install` in `film.md-admin`) and Node 20+.

```bash
cd e2e
```

```bash
npm install
```

```bash
npx playwright install chromium
```

```bash
npx playwright test
```

The run starts **its own** servers and never uses the developer's ones or their database:

- API on `http://127.0.0.1:8100` (`php -S`, env from `support/env.ts`): SQLite in `e2e/.tmp/`, freshly
  migrated and seeded on every run (`migrate:fresh --seed`, then `e2e:seed-titular` twice), emails written
  as raw MIME to `e2e/.tmp/mail.log` (`MAIL_MAILER=log`, `MAIL_LOG_CHANNEL=mail`), email login codes on as
  in production (`AUTH_EMAIL_2FA=staff`);
- admin panel on `http://localhost:5180` (`npm run dev` in `film.md-admin` with `VITE_API_URL` pointing at it).

Ports 8100 and 5180 must be free (`E2E_API_PORT` / `E2E_ADMIN_PORT` change them). Useful commands:

```bash
npx playwright test tests/titular-scope.spec.ts
```

```bash
npx playwright test --headed --project=flows
```

```bash
npx playwright show-report
```

A failing test keeps its trace and screenshot in `test-results/` (`npx playwright show-trace <zip>`).

## Running against staging

Staging is a full deployment (`APP_ENV` not `production`) whose outgoing mail goes to a
[Mailpit](https://mailpit.axllent.org) the suite can read: the login codes and the invitation arrive by email.

1. On the staging API, seed and write the manifest:

   ```bash
   php artisan e2e:seed-titular --output=/tmp/e2e-seed.json
   ```

2. Copy that file to `e2e/.auth/seed.json` on your machine (git-ignored), then delete it on the server.
3. Run:

   ```bash
   E2E_TARGET=staging E2E_ADMIN_URL=https://admin.staging.example E2E_API_URL=https://api.staging.example/api/v1 MAILPIT_URL=https://mail.staging.example npx playwright test
   ```

Optional variables:

| Variable | |
|---|---|
| `E2E_SEED_MANIFEST` | Manifest path, if not `e2e/.auth/seed.json`. |
| `E2E_ARTISAN` | How to run artisan there, e.g. `ssh staging docker exec film-md-admin-api php artisan`. Without it the monthly-report test is skipped. |
| `E2E_ADMIN_EMAIL`, `E2E_ADMIN_PASSWORD` | Use this admin instead of the seeded one. |
| `E2E_PASSWORD` | Password of the seeded logins, if not the one in the manifest. |

Be aware that on staging the admin scenario **closes the test month** (reseed with another `--month`
to repeat it) and the monthly-report test emails **every active titular** of staging (to Mailpit).

`E2E_TARGET=production` exists for read-only runs (scope and no-access checks only; anything that
sends, closes or pays is skipped), but it needs titular A's login code from a mailbox the suite can
read. In practice production is accepted with the manual checklist below.

## Production acceptance checklist (manual, before launch)

Do it with two people if possible: one as admin, one as the test titular. Note times and amounts.

**Before**

- [ ] Latest API and admin deployed; `php artisan migrate --force` done; `php artisan security:audit` clean.
- [ ] Scheduler running: `reporting:sync` every 5 min, `reporting:send-monthly-reports` on the 5th, `reporting:payouts-due` on the 15th (`php artisan schedule:list`).
- [ ] `ADMIN_FRONTEND_URL` is the real admin URL (it goes into invitation and report emails); mail is delivered (send yourself a password reset).
- [ ] `REPORTING_ALERT_EMAILS` (or `PAYMENTS_ALERT_EMAILS`) set.

**Test titular**

- [ ] On the API server, create the test titulari with a mailbox you can read for A:

  ```bash
  php artisan e2e:seed-titular --force --actor=<your admin email> --producer-email=<your mailbox> --password=<a strong one-off password>
  ```

  It creates titulari A and B, two **draft** films at 5 MDL, and the login of titular A. No admin, buyer or sales.
- [ ] Sign in to the admin as titular A (password + emailed code). Menu shows only Tablou de bord, Raportare, Filme (and Review-uri / Reclame / Watch Parties). Filme lists only `E2E Film Titular A`; Utilizatori, Titulari, Setări are absent and their URLs bounce to the dashboard.
- [ ] Open `/movies/<id of E2E Film Titular B>`: "Nu ai acces la acest film." and nothing of B. In the browser dev tools the call to `/api/v1/admin/content/<id>` answered **403**.
- [ ] Open one real film's URL (`/movies/<id>`): same refusal.

**One real purchase**

- [ ] As admin, publish `E2E Film Titular A` (Filme → the film → Status: Publicat → save). Do not add it to the home page.
- [ ] On filmoteca.md, with a real customer account (not the titular's), top up the smallest amount by card and buy the 5 MDL offer of `E2E Film Titular A`.
- [ ] Set the film back to Status: Ciornă right away.
- [ ] Wait for `reporting:sync` (up to 5 minutes; or run `php artisan reporting:sync`).
- [ ] As titular A, Raportare → current month: 1 purchase of 5,00 L, the net share as expected (5 MDL incl. 20 % VAT at 50 % → 2,08 L); Cumpărări shows date, country, offer, amounts — **no buyer name or email**; Plăți shows only titular A. Nothing of B, nothing of other films, no platform totals.
- [ ] As admin, Raportare → Registru vânzări shows the same sale under titular A, calculated (not "nevalidat").

**Clean up**

- [ ] Return the test purchase: admin → Costuri & venituri → the purchase → Returnează (credits go back to the wallet), then refund the customer's card top-up from the payments (top-ups) list in Costuri & venituri, so the money goes back to the card. Check in Raportare that the sale shows as returned and the titular's net for it is 0.
- [ ] Do **not** close a month or record a payout for the test titular.
- [ ] Remove the test titular: admin → Titulari → `E2E Titular A SRL` → Șterge, same for `E2E Titular B SRL`; Filme → archive or delete both `E2E Film Titular …`; Utilizatori → deactivate the titular's login.
- [ ] The returned sale stays in the reporting ledger (it is an audit record); the monthly report on the 5th must not go to the deleted test titular — check the next day's `reporting:send-monthly-reports` output or mail log.
- [ ] Delete the seed manifest or password notes you made.

## Files

Rental checkout and playback refusal/offline regressions run with `npm run test:commerce`
using mocked storefront responses.

CMS formatting regressions run separately with `npm run test:cms`. They start
isolated admin/client servers and mock the API, without touching a database or
using account credentials. They check CKEditor source editing and saving,
colors/cards and table scrolling at desktop, 390px and 320px widths.

```
e2e/
  playwright.config.ts   targets, projects (setup → titular, flows), local web servers
  support/env.ts         E2E_TARGET, URLs, the local API environment
  support/global-setup.ts  local: fresh DB, seeders, e2e seed ×2 (idempotency)
  support/auth.ts        UI login with the emailed code, API calls with the page's token
  support/mail.ts        reads emails from the local mail log or Mailpit
  support/scope.ts       what titular A must never see, and how to look for it
  support/seed.ts        the seed manifest
  support/artisan.ts     runs artisan locally or via E2E_ARTISAN
  tests/…                the scenarios above
```
