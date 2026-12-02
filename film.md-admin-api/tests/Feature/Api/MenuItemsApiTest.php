<?php

namespace Tests\Feature\Api;

use App\Models\CmsPage;
use App\Models\Content;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\PersonalAccessToken;
use App\Models\Taxonomy;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Menu items link to a CMS page, a film, a content type or a taxonomy term (genre, collection,
 * tag, badge) and take their label, in each language, from that target. No custom URLs, no
 * titles of their own.
 */
class MenuItemsApiTest extends TestCase
{
    use RefreshDatabase;

    private array $auth;

    private int $menuId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        [, $token] = PersonalAccessToken::issue(User::query()->where('email', 'admin@filmoteca.md')->firstOrFail(), 'menu-items');
        $this->auth = ['Authorization' => 'Bearer '.$token];
        $this->menuId = $this->postJson('/api/v1/admin/menus', [
            'name' => ['ro' => 'Principal', 'ru' => 'Главное', 'en' => 'Main'], 'location' => 'header', 'active' => true,
        ], $this->auth)->assertCreated()->json('menu.id');
    }

    public function test_options_offer_taxonomies_and_content_types_but_no_custom_url(): void
    {
        $options = $this->getJson('/api/v1/admin/menus/options', $this->auth)->assertOk()->json('options');

        $types = collect($options['item_types'])->pluck('value')->all();
        $this->assertSame(['page', 'content', 'content_type', 'taxonomy'], $types);
        $this->assertNotContains('custom', $types);
        $this->assertContains('movie', collect($options['content_types'])->pluck('value')->all());

        $taxonomyTypes = collect($options['taxonomies'])->pluck('type')->unique()->sort()->values()->all();
        $this->assertSame(['badge', 'collection', 'genre', 'tag'], $taxonomyTypes);
    }

    public function test_a_taxonomy_item_takes_its_label_from_the_term_in_each_language(): void
    {
        $genre = Taxonomy::query()->where('type', Taxonomy::TYPE_GENRE)->where('slug', 'comedy')->firstOrFail();
        $collection = Taxonomy::query()->where('type', Taxonomy::TYPE_COLLECTION)->firstOrFail();

        $this->postJson("/api/v1/admin/menus/{$this->menuId}/items", [
            'type' => 'taxonomy', 'taxonomy_id' => $genre->id, 'target' => '_self',
            // Ignored: items no longer carry titles of their own.
            'title' => ['ro' => 'Altceva'],
        ], $this->auth)->assertCreated()
            ->assertJsonPath('item.resolved_url', '/search?genre=comedy')
            ->assertJsonPath('item.taxonomy_type', 'genre')
            ->assertJsonMissingPath('item.title');
        $this->postJson("/api/v1/admin/menus/{$this->menuId}/items", [
            'type' => 'taxonomy', 'taxonomy_id' => $collection->id, 'target' => '_self',
        ], $this->auth)->assertCreated()
            ->assertJsonPath('item.resolved_url', '/search?collection='.$collection->slug);
        $this->postJson("/api/v1/admin/menus/{$this->menuId}/items", [
            'type' => 'content_type', 'content_type' => 'series', 'target' => '_self',
        ], $this->auth)->assertCreated()->assertJsonPath('item.resolved_url', '/search?type=series');

        $this->assertNull(MenuItem::query()->where('taxonomy_id', $genre->id)->value('title'));

        foreach (['ro', 'ru', 'en'] as $locale) {
            $items = $this->getJson("/api/v1/public/menus/header?locale={$locale}")->assertOk()->json('items');
            $this->assertCount(3, $items);
            $this->assertSame($genre->getTranslation('name', $locale), $items[0]['label']);
            $this->assertSame($collection->getTranslation('name', $locale), $items[1]['label']);
            $this->assertSame(MenuItem::contentTypeLabels()['series'][$locale], $items[2]['label']);
        }
    }

    public function test_an_inactive_term_hides_the_item_from_the_storefront(): void
    {
        $tag = Taxonomy::query()->where('type', Taxonomy::TYPE_TAG)->firstOrFail();
        $this->postJson("/api/v1/admin/menus/{$this->menuId}/items", [
            'type' => 'taxonomy', 'taxonomy_id' => $tag->id, 'target' => '_self',
        ], $this->auth)->assertCreated()->assertJsonPath('item.public_visible', true);

        $tag->update(['active' => false]);
        app(\App\Services\StorefrontCacheService::class)->clear();

        $this->getJson('/api/v1/public/menus/header?locale=ro')->assertOk()->assertJsonCount(0, 'items');
    }

    public function test_custom_urls_crew_roles_and_missing_targets_are_rejected(): void
    {
        $url = "/api/v1/admin/menus/{$this->menuId}/items";
        $crewRole = Taxonomy::query()->where('type', Taxonomy::TYPE_CREW_ROLE)->firstOrFail();

        $this->postJson($url, ['type' => 'custom', 'url' => '/despre', 'target' => '_self'], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('type');
        $this->postJson($url, ['type' => 'taxonomy', 'taxonomy_id' => $crewRole->id, 'target' => '_self'], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('taxonomy_id');
        $this->postJson($url, ['type' => 'taxonomy', 'target' => '_self'], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('taxonomy_id');
        $this->postJson($url, ['type' => 'content_type', 'content_type' => 'podcast', 'target' => '_self'], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('content_type');
        $this->postJson($url, ['type' => 'page', 'target' => '_self'], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('cms_page_id');
    }

    public function test_editing_a_legacy_custom_item_turns_it_into_a_linked_one_and_drops_its_title(): void
    {
        $page = CmsPage::query()->create([
            'title' => ['ro' => 'Despre noi', 'ru' => 'О нас', 'en' => 'About us'],
            'slug' => ['ro' => 'despre-noi', 'ru' => 'o-nas', 'en' => 'about-us'],
            'status' => CmsPage::STATUS_PUBLISHED,
        ]);
        $legacy = Menu::query()->findOrFail($this->menuId)->items()->create([
            'type' => MenuItem::TYPE_CUSTOM, 'title' => ['ro' => 'Vechi', 'en' => 'Old'], 'url' => '/vechi', 'target' => '_self',
        ]);
        // Older custom rows keep rendering until they are edited.
        $this->getJson('/api/v1/public/menus/header?locale=en')->assertOk()
            ->assertJsonPath('items.0.label', 'Old')->assertJsonPath('items.0.resolved_url', '/vechi');

        $this->patchJson("/api/v1/admin/menus/{$this->menuId}/items/{$legacy->id}", [
            'type' => 'page', 'cms_page_id' => $page->id, 'target' => '_self',
        ], $this->auth)->assertOk()
            ->assertJsonPath('item.type', 'page')
            ->assertJsonPath('item.resolved_url', '/page/despre-noi');

        $legacy->refresh();
        $this->assertSame([], $legacy->getTranslations('title'));
        $this->assertNull($legacy->url);
        $this->getJson('/api/v1/public/menus/header?locale=ru')->assertOk()
            ->assertJsonPath('items.0.label', 'О нас')->assertJsonPath('items.0.resolved_url', '/page/o-nas');
    }

    public function test_the_catalog_filters_by_collection_tag_and_badge(): void
    {
        $content = Content::query()->where('status', Content::STATUS_PUBLISHED)->firstOrFail();
        $collection = Taxonomy::query()->where('type', Taxonomy::TYPE_COLLECTION)->firstOrFail();
        $content->taxonomies()->syncWithoutDetaching([$collection->id]);
        $expected = Content::query()->where('status', Content::STATUS_PUBLISHED)
            ->whereHas('taxonomies', fn ($q) => $q->whereKey($collection->id))->count();

        $this->getJson('/api/v1/public/catalog?locale=en&collection='.$collection->slug)->assertOk()
            ->assertJsonPath('total', $expected)
            ->assertJsonPath('taxonomy.type', 'collection')
            ->assertJsonPath('taxonomy.label', $collection->getTranslation('name', 'en'));
        $this->getJson('/api/v1/public/catalog?locale=ro&tag=no-such-tag')->assertOk()
            ->assertJsonPath('total', 0);
        $this->getJson('/api/v1/public/catalog?locale=ro')->assertOk()->assertJsonPath('taxonomy', null);
    }
}
