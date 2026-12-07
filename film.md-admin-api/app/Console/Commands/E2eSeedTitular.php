<?php

namespace App\Console\Commands;

use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\ContentEntitlement;
use App\Models\Offer;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Services\HolderAccessService;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsHolderService;
use App\Services\RightsReportingService;
use App\Services\StorefrontPurchaseService;
use App\Services\WalletService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Test data for the browser end-to-end suite of the titular (Producer) portal, see e2e/README.md.
 *
 *   php artisan e2e:seed-titular --output=../e2e/.auth/seed.json
 *
 * Creates (or brings back to the same state — safe to run again):
 *   - titular A and titular B, each with one published film, a contract and a fiscal profile;
 *   - a Producer login linked to titular A;
 *   - titular C without an account, for the invitation scenario;
 *   - a storefront buyer with wallet balance and purchases of both films in the test month;
 *   - outside production, an admin login for the admin scenarios.
 *
 * In production it refuses unless --force, and even then it creates no admin, no buyer and no
 * purchases, and the two films stay drafts priced 5 MDL: the acceptance run there publishes film A
 * for one real purchase and unpublishes it again (README checklist). Passwords come
 * from E2E_PASSWORD (or --password); when neither is set a random one is made and written only
 * to the --output manifest.
 */
class E2eSeedTitular extends Command
{
    protected $signature = 'e2e:seed-titular
        {--force : Allow running in production (titulari and Producer login only, no sales)}
        {--output= : Write the accounts, ids and amounts to this JSON file (for Playwright)}
        {--password= : Password for every seeded login (default: E2E_PASSWORD, else random)}
        {--domain=e2e.filmoteca.test : Email domain of the seeded accounts}
        {--producer-email= : Login (and report) email of titular A, e.g. a mailbox you can read in production}
        {--month= : Month of the test sales, YYYY-MM (default: the previous month)}
        {--actor= : Email of an existing admin recorded as the author (required in production)}';

    protected $description = 'Seed two test titulari, a Producer login and test sales for the Playwright e2e suite';

    /** Prices are distinct on purpose: an amount of B showing up on A's screens is then detectable. */
    private const FILMS = [
        'A' => ['slug' => 'e2e-film-titular-a', 'title' => 'E2E Film Titular A', 'offers' => [['E2E 2 zile HD', Offer::TYPE_RENTAL, 'HD', 150.00, 2], ['E2E Pentru totdeauna', Offer::TYPE_LIFETIME, 'Full HD', 250.00, null]]],
        'B' => ['slug' => 'e2e-film-titular-b', 'title' => 'E2E Film Titular B', 'offers' => [['E2E 2 zile HD', Offer::TYPE_RENTAL, 'HD', 90.00, 2]]],
    ];

