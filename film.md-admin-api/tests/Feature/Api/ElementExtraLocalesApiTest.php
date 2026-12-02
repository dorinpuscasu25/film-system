<?php

namespace Tests\Feature\Api;

use App\Models\CmsPage;
use App\Models\HomePageSection;
use App\Models\Menu;
use App\Models\PersonalAccessToken;
use App\Models\PlatformSetting;
use App\Models\Taxonomy;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\HomePageSectionSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Extra languages (beyond ro/ru/en) on each element, as on titles: taxonomies, menus (their items
 * follow the menu), CMS pages (not the slug), home sections (their hero slides follow) and the
 * SEO / contact texts.
 */
class ElementExtraLocalesApiTest extends TestCase
{
    use RefreshDatabase;

    private array $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class, HomePageSectionSeeder::class]);
        [, $token] = PersonalAccessToken::issue(User::query()->where('email', 'admin@filmoteca.md')->firstOrFail(), 'extra-locales');
        $this->auth = ['Authorization' => 'Bearer '.$token];
    }

    public function test_a_taxonomy_gets_its_own_extra_language_and_loses_it_when_removed(): void
    {
        $payload = [
            'type' => 'genre', 'slug' => 'documentar-test', 'active' => true,
            'name' => ['ro' => 'Documentar', 'ru' => 'Документальный', 'en' => 'Documentary', 'de' => 'Dokumentarfilm'],
            'description' => ['ro' => '', 'ru' => '', 'en' => '', 'de' => 'Filme über die Wirklichkeit'],
            'extra_locales' => ['de'],
        ];
        $id = $this->postJson('/api/v1/admin/taxonomies', $payload, $this->auth)->assertCreated()
            ->assertJsonPath('taxonomy.extra_locales', ['de'])
            ->assertJsonPath('taxonomy.name.de', 'Dokumentarfilm')
            ->json('taxonomy.id');
        $this->getJson('/api/v1/admin/taxonomies', $this->auth)->assertOk()->assertJsonFragment(['value' => 'de', 'label' => 'Deutsch']);

        // An added language needs its name; ro/ru/en are not "extra"; unknown codes are refused.
        $this->postJson('/api/v1/admin/taxonomies', [...$payload, 'slug' => 'alt', 'name' => [...$payload['name'], 'de' => '']], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('name.de');
        $this->postJson('/api/v1/admin/taxonomies', [...$payload, 'slug' => 'alt2', 'extra_locales' => ['ro']], $this->auth)
            ->assertUnprocessable()->assertJsonValidationErrors('extra_locales.0');

        $this->patchJson("/api/v1/admin/taxonomies/{$id}", [...$payload, 'extra_locales' => []], $this->auth)->assertOk()
            ->assertJsonPath('taxonomy.extra_locales', []);
        $this->assertArrayNotHasKey('de', Taxonomy::query()->findOrFail($id)->getTranslations('name'));
    }

    public function test_menu_languages_apply_to_its_items_and_a_page_keeps_its_slug_in_ro_ru_en(): void
    {
        $menuId = $this->postJson('/api/v1/admin/menus', [
            'name' => ['ro' => 'Meniu', 'ru' => 'Меню', 'en' => 'Menu', 'fr' => 'Menu principal'],
            'location' => 'footer', 'active' => true, 'extra_locales' => ['fr'],
        ], $this->auth)->assertCreated()->assertJsonPath('menu.extra_locales', ['fr'])->json('menu.id');

        $itemId = $this->postJson("/api/v1/admin/menus/{$menuId}/items", [
            'title' => ['ro' => 'Despre', 'ru' => '', 'en' => 'About', 'fr' => 'À propos', 'de' => 'Über'],
            'type' => 'custom', 'url' => '/despre', 'target' => '_self',
        ], $this->auth)->assertCreated()->json('item.id');
        $menu = Menu::query()->findOrFail($menuId);
        $item = $menu->items()->findOrFail($itemId);
        // Only the menu's languages are kept on its items.
        $this->assertSame('À propos', $item->getTranslation('title', 'fr', false));
        $this->assertArrayNotHasKey('de', $item->getTranslations('title'));

        // Removing the language from the menu removes it from the items too.
        $this->patchJson("/api/v1/admin/menus/{$menuId}", [
            'name' => ['ro' => 'Meniu', 'ru' => 'Меню', 'en' => 'Menu'], 'location' => 'footer', 'active' => true, 'extra_locales' => [],
        ], $this->auth)->assertOk();
        $this->assertArrayNotHasKey('fr', $item->fresh()->getTranslations('title'));

        $pageId = $this->postJson('/api/v1/admin/pages', [
            'title' => ['ro' => 'Despre noi', 'ru' => '', 'en' => 'About us', 'it' => 'Chi siamo'],
            'slug' => ['ro' => 'despre-noi', 'ru' => '', 'en' => 'about-us', 'it' => 'chi-siamo'],
            'content' => ['ro' => '<p>Text</p>', 'it' => '<p>Testo</p><script>x</script>'],
            'status' => 'published', 'extra_locales' => ['it'],
        ], $this->auth)->assertCreated()->assertJsonPath('page.extra_locales', ['it'])->json('page.id');
        $page = CmsPage::query()->findOrFail($pageId);
        $this->assertSame('Chi siamo', $page->getTranslation('title', 'it', false));
        $this->assertSame('<p>Testo</p>', $page->getTranslation('content', 'it', false));
        $this->assertArrayNotHasKey('it', $page->getTranslations('slug'));

        $this->postJson('/api/v1/admin/pages', [
            'title' => ['ro' => 'Pagină', 'it' => ''], 'status' => 'published', 'extra_locales' => ['it'],
        ], $this->auth)->assertUnprocessable()->assertJsonValidationErrors('title.it');
    }

    public function test_home_sections_and_seo_contact_texts_get_extra_languages(): void
    {
        $sections = $this->getJson('/api/v1/admin/home-curation', $this->auth)->assertOk()
            ->assertJsonPath('options.extra_locale_options.0.value', 'de')->json('sections');
        $sections[0]['extra_locales'] = ['de'];
        $sections[0]['title']['de'] = 'Neu auf Filmoteca';
        $sections[0]['hero_slides'][0]['title']['de'] = 'Premiere';
        $saved = $this->putJson('/api/v1/admin/home-curation', ['sections' => $sections], $this->auth)->assertOk()->json('sections.0');
        $this->assertSame(['de'], $saved['extra_locales']);
        $this->assertSame('Neu auf Filmoteca', $saved['title']['de']);
        $this->assertSame('Premiere', $saved['hero_slides'][0]['title']['de']);

        $saved['extra_locales'] = [];
        $this->putJson('/api/v1/admin/home-curation', ['sections' => [$saved, ...array_slice($sections, 1)]], $this->auth)->assertOk();
        $section = HomePageSection::query()->findOrFail($saved['id']);
        $this->assertArrayNotHasKey('de', $section->getTranslations('title'));
        $this->assertArrayNotHasKey('de', $section->hero_slides[0]['title']);

        $this->putJson('/api/v1/admin/platform-settings', ['settings' => [
            'seo' => ['site_name' => 'filmoteca.md', 'default_title' => ['ro' => 'Filme', 'pl' => 'Filmy'], 'default_description' => [], 'extra_locales' => ['pl']],
            'contact' => ['email' => 'info@filmoteca.md', 'address' => ['ro' => 'Chișinău', 'uk' => 'Кишинів'], 'extra_locales' => ['uk']],
        ]], $this->auth)->assertOk()
            ->assertJsonPath('settings.seo.default_title.pl', 'Filmy')
            ->assertJsonPath('settings.contact.address.uk', 'Кишинів')
            ->assertJsonPath('extra_locale_options.0.value', 'de');
        $this->assertSame(['uk'], PlatformSetting::getValue('contact')['extra_locales']);

        $this->putJson('/api/v1/admin/platform-settings', ['settings' => ['seo' => ['extra_locales' => ['xx']]]], $this->auth)
            ->assertUnprocessable();
    }
}
