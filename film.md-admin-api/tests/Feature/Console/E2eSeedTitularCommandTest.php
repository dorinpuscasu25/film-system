<?php

namespace Tests\Feature\Console;

use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\CreatorContractVersion;
use App\Models\CreatorFiscalProfile;
use App\Models\Offer;
use App\Models\ReportingSale;
use App\Models\Role;
use App\Models\User;
use App\Models\WalletTransaction;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** The seed of the Playwright suite (e2e/): same state on every run, scoped data, never loose in production. */
class E2eSeedTitularCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class]);
        Carbon::setTestNow('2026-12-07 10:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_it_is_idempotent_and_links_only_titular_a(): void
    {
        $path = sys_get_temp_dir().'/e2e-seed-'.uniqid().'.json';
        $this->artisan('e2e:seed-titular', ['--password' => 'E2e-Test-Password-1!', '--output' => $path])->assertSuccessful();
        $counts = $this->counts();
        $this->artisan('e2e:seed-titular', ['--password' => 'E2e-Test-Password-1!', '--output' => $path])->assertSuccessful();
        $this->assertSame($counts, $this->counts());

        $manifest = json_decode((string) file_get_contents($path), true);
        @unlink($path);
        $this->assertSame('2026-11', $manifest['month']);
        $a = ContentCreator::query()->findOrFail($manifest['holders']['A']['id']);
        $b = ContentCreator::query()->findOrFail($manifest['holders']['B']['id']);
        $c = ContentCreator::query()->findOrFail($manifest['holders']['C']['id']);
        $producer = User::query()->where('email', $manifest['producer']['email'])->firstOrFail();

        $this->assertSame($producer->id, (int) $a->user_id);
        $this->assertNull($b->user_id);
        $this->assertNull($c->user_id);
        $this->assertTrue($producer->fresh('roles')->roles->pluck('name')->contains('Titular'));
        $this->assertFalse((bool) $producer->must_change_password);
        $this->assertSame([$manifest['holders']['A']['film']['id']], $a->contents()->pluck('contents.id')->all());
        $this->assertSame(3, ReportingSale::query()->where('calculation_status', 'calculated')->count());
        // 150 + 250 MDL incl. 20% VAT at 50% share for A; 90 MDL for B.
        $this->assertEqualsWithDelta(166.67, $manifest['holders']['A']['statement']['current_net'], 0.001);
        $this->assertEqualsWithDelta(37.50, $manifest['holders']['B']['statement']['current_net'], 0.001);
    }

    public function test_it_refuses_production_without_force_and_never_creates_sales_there(): void
    {
        $this->app['env'] = 'production';
        $this->artisan('e2e:seed-titular')->assertFailed();
        // --force still needs an existing admin as the author, and creates no admin of its own.
        $this->artisan('e2e:seed-titular', ['--force' => true])->assertFailed();
        $this->assertFalse(User::query()->where('email', 'like', 'e2e-%')->exists());

        $admin = User::factory()->create(['email' => 'real-admin@example.com', 'status' => 'active']);
        $admin->roles()->sync([Role::query()->where('name', 'Administrator')->value('id')]);
        $this->artisan('e2e:seed-titular', ['--force' => true, '--actor' => 'real-admin@example.com', '--password' => 'E2e-Test-Password-1!', '--producer-email' => 'ops+titular@example.com'])->assertSuccessful();

        // The test films stay off the live storefront until the checklist publishes film A for one purchase.
        $this->assertSame(['draft', 'draft'], Content::query()->where('slug', 'like', 'e2e-film-%')->orderBy('slug')->pluck('status')->all());
        $this->assertSame([5.0], Offer::query()->whereHas('content', fn ($q) => $q->where('slug', 'like', 'e2e-film-%'))->pluck('price_amount')->map(fn ($p) => (float) $p)->unique()->values()->all());
        $holderA = ContentCreator::query()->where('name', 'E2E Titular A SRL')->firstOrFail();
        $this->assertSame('ops+titular@example.com', $holderA->user?->email);

        $this->assertSame(2, CreatorContractVersion::query()->count());
        $this->assertSame(0, ReportingSale::query()->count());
        $this->assertSame(0, WalletTransaction::query()->count());
        $this->assertFalse(User::query()->where('email', 'like', 'e2e-admin@%')->exists());
        $this->assertFalse(User::query()->where('email', 'like', 'e2e-buyer@%')->exists());
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        return [
            'users' => User::query()->count(),
            'holders' => ContentCreator::query()->count(),
            'contracts' => CreatorContractVersion::query()->count(),
            'fiscal' => CreatorFiscalProfile::query()->count(),
            'sales' => ReportingSale::query()->count(),
            'wallet' => WalletTransaction::query()->count(),
        ];
    }
}