    public function handle(
        HolderAccessService $access,
        RightsHolderService $holders,
        RightsReportingService $reporting,
        StorefrontPurchaseService $purchases,
        WalletService $wallets,
    ): int {
        $production = app()->environment('production');
        if ($production && ! $this->option('force')) {
            $this->error('Refuz să rulez în producție fără --force (vezi e2e/README.md, checklist-ul de acceptanță).');

            return self::FAILURE;
        }

        $domain = strtolower(trim((string) $this->option('domain')));
        $password = (string) ($this->option('password') ?: env('E2E_PASSWORD') ?: Str::password(20));
        $month = (string) ($this->option('month') ?: now()->subMonthNoOverflow()->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $this->error('--month trebuie să fie YYYY-MM.');

            return self::FAILURE;
        }
        $monthStart = Carbon::createFromFormat('Y-m-d', $month.'-01')->startOfDay();
        if ($monthStart->copy()->endOfMonth()->isFuture() && ! $production) {
            $this->warn("Luna {$month} nu s-a încheiat: nu va putea fi închisă în scenariul admin.");
        }

        $actor = $this->resolveActor($production, $domain, $password);
        if ($actor === null) {
            return self::FAILURE;
        }

        $films = [];
        foreach (self::FILMS as $key => $film) {
            $films[$key] = $this->film($film, $production);
        }

        $emailA = strtolower(trim((string) ($this->option('producer-email') ?: "e2e-titular-a@{$domain}")));
        $producer = $this->login($emailA, 'E2E Titular A (cont)', $password, [HolderAccessService::PRODUCER_ROLE]);

        $holderA = $this->holder('E2E Titular A SRL', $emailA, '1000000000001', $films['A'], $monthStart, $actor, $reporting, $holders);
        $holderB = $this->holder('E2E Titular B SRL', "e2e-titular-b@{$domain}", '1000000000002', $films['B'], $monthStart, $actor, $reporting, $holders);
        if ((int) $holderA->user_id !== $producer->id) {
            $access->link($holderA, $producer, $actor);
        }
        // B has no login: its monthly report goes to the titular's own email.
        if ($holderB->user_id !== null) {
            $access->unlink($holderB, $actor);
        }

        // C: no account and no pending invitation, so the invitation scenario starts clean every run.
        $holderC = ContentCreator::query()->firstOrCreate(['name' => 'E2E Titular C (invitație)'], ['is_active' => true]);
        if ($holderC->user_id !== null || $access->pendingInvitation($holderC, includeExpired: true) !== null) {
            $access->unlink($holderC, $actor);
        }
        $holderC->forceFill(['email' => null, 'is_active' => true])->save();

        $manifest = [
            'generated_at' => now()->toIso8601String(),
            'environment' => app()->environment(),
            'month' => $month,
            'password' => $password,
            'admin' => $production ? null : ['email' => $actor->email],
            'producer' => ['email' => $producer->email, 'id' => $producer->id],
            'holders' => [
                'A' => $this->holderData($holderA->fresh(), $films['A']),
                'B' => $this->holderData($holderB->fresh(), $films['B']),
                'C' => ['id' => $holderC->id, 'code' => $holderC->fresh()->code, 'name' => $holderC->name],
            ],
            'buyer' => null,
        ];

        if (! $production) {
            $buyer = $this->login("e2e-buyer@{$domain}", 'E2E Cumpărător Confidențial', $password, [Role::CLIENT]);
            $this->purchases($buyer, $films, $monthStart, $purchases, $wallets);
            $manifest['buyer'] = ['email' => $buyer->email, 'name' => $buyer->name, 'id' => $buyer->id];
            $manifest['holders']['A']['statement'] = $this->statementTotals($holderA, $month);
            $manifest['holders']['B']['statement'] = $this->statementTotals($holderB, $month);
        }

        $this->table(['Ce', 'Valoare'], [
            ['Luna vânzărilor', $month],
            ['Titular A', "{$holderA->code} {$holderA->name} · film #{$films['A']->id}"],
            ['Titular B', "{$holderB->code} {$holderB->name} · film #{$films['B']->id}"],
            ['Titular C', "{$holderC->code} {$holderC->name} (fără cont)"],
            ['Login Producer', $producer->email],
            ['Login admin', $production ? '— (producție: folosește un admin real)' : $actor->email],
            ['Cumpărător', $manifest['buyer']['email'] ?? '— (producție: fără vânzări de test)'],
        ]);

        if ($path = $this->option('output')) {
            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0700, true);
            }
            file_put_contents($path, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            @chmod($path, 0600);
            $this->info("Manifest scris în {$path} (conține parola: nu-l comite).");
        } elseif (! $this->option('password') && ! env('E2E_PASSWORD')) {
            $this->warn('Parola a fost generată aleator și nu e afișată: rulează cu --output sau setează E2E_PASSWORD.');
        }

