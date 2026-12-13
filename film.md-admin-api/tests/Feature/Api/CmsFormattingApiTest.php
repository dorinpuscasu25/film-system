<?php

namespace Tests\Feature\Api;

use App\Models\CmsPage;
use App\Models\PersonalAccessToken;
use App\Models\PricePlan;
use App\Models\User;
use App\Services\StorefrontCacheService;
use Database\Seeders\AccessControlSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CmsFormattingApiTest extends TestCase
{
    use RefreshDatabase;

    private function headers(): array
    {
        $this->seed(AccessControlSeeder::class);
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $token] = PersonalAccessToken::issue($admin, 'cms-test');

        return ['Authorization' => 'Bearer '.$token];
    }

    private function page(string $html): CmsPage
    {
        return CmsPage::query()->create([
            'title' => ['ro' => 'Prețuri', 'en' => 'Prices', 'ru' => 'Цены'],
            'slug' => ['ro' => 'preturi', 'en' => 'prices', 'ru' => 'ceny'],
            'status' => CmsPage::STATUS_PUBLISHED,
            'content' => ['ro' => $html],
        ]);
    }

    public function test_formatting_survives_admin_save_reopen_and_public_rendering(): void
    {
        $html = '<div class="cms-cards" style="display:grid;gap:16px"><div class="cms-card cms-card-gold" style="padding:20px;border:1px solid #d4af37"><p style="color:#d4af37;font-size:22px">Aur</p></div></div><figure class="table"><table style="width:100%;border-collapse:collapse"><tbody><tr><td colspan="2" style="background-color:#151515;text-align:center">Tarife</td></tr></tbody></table></figure>';
        $payload = [
            'title' => ['ro' => 'Prețuri', 'en' => '', 'ru' => ''],
            'slug' => ['ro' => 'preturi', 'en' => '', 'ru' => ''],
            'status' => CmsPage::STATUS_PUBLISHED,
            'content' => ['ro' => $html, 'en' => '', 'ru' => ''],
        ];
        $headers = $this->headers();
        $created = $this->postJson('/api/v1/admin/pages', $payload, $headers)->assertCreated();
        $id = $created->json('page.id');
        $saved = $this->getJson('/api/v1/admin/pages/'.$id, $headers)->assertOk()->json('page.content_translations.ro');
        $this->assertStringContainsString('class="cms-card cms-card-gold"', $saved);
        $this->assertStringContainsString('color:#d4af37', $saved);
        $this->assertStringContainsString('padding:20px', $saved);
        $this->assertStringContainsString('colspan="2"', $saved);

        $payload['content']['ro'] = $saved;
        $this->patchJson('/api/v1/admin/pages/'.$id, $payload, $headers)->assertOk();
        $this->assertSame($saved, $this->getJson('/api/v1/public/pages/preturi')->assertOk()->json('content'));
    }

    public function test_legacy_html_cannot_inject_css_scripts_or_site_utility_classes(): void
    {
        $this->page('<style>body{display:none}</style><script>alert(1)</script><form><input autofocus></form><iframe src="https://evil.test"></iframe><div class="fixed inset-0 cms-card" onclick="alert(1)" style="color:#d4af37;position:fixed;inset:0;z-index:99999;background:url(https://evil.test/track);width:expression(alert(1));margin:-100px;padding:16px"><a href="javascript:alert(1)">Link</a><img src="javascript:alert(1)" onerror="alert(1)"></div>');
        $html = $this->getJson('/api/v1/public/pages/preturi')->assertOk()->json('content');
        $this->assertStringContainsString('class="cms-card"', $html);
        $this->assertStringContainsString('color:#d4af37;padding:16px', $html);
        foreach (['<style', '<script', '<form', '<input', '<iframe', 'onclick', 'onerror', 'javascript:', 'position:', 'z-index:', 'expression(', 'url(', 'margin:', 'inset-0'] as $unsafe) {
            $this->assertStringNotContainsString($unsafe, $html);
        }
    }

    public function test_prices_change_without_resaving_even_when_page_html_is_cached(): void
    {
        $page = $this->page('<p>Introducere</p><p>[[price-plans]]</p><p>Final</p>');
        $cache = \Mockery::mock(StorefrontCacheService::class)->makePartial();
        $cached = null;
        $cache->shouldReceive('remember')->andReturnUsing(function ($scope, $parts, $resolver) use (&$cached): array {
            return $cached ??= $resolver();
        });
        $this->app->instance(StorefrontCacheService::class, $cache);
        $plan = PricePlan::query()->create([
            'name' => 'Internal category', 'display_name' => 'Start <script>alert(1)</script>',
            'description' => 'Private admin notes', 'currency' => 'MDL', 'sort_order' => 0,
            'items' => [
                ['offer_type' => 'rental', 'quality' => 'Full HD', 'price_amount' => 49, 'rental_days' => null, 'rental_hours' => 24],
                ['offer_type' => 'rental', 'quality' => '4K', 'price_amount' => 69, 'rental_days' => 7],
                ['offer_type' => 'lifetime', 'quality' => '4K', 'price_amount' => 199],
            ],
        ]);
        $response = $this->getJson('/api/v1/public/pages/preturi')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $html = $response->json('content');
        foreach (['49.00 MDL', '69.00 MDL', '199.00 MDL', '24 ore', '7 zile', 'Acces permanent', 'Start &lt;script&gt;', 'Introducere', 'Final'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }
        foreach (['[[price-plans]]', '<script>', 'Internal category', 'Private admin notes'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $html);
        }

        $items = $plan->items;
        $items[0]['price_amount'] = 59;
        $plan->update(['items' => $items]);
        $updated = $this->getJson('/api/v1/public/pages/preturi')->assertOk()->json('content');
        $this->assertStringContainsString('59.00 MDL', $updated);
        $this->assertStringNotContainsString('49.00 MDL', $updated);
        $plan->delete();
        $this->assertStringContainsString('Tarifele vor fi disponibile', $this->getJson('/api/v1/public/pages/preturi')->assertOk()->json('content'));
        $this->assertSame('<p>Introducere</p><p>[[price-plans]]</p><p>Final</p>', $page->fresh()->getTranslation('content', 'ro'));
    }

    public function test_marker_is_localized_and_never_expands_inside_attributes(): void
    {
        $this->page('<p>[[price-plans]]</p><a title="[[price-plans]]" href="/help">Ajutor</a>');
        $html = $this->getJson('/api/v1/public/pages/prices?locale=en')->assertOk()->json('content');
        $this->assertStringContainsString('Indicative prices', $html);
        $this->assertStringContainsString('Prices will be available soon.', $html);
        $this->assertStringContainsString('title="[[price-plans]]"', $html);
        $this->assertStringContainsString('Ориентировочные цены', $this->getJson('/api/v1/public/pages/ceny?locale=ru')->assertOk()->json('content'));
    }
}
