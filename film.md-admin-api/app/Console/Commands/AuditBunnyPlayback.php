<?php

namespace App\Console\Commands;

use App\Models\ContentFormat;
use App\Models\Offer;
use App\Services\BunnyLibraryResolver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;

class AuditBunnyPlayback extends Command
{
    protected $signature = 'bunny:audit-playback {--remote : Read video resolutions and library settings from Bunny (never modifies files/settings)}';

    protected $description = 'Audit quality isolation, direct URLs and Bunny storage/security settings without changing them';

    public function handle(BunnyLibraryResolver $libraries): int
    {
        $issues = 0;
        $formats = ContentFormat::query()->where('is_active', true)->where('format_type', ContentFormat::TYPE_MAIN)->get();
        if ($formats->isEmpty()) {
            $this->warn('No active main formats in this database. Production Bunny configuration was NOT verified.');
            $issues++;
        }
        foreach ($formats as $format) {
            if ($format->stream_url) {
                $this->warn("Format #{$format->id}: direct stream_url; verify CDN signatures and expiry, a URL in the database is not an access control.");
                $issues++;
            }
            if (! $format->bunny_video_id || ! $format->bunny_library_id) {
                continue;
            }
            $shared = $formats->where('bunny_library_id', $format->bunny_library_id)->where('bunny_video_id', $format->bunny_video_id)->pluck('quality')->unique();
            if ($shared->count() > 1) {
                $this->error("Format #{$format->id}: same Bunny video assigned to different paid qualities: ".$shared->implode(', '));
                $issues++;
            }
            if ($this->option('remote')) {
                $key = $libraries->forFormat($format)['api_key'];
                if (! $key) {
                    $this->warn("Format #{$format->id}: missing library API key; resolution check not performed.");
                    $issues++;

                    continue;
                }
                $response = Http::timeout(15)->withHeaders(['AccessKey' => $key])->get(rtrim(config('services.bunny.stream_base_url'), '/')."/library/{$format->bunny_library_id}/videos/{$format->bunny_video_id}");
                if (! $response->successful()) {
                    $this->warn("Format #{$format->id}: video metadata unavailable (HTTP {$response->status()}).");
                    $issues++;

                    continue;
                }
                $resolutions = $response->json('availableResolutions', '');
                preg_match_all('/\d+/', is_array($resolutions) ? implode(',', $resolutions) : (string) $resolutions, $matches);
                $max = $matches[0] ? max(array_map('intval', $matches[0])) : null;
                $cap = ['SD' => 480, 'HD' => 720, 'Full HD' => 1080, '4K' => 2160][$format->quality] ?? null;
                if ($max === null || $cap === null || $max > $cap) {
                    $this->error("Format #{$format->id}: configured {$format->quality}, Bunny maximum ".($max ?? 'unknown').'p; isolate assets or enforce a provider license policy.');
                    $issues++;
                }
            }
        }
        $manual = Offer::query()->where('is_active', true)->whereNotNull('playback_url')->where('playback_url', '!=', '')->count();
        if ($manual > 0) {
            $this->warn("{$manual} offer(s) expose manually configured playback URLs after purchase; their CDN access control must be audited too.");
            $issues++;
        }
        if ($this->option('remote')) {
            foreach ($formats->pluck('bunny_library_id')->filter()->unique() as $id) {
                $key = config('services.bunny.account_api_key');
                if (! $key) {
                    $this->warn("Library {$id}: account API key missing; storage and security settings not checked.");
                    $issues++;

                    continue;
                }
                $response = Http::timeout(15)->withHeaders(['AccessKey' => $key])->get(rtrim(config('services.bunny.cdn_api_base'), '/').'/videolibrary/'.$id);
                if (! $response->successful()) {
                    $this->warn("Library {$id}: settings unavailable (HTTP {$response->status()}).");
                    $issues++;

                    continue;
                }
                foreach (['KeepOriginalFiles', 'EnableMP4Fallback', 'EnableTokenAuthentication', 'EnableDRM'] as $setting) {
                    $value = $response->json($setting);
                    $this->line("Library {$id}: {$setting}=".json_encode($value));
                    if (($value !== false && in_array($setting, ['KeepOriginalFiles', 'EnableMP4Fallback'], true))
                        || ($value !== true && in_array($setting, ['EnableTokenAuthentication', 'EnableDRM'], true))) {
                        $issues++;
                    }
                }
            }
        }
        $this->info("Audit finished: {$issues} item(s) require review. No files or settings were modified.");

        return $issues > 0 ? self::FAILURE : self::SUCCESS;
    }
}
