<?php

namespace Tests\Feature\Api;

use App\Models\Content;
use App\Models\PersonalAccessToken;
use App\Models\User;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContentExtraLocalesApiTest extends TestCase
{
    use RefreshDatabase;

    protected string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
        $admin = User::query()->where('email', 'admin@filmoteca.md')->firstOrFail();
        [, $this->token] = PersonalAccessToken::issue($admin, 'test-admin');
        Http::fake();
    }

    public function test_options_list_extra_languages_without_the_site_ones(): void
    {
        $response = $this->getJson('/api/v1/admin/content/options', $this->auth())->assertOk();

        $codes = collect($response->json('options.extra_locales'))->pluck('value');
        $this->assertContains('de', $codes);
        $this->assertContains('uk', $codes);
        $this->assertNotContains('ro', $codes);
        $this->assertNotContains('en', $codes);
        $this->assertSame(10, $response->json('options.max_extra_locales'));
    }

    public function test_saves_an_extra_language_on_one_title_only(): void
    {
        $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
            'extra_locales' => ['de'],
            'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'de' => 'Freiheit'],
            'description' => ['ro' => 'Descriere.', 'ru' => 'Описание.', 'en' => 'Description.', 'de' => 'Beschreibung.'],
        ]), $this->auth())
            ->assertCreated()
            ->assertJsonPath('content.extra_locales', ['de'])
            ->assertJsonPath('content.title.de', 'Freiheit')
            ->assertJsonPath('content.description.de', 'Beschreibung.');

        $content = Content::query()->where('slug', 'rainer')->firstOrFail();
        $this->assertSame(['de'], $content->extra_locales);
        $this->assertSame('Freiheit', $content->getTranslation('title', 'de', false));

        // Other titles don't get the language.
        $carbon = Content::query()->where('slug', 'carbon')->firstOrFail();
        $this->assertSame([], $carbon->extraLocales());
        $this->assertSame('', (string) $carbon->getTranslation('title', 'de', false));
    }

    public function test_texts_for_a_language_not_in_extra_locales_are_ignored(): void
    {
        $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
            'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'de' => 'Freiheit'],
        ]), $this->auth())->assertCreated();

        $content = Content::query()->where('slug', 'rainer')->firstOrFail();
        $this->assertSame('', (string) $content->getTranslation('title', 'de', false));
        $this->assertSame([], $content->extraLocales());
    }

    public function test_rejects_unknown_site_and_duplicate_language_codes(): void
    {
        foreach ([['xx'], ['ro'], ['en'], ['de', 'de']] as $locales) {
            $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
                'extra_locales' => $locales,
                'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'de' => 'Freiheit', 'xx' => 'X'],
            ]), $this->auth())
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['extra_locales.'.(count($locales) - 1)]);
        }

        $this->assertFalse(Content::query()->where('slug', 'rainer')->exists());
    }

    public function test_rejects_too_many_extra_languages(): void
    {
        $locales = ['de', 'fr', 'it', 'es', 'pt', 'nl', 'pl', 'cs', 'sk', 'hu', 'bg'];

        $this->postJson('/api/v1/admin/content', $this->payload('rainer', ['extra_locales' => $locales]), $this->auth())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('extra_locales');
    }

    public function test_an_extra_language_without_any_text_is_rejected(): void
    {
        $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
            'extra_locales' => ['uk'],
            'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'uk' => '  '],
        ]), $this->auth())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('title.uk');
    }

    public function test_romanian_texts_stay_required_and_a_title_only_in_an_extra_language_is_not_enough(): void
    {
        $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
            'extra_locales' => ['de'],
            'title' => ['ro' => '', 'ru' => '', 'en' => '', 'de' => 'Freiheit'],
            'description' => ['ro' => '', 'ru' => 'Описание.', 'en' => 'Description.', 'de' => 'Beschreibung.'],
        ]), $this->auth())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['title', 'description.ro']);
    }

    public function test_removing_an_extra_language_deletes_its_texts(): void
    {
        $this->postJson('/api/v1/admin/content', $this->payload('rainer', [
            'extra_locales' => ['de', 'uk'],
            'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'de' => 'Freiheit', 'uk' => 'Свобода UA'],
            'tagline' => ['ro' => '', 'ru' => '', 'en' => '', 'de' => 'Ein Porträt'],
        ]), $this->auth())->assertCreated();
        $content = Content::query()->where('slug', 'rainer')->firstOrFail();

        $this->patchJson("/api/v1/admin/content/{$content->id}", $this->payload('rainer', [
            'extra_locales' => ['uk'],
            'title' => ['ro' => 'Libertatea', 'ru' => 'Свобода', 'en' => 'Freedom', 'uk' => 'Свобода UA'],
        ]), $this->auth())
            ->assertOk()
            ->assertJsonPath('content.extra_locales', ['uk']);

        $content->refresh();
        $this->assertSame(['uk'], $content->extra_locales);
        $this->assertArrayNotHasKey('de', $content->getTranslations('title'));
        $this->assertArrayNotHasKey('de', $content->getTranslations('tagline'));
        $this->assertSame('Свобода UA', $content->getTranslation('title', 'uk', false));
        $this->assertSame('Libertatea', $content->getTranslation('title', 'ro', false));
    }

    public function test_public_detail_lists_extra_translations_and_keeps_the_usual_fields(): void
    {
        $carbon = Content::query()->where('slug', 'carbon')->firstOrFail();
        $romanianDescription = $carbon->getTranslation('description', 'ro', false);
        $carbon->extra_locales = ['de', 'fr'];
        $carbon->setTranslation('title', 'de', 'Kohlenstoff');
        $carbon->setTranslation('description', 'de', 'Deutsche Beschreibung.');
        $carbon->save(); // "fr" has no text, so the storefront doesn't offer it.

        $this->getJson('/api/v1/public/content/carbon?locale=ro')
            ->assertOk()
            ->assertJsonPath('description', $romanianDescription)
            ->assertJsonPath('default_locale', 'ro')
            ->assertJsonCount(1, 'extra_translations')
            ->assertJsonPath('extra_translations.0.locale', 'de')
            ->assertJsonPath('extra_translations.0.label', 'Deutsch')
            ->assertJsonPath('extra_translations.0.title', 'Kohlenstoff')
            ->assertJsonPath('extra_translations.0.tagline', null)
            ->assertJsonPath('extra_translations.0.description', 'Deutsche Beschreibung.');

        // Asking for an extra language as the site locale falls back to the usual texts.
        $this->getJson('/api/v1/public/content/carbon?locale=de')
            ->assertOk()
            ->assertJsonPath('description', $romanianDescription);
    }

    public function test_a_title_without_extra_languages_returns_an_empty_list(): void
    {
        $this->getJson('/api/v1/public/content/carbon?locale=en')
            ->assertOk()
            ->assertJsonPath('extra_translations', []);
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.$this->token];
    }

    private function payload(string $slug, array $overrides = []): array
    {
        return [
            'type' => Content::TYPE_DOCUMENTARY,
            'slug' => $slug,
            'default_locale' => 'ro',
            'status' => Content::STATUS_DRAFT,
            'title' => ['ro' => ucfirst($slug), 'ru' => ucfirst($slug), 'en' => ucfirst($slug)],
            'short_description' => ['ro' => 'Scurt.', 'ru' => 'Кратко.', 'en' => 'Short.'],
            'description' => ['ro' => 'Descriere.', 'ru' => 'Описание.', 'en' => 'Description.'],
            'poster_url' => 'https://example.com/poster.jpg',
            'backdrop_url' => 'https://example.com/backdrop.jpg',
            ...$overrides,
        ];
    }
}