        return self::SUCCESS;
    }

    private function resolveActor(bool $production, string $domain, string $password): ?User
    {
        if ($email = $this->option('actor')) {
            $actor = User::query()->whereRaw('LOWER(email) = ?', [strtolower($email)])->first();
            if ($actor === null || ! $actor->hasPermission('reporting.manage_profiles')) {
                $this->error("--actor {$email} nu există sau nu poate gestiona titularii.");

                return null;
            }

            return $actor;
        }
        if ($production) {
            $this->error('În producție indică un admin existent cu --actor=email; seed-ul nu creează conturi de admin acolo.');

            return null;
        }

        return $this->login("e2e-admin@{$domain}", 'E2E Admin', $password, [Role::ADMINISTRATOR]);
    }

    /** @param  array<int, string>  $roleNames */
    private function login(string $email, string $name, string $password, array $roleNames): User
    {
        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first() ?? new User(['email' => $email]);
        $user->fill(['name' => $name, 'password' => $password, 'status' => 'active', 'is_test_account' => true]);
        $user->forceFill(['email_verified_at' => $user->email_verified_at ?? now(), 'must_change_password' => false, 'password_changed_at' => now()]);
        $user->save();
        $roleIds = Role::query()->whereIn('name', $roleNames)->pluck('id')->all();
        $user->syncRoleIds(array_values(array_unique([...$user->roles()->pluck('roles.id')->all(), ...$roleIds])));

        return $user->fresh();
    }

    /** @param  array{slug: string, title: string, offers: array<int, array{0: string, 1: string, 2: string, 3: float, 4: ?int}>}  $film */
    private function film(array $film, bool $production): Content
    {
        $content = Content::query()->updateOrCreate(['slug' => $film['slug']], [
            'type' => Content::TYPE_MOVIE,
            'default_locale' => 'ro',
            // Never on the live storefront by itself: production publishes film A only for the test purchase.
            'status' => $production ? Content::STATUS_DRAFT : Content::STATUS_PUBLISHED,
            'original_title' => $film['title'],
            'title' => ['ro' => $film['title'], 'ru' => $film['title'], 'en' => $film['title']],
            'short_description' => ['ro' => 'Film de test pentru suita e2e.', 'ru' => 'Тестовый фильм.', 'en' => 'Test film for the e2e suite.'],
            'description' => ['ro' => 'Film de test pentru suita e2e a portalului titularilor.', 'ru' => 'Тестовый фильм.', 'en' => 'Test film.'],
            'release_year' => 2026,
            'country_code' => 'MD',
            'country_codes' => ['MD'],
            'runtime_minutes' => 90,
            'age_rating' => 'AG',
            'poster_url' => 'https://picsum.photos/seed/'.$film['slug'].'/400/600',
            'backdrop_url' => 'https://picsum.photos/seed/'.$film['slug'].'-bg/1440/810',
            'available_qualities' => ['HD', 'Full HD'],
            'is_free' => false,
            'price_amount' => $production ? 5.00 : $film['offers'][0][3],
            'currency' => Content::DEFAULT_CURRENCY,
            'published_at' => now()->subYear(),
        ]);
        foreach ($film['offers'] as $i => [$name, $type, $quality, $price, $days]) {
            Offer::query()->updateOrCreate(['content_id' => $content->id, 'name' => $name], [
                'offer_type' => $type, 'quality' => $quality, 'currency' => 'MDL', 'price_amount' => $production ? 5.00 : $price,
                'rental_days' => $days, 'is_active' => true, 'starts_at' => null, 'ends_at' => null, 'sort_order' => ($i + 1) * 10,
            ]);
        }

        return $content->fresh();
    }

    /** First run: the same one-step onboarding as the admin screen. Later runs only repair the links. */
    private function holder(string $name, string $email, string $idno, Content $film, Carbon $from, User $actor, RightsReportingService $reporting, RightsHolderService $holders): ContentCreator
    {
        $holder = ContentCreator::query()->where('name', $name)->first();
        if ($holder === null) {
            $holder = $reporting->onboardHolder([
                'name' => $name,
                'email' => $email,
                'company_name' => $name,
                'content_ids' => [$film->id],
                'contract' => ['share_percent' => 50, 'territories' => [], 'effective_from' => $from->toDateString(), 'contract_reference' => 'E2E '.$name],
                'fiscal' => [
                    'person_type' => 'PJ', 'tax_residency' => 'MD', 'vat_status' => 'non_payer', 'vat_rate' => 0, 'vat_deductible' => null,
                    'tax_identifier' => $idno, 'iban' => 'MD00E2E0000000000000'.substr($idno, -4),
                    'withholding_enabled' => false, 'withholding_rate' => 0, 'payment_currency' => 'MDL',
                    'min_payout_amount' => 0, 'effective_from' => $from->toDateString(),
                ],
            ], $actor);
        }

        $holder->forceFill(['email' => $email, 'is_active' => true])->save();
        if (! $holder->contents()->whereKey($film->id)->exists()) {
            ContentCreator::assignTitle($film->id, $holder->id);
        }
        // Keeps the titular's own fiscal fields and its reporting profile in step (no-op when they match).
        $holders->syncFiscalProfile($holder->fresh(), $actor->id);

        return $holder->fresh();
    }

    /** @param  array<string, Content>  $films */
    private function purchases(User $buyer, array $films, Carbon $monthStart, StorefrontPurchaseService $purchases, WalletService $wallets): void
    {
        $plan = [
            ['A', 'E2E 2 zile HD', 10],
            ['A', 'E2E Pentru totdeauna', 12],
            ['B', 'E2E 2 zile HD', 14],
        ];
        $wallets->ensureWallet($buyer, false);
        foreach ($plan as [$key, $offerName, $day]) {
            $offer = Offer::query()->where('content_id', $films[$key]->id)->where('name', $offerName)->firstOrFail();
            $done = ContentEntitlement::query()->where('user_id', $buyer->id)->where('offer_id', $offer->id)->exists();
            if ($done) {
                continue;
            }
            Carbon::setTestNow($monthStart->copy()->setDay($day)->setTime(20, 0));
            try {
                DB::transaction(function () use ($buyer, $offer, $purchases, $wallets): void {
                    // Own money (a top-up), so the sale carries remuneration for the titular.
                    $wallet = $wallets->lockWallet($buyer);
                    $wallets->credit($wallet, (float) $offer->price_amount, WalletTransaction::TYPE_ADJUSTMENT, 'E2E: alimentare de test', ['source' => 'e2e-seed', 'funding_source' => 'own']);
                    $purchases->purchase($buyer, $offer->fresh(), 'moldova', 'web', 'MD');
                });
            } finally {
                Carbon::setTestNow();
            }
        }
        // A little balance left over, as a real buyer would have.
        $wallet = $wallets->ensureWallet($buyer, false);
        if ((float) $wallet->fresh()->balance_amount < 50) {
            $wallets->credit($wallets->lockWallet($buyer), 100, WalletTransaction::TYPE_ADJUSTMENT, 'E2E: sold de test', ['source' => 'e2e-seed', 'funding_source' => 'own']);
        }
    }

    /** @return array<string, mixed> */
    private function holderData(ContentCreator $holder, Content $film): array
    {
        return [
            'id' => $holder->id, 'code' => $holder->code, 'name' => $holder->name, 'email' => $holder->email,
            'film' => ['id' => $film->id, 'slug' => $film->slug, 'title' => $film->original_title],
            'offers' => Offer::query()->where('content_id', $film->id)->orderBy('sort_order')->get(['id', 'name', 'price_amount'])->toArray(),
        ];
    }

    /** @return array<string, mixed> */
    private function statementTotals(ContentCreator $holder, string $month): array
    {
        $s = app(HolderSettlementService::class)->statement($holder->fresh(), $month);

        return ['current_net' => $s['current_net'], 'total' => $s['total'], 'available' => $s['available']];
    }
}
