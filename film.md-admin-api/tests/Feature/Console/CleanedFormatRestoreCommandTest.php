<?php

namespace Tests\Feature\Console;

use App\Models\AuditLog;
use App\Models\Content;
use App\Models\ContentFormat;
use App\Services\CleanedFormatRestoreService;
use App\Services\PlaybackAccessService;
use Database\Seeders\AccessControlSeeder;
use Database\Seeders\ContentSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * The former weekly "unused format" cleanup switched off the Bunny formats of titles nobody had
 * watched in 30 days, so published titles dropped off the storefront and the Home carousel
 * ("NU APARE PUBLIC"). It is gone; the restore command repairs the titles it already hit.
 */
class CleanedFormatRestoreCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed([AccessControlSeeder::class, TaxonomySeeder::class, ContentSeeder::class]);
    }

    public function test_the_unused_format_cleanup_no_longer_exists_or_runs(): void
    {
        $this->assertArrayNotHasKey('content:cleanup-unused-formats', Artisan::all());

        Artisan::call('schedule:list');
        $this->assertStringNotContainsString('cleanup-unused-formats', Artisan::output());
    }

    public function test_restore_reactivates_formats_the_cleanup_switched_off(): void
    {
        $content = Content::query()->where('slug', 'carbon')->firstOrFail();
        $content->offers()->update(['playback_url' => null]);
        $content->formats()->delete();

        // What production has now: the cleanup switched the format off, then the title was saved
        // again in the admin, which re-created the format with a new id (still inactive).
        $format = $content->formats()->create([
            'quality' => 'HD',
            'format_type' => ContentFormat::TYPE_MAIN,
            'bunny_library_id' => '123',
            'bunny_video_id' => 'carbon-hd',
            'is_active' => false,
            'is_default' => true,
        ]);
        $this->cleanupAuditEntry($format->id + 1000, 'carbon-hd');

        // Switched off by hand, never by the cleanup: must stay off.
        $manual = $content->formats()->create([
            'quality' => '4K',
            'format_type' => ContentFormat::TYPE_MAIN,
            'bunny_library_id' => '123',
            'bunny_video_id' => 'carbon-4k',
            'is_active' => false,
        ]);

        // Archived titles are left alone.
        $archived = Content::query()->where('slug', 'teambuilding')->firstOrFail();
        $archived->update(['status' => Content::STATUS_ARCHIVED]);
        $archivedFormat = $archived->formats()->create([
            'quality' => 'HD',
            'format_type' => ContentFormat::TYPE_MAIN,
            'bunny_library_id' => '123',
            'bunny_video_id' => 'teambuilding-hd',
            'is_active' => false,
        ]);
        $this->cleanupAuditEntry($archivedFormat->id, 'teambuilding-hd');

        $access = app(PlaybackAccessService::class);
        $this->assertFalse($access->hasConfiguredPlaybackSource($content->fresh()));

        $this->artisan('content:restore-cleaned-formats')->assertSuccessful();
        $this->assertFalse($format->fresh()->is_active);

        $this->artisan('content:restore-cleaned-formats', ['--apply' => true])->assertSuccessful();

        $this->assertTrue($format->fresh()->is_active);
        $this->assertFalse($manual->fresh()->is_active);
        $this->assertFalse($archivedFormat->fresh()->is_active);
        $this->assertTrue($access->hasConfiguredPlaybackSource($content->fresh()));
        $this->assertSame(1, AuditLog::query()->where('action', CleanedFormatRestoreService::RESTORE_AUDIT_ACTION)->count());

        $this->artisan('content:restore-cleaned-formats')
            ->expectsOutputToContain('Niciun format')
            ->assertSuccessful();
    }

    protected function cleanupAuditEntry(int $formatId, string $videoId): void
    {
        AuditLog::query()->create([
            'action' => CleanedFormatRestoreService::CLEANUP_AUDIT_ACTION,
            'entity_type' => 'content_format',
            'entity_id' => (string) $formatId,
            'payload' => [
                'reason' => 'No views in last 30 days',
                'previous' => ['is_active' => true, 'bunny_library_id' => '123', 'bunny_video_id' => $videoId],
                'deleted_remote' => false,
            ],
        ]);
    }
}
