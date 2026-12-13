<?php

use App\Mail\HolderMonthlyReportMail;
use App\Mail\ReportingPayoutsDueMail;
use App\Models\AdCreative;
use App\Models\AdEvent;
use App\Models\BackupRun;
use App\Models\Content;
use App\Models\ContentCreator;
use App\Models\PlatformSetting;
use App\Models\ReportingPeriod;
use App\Models\ReportingSale;
use App\Services\AdEventTrackingService;
use App\Services\AnalyticsBufferService;
use App\Services\Backups\BackupManager;
use App\Services\Backups\BackupRestorer;
use App\Services\Backups\BackupRunner;
use App\Services\Backups\BackupStepException;
use App\Services\BunnyStatsService;
use App\Services\CleanedFormatRestoreService;
use App\Services\ContentSearchService;
use App\Services\FundingLedgerBackfill;
use App\Services\ImdbRatingService;
use App\Services\MediaUploadService;
use App\Services\MediaUrlMigrationService;
use App\Services\Payments\CyberSource\CaptureTrackingService;
use App\Services\Payments\CyberSource\CyberSourceSdkFactory;
use App\Services\Payments\CyberSource\EvidenceExporter;
use App\Services\Payments\PaymentHealthService;
use App\Services\Payments\TopUpPaymentGateway;
use App\Services\Reporting\HolderSettlementService;
use App\Services\RightsReportingService;
use App\Services\StorefrontCacheService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('reporting:sync', function (RightsReportingService $reporting) {
    $result = $reporting->syncAll();
    $this->info("Captured {$result['captured']} new sales, repaired {$result['repaired']}, still pending {$result['still_pending']}.");

    return self::SUCCESS;
})->purpose('Capture new purchases into rights reporting and repair any sale left without a contract/fiscal profile');

Artisan::command('reporting:recalculate-open {--dry-run : Only count the sales}', function (RightsReportingService $reporting) {
    // Recalculates every sale of a month that is not closed with the current engine (one-off after
    // a change of the calculation rules, e.g. the recovery schema v3). Closed months are frozen.
    $count = 0;
    $frozen = 0;
    ReportingSale::query()->orderBy('id')->chunkById(200, function ($sales) use ($reporting, &$count, &$frozen): void {
        foreach ($sales as $sale) {
            if ($reporting->isFrozen($sale)) {
                $frozen++;

                continue;
            }
            $count++;
            if (! $this->option('dry-run')) {
                DB::transaction(fn () => $reporting->recalculate($sale));
            }
        }
    });
    $this->info(($this->option('dry-run') ? 'Ar fi recalculate: ' : 'Recalculate: ')."{$count} vânzări; în luni închise (neatinse): {$frozen}.");
})->purpose('Recalculate the sales of open months with the current recovery-schema engine');

Artisan::command('reporting:send-monthly-reports {month? : YYYY-MM, default the previous month} {--force : Send again}', function (HolderSettlementService $settlements, ?string $month = null) {
    // Art. 6.27: every titular gets its monthly report by the 8th of the next month, whatever the amount.
    $month ??= now()->subMonthNoOverflow()->format('Y-m');
    $sent = (array) (PlatformSetting::getValue('reporting_monthly_reports_sent', [])[$month] ?? []);
    $label = Carbon::createFromFormat('Y-m-d', $month.'-01')->locale('ro')->translatedFormat('F Y');
    $url = rtrim((string) config('backups.admin_url'), '/').'/reporting';
    $count = 0;
    ContentCreator::query()->with('user')->where('is_active', true)->get()->each(function (ContentCreator $holder) use ($settlements, $month, &$sent, $label, $url, &$count): void {
        $email = $holder->user?->email ?: $holder->email;
        if (! $email || (in_array($holder->id, $sent, true) && ! $this->option('force'))) {
            return;
        }
        Mail::to($email)->send(new HolderMonthlyReportMail($holder->name, $label, $settlements->statement($holder, $month), $url));
        $sent[] = $holder->id;
        $count++;
    });
    $all = (array) PlatformSetting::getValue('reporting_monthly_reports_sent', []);
    $all[$month] = array_values(array_unique($sent));
    PlatformSetting::setValue('reporting_monthly_reports_sent', $all);
    $this->info("Rapoarte trimise pentru {$month}: {$count}.");
})->purpose('Email every titular that its monthly report is ready (contract art. 6.27)');

Artisan::command('reporting:payouts-due {month? : YYYY-MM, default the previous month}', function (HolderSettlementService $settlements, ?string $month = null) {
    // Art. 6.29: payouts by the 20th — tell the team what is due and what is missing.
    $month ??= now()->subMonthNoOverflow()->format('Y-m');
    $recipients = config('services.reporting.alert_emails') ?: config('services.payments.alert_emails');
    if (empty($recipients)) {
        $this->warn('REPORTING_ALERT_EMAILS / PAYMENTS_ALERT_EMAILS nu sunt setate.');

        return;
    }
    $due = $settlements->statements($month)->filter(fn (array $s) => $s['available'] > 0)->values()->all();
    [$start, $end] = HolderSettlementService::monthBounds($month);
    $unvalidated = ReportingSale::query()->whereBetween('purchased_at', [$start, $end])->where('calculation_status', '!=', 'calculated')->count();
    $label = Carbon::createFromFormat('Y-m-d', $month.'-01')->locale('ro')->translatedFormat('F Y');
    Mail::to($recipients)->send(new ReportingPayoutsDueMail($label, $due, $unvalidated, ReportingPeriod::isClosed($month)));
    $this->info('Titulari de plătit: '.count($due));
})->purpose('Alert the team of the payouts due to titulari by the 20th (contract art. 6.29)');

Artisan::command('search:reindex-content', function (ContentSearchService $contentSearch) {
    $indexed = $contentSearch->reindex();
    $driver = config('search.driver');

    if ($driver !== 'meilisearch') {
        $this->warn("Search driver is set to [{$driver}]. Set SEARCH_DRIVER=meilisearch to build the index.");

        return self::SUCCESS;
    }

    $this->info("Reindexed {$indexed} published titles into [".config('search.indexes.content.uid').'].');

    return self::SUCCESS;
})->purpose('Rebuild the public content index used by storefront search');

Artisan::command('analytics:flush-buffers', function (AnalyticsBufferService $buffer) {
    $video = $buffer->flushVideoAggregatesToDatabase();
    $ads = $buffer->flushAdAggregatesToDatabase();

    $this->info("Flushed {$video} video aggregate keys and {$ads} ad aggregate keys from Redis to analytics DB.");

    return self::SUCCESS;
})->purpose('Flush buffered Redis analytics aggregates into analytics database tables');

Artisan::command('analytics:recalculate-costs {month?}', function (AnalyticsBufferService $buffer, ?string $month = null) {
    $result = $buffer->recalculateMonthlyCosts($month);

    $this->info("Recalculated costs for {$result['month']}: {$result['videos']} video rows, {$result['creators']} creator statements.");

    return self::SUCCESS;
})->purpose('Recalculate monthly content costs and creator statements from analytics aggregates');

Artisan::command('bunny:pull-stats {date? : YYYY-MM-DD, defaults to yesterday}', function (BunnyStatsService $stats, ?string $date = null) {
    $target = $date !== null ? Carbon::parse($date) : Carbon::yesterday();

    $stream = $stats->pullStreamStatsForDate($target);
    $cdn = $stats->pullCdnStatsForDate($target);
    $storage = $stats->pullStorageSnapshotForDate($target);

    $this->info(sprintf(
        'Bunny stats for %s — stream: %d videos synced, cdn: %s, storage: %s',
        $target->toDateString(),
        $stream,
        $cdn ? 'ok' : 'skipped/failed',
        $storage ? 'ok' : 'skipped/failed',
    ));

    return self::SUCCESS;
})->purpose('Pull daily Bunny stats (Stream + CDN + Storage) and store snapshots');

Artisan::command('imdb:sync-ratings {--slug= : Only this title}', function (ImdbRatingService $imdb, ContentSearchService $search, StorefrontCacheService $storefrontCache) {
    if (! $imdb->isConfigured()) {
        $this->warn('OMDB_API_KEY is not set; IMDb ratings were not synced.');

        return 1;
    }

    $query = Content::query()->whereNotNull('imdb_id')->orderBy('id');
    if ($slug = $this->option('slug')) {
        $query->where('slug', $slug);
    }

    $changed = [];
    $checked = 0;
    foreach ($query->cursor() as $content) {
        $checked++;
        if ($imdb->sync($content)) {
            $changed[] = $content->id;
            $this->line(sprintf('%s: %s', $content->slug, $content->imdb_rating ?? '—'));
        }
    }

    if ($changed !== []) {
        $search->syncContentIds($changed);
        $storefrontCache->clear();
    }

    $this->info(sprintf('IMDb ratings: %d checked, %d changed.', $checked, count($changed)));

    return 0;
})->purpose('Refresh IMDb ratings (from OMDb) for every title with an IMDb id');

Artisan::command('reporting:rebuild-funding {--all-sales : Recalculate every sale, not only those from before v2}', function (FundingLedgerBackfill $backfill) {
    $lots = $backfill->rebuildLots();
    $this->info(sprintf('Funding ledger: %d wallets replayed, %d lots, %d allocations.', $lots['wallets'], $lots['lots'], $lots['allocations']));

    $sales = $backfill->recalculateSales((bool) $this->option('all-sales'));
    $this->info(sprintf('Reporting: %d sales recalculated with the contract formula (%s).', $sales['recalculated'], RightsReportingService::CALCULATION_VERSION));
})->purpose('Rebuild wallet funding lots from history and recalculate reporting sales (contract cap. 6)');

Artisan::command('content:restore-cleaned-formats {--apply : Reactivate the formats (default: only list them)}', function (CleanedFormatRestoreService $restorer, ContentSearchService $search, StorefrontCacheService $storefrontCache) {
    // Repair for the titles the removed weekly format cleanup switched off (see CleanedFormatRestoreService).
    $formats = $restorer->restorableFormats();
    if ($formats->isEmpty()) {
        $this->info('Niciun format dezactivat de cleanup de reactivat.');

        return self::SUCCESS;
    }

    $this->table(['Format', 'Titlu', 'Status titlu', 'Tip', 'Calitate', 'Bunny video'], $formats->map(fn ($format): array => [
        $format->id,
        $format->content?->title,
        $format->content?->status,
        $format->format_type,
        $format->quality,
        $format->bunny_video_id,
    ])->all());

    if (! $this->option('apply')) {
        $this->warn("Dry-run: {$formats->count()} format(e) ar fi reactivate. Rulează din nou cu --apply.");

        return self::SUCCESS;
    }

    $restored = $restorer->restore($formats);
    $search->syncContentIds($formats->pluck('content_id')->all());
    $storefrontCache->clear();
    $this->info("Reactivate: {$restored} format(e) în {$formats->pluck('content_id')->unique()->count()} titlu(ri).");

    return self::SUCCESS;
})->purpose('Reactivate the Bunny formats the former unused-format cleanup switched off on titles still in the catalog');

Artisan::command(
    'media:migrate-cdn-urls {--from= : Legacy public CDN base URL} {--to= : New public CDN base URL} {--apply : Persist the replacements}',
    function (MediaUrlMigrationService $migration) {
        $from = (string) ($this->option('from') ?: config('filesystems.disks.s3.legacy_url'));
        $to = (string) ($this->option('to') ?: config('filesystems.disks.s3.url'));
        $apply = (bool) $this->option('apply');

        if ($from === '' || $to === '') {
            $this->error('Set AWS_LEGACY_URL and AWS_URL, or provide both --from and --to.');

            return self::FAILURE;
        }

        try {
            $result = $migration->migrate($from, $to, $apply);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $rows = collect($result['by_table'])
            ->map(fn (array $stats, string $table): array => [
                $table,
                $stats['records'],
                $stats['urls'],
            ])
            ->values()
            ->all();

        if ($rows !== []) {
            $this->table(['Table', 'Records', 'URLs'], $rows);
        }

        $mode = $apply ? 'Applied' : 'Dry-run';
        $this->info("{$mode}: {$result['urls']} URL(s) in {$result['records']} record(s).");

        if (! $apply && $result['urls'] > 0) {
            $this->warn('No data was changed. Run the same command with --apply after reviewing the totals.');
        }

        return self::SUCCESS;
    },
)->purpose('Safely migrate stored media URLs from a legacy R2 origin to the production CDN');

Artisan::command('ads:relocate-creatives {--apply : Copy the files and update the creatives}', function (MediaUploadService $media) {
    $apply = (bool) $this->option('apply');
    $moved = 0;

    // Mobile browsers with built-in blocking (Brave, Samsung Internet, Opera,
    // Safari content blockers) drop any media request whose path contains
    // "/ads/", so creatives uploaded before the upload directory changed never
    // play there. Copy them under the neutral directory new uploads already use.
    AdCreative::query()
        ->where('media_url', 'like', '%/ads/%')
        ->orderBy('id')
        ->each(function (AdCreative $creative) use ($media, $apply, &$moved): void {
            $from = $media->pathFromUrl((string) $creative->media_url);
            if ($from === null) {
                $this->warn("Creative #{$creative->id}: not on our CDN, skipped ({$creative->media_url}).");

                return;
            }

            $to = 'media/spots/'.basename($from);
            $this->line("Creative #{$creative->id}: {$from} -> {$to}");

            if ($apply) {
                $disk = Storage::disk('s3');
                if (! $disk->exists($to)) {
                    $disk->copy($from, $to);
                }
                $creative->update(['media_url' => $media->publicUrl($to)]);
            }

            $moved++;
        });

    $this->info(($apply ? 'Relocated' : 'Would relocate')." {$moved} creative(s).");
    if (! $apply && $moved > 0) {
        $this->warn('No data was changed. Run again with --apply.');
    }

    return self::SUCCESS;
})->purpose('Move ad creatives off "/ads/" CDN paths that mobile content blockers drop');

Artisan::command('analytics:flush-ad-aggregates', function (AdEventTrackingService $tracking) {
    $count = $tracking->flushAggregatesToDatabase();
    $this->info("Flushed {$count} ad aggregate keys from Redis to ad_event_aggregates.");

    return self::SUCCESS;
})->purpose('Flush buffered ad event aggregates from Redis into ad_event_aggregates');

Artisan::command('ad-events:prune {--days=7}', function () {
    $days = (int) $this->option('days');
    $deleted = AdEvent::query()
        ->where('occurred_at', '<', now()->subDays($days))
        ->delete();
    $this->info("Pruned {$deleted} ad_events older than {$days} days.");

    return self::SUCCESS;
})->purpose('Prune raw ad_events older than N days (default 7)');

Artisan::command('payments:health', function (PaymentHealthService $health) {
    $alerted = $health->alert();
    $this->info($alerted > 0 ? "Alerted {$alerted} payment issue(s)." : 'No new payment issues.');

    return self::SUCCESS;
})->purpose('Alert the team about stuck payments, unknown refunds and failed releases');

Artisan::command('payments:cybersource-check {--transport= : official or builtin (default: the configured one)}', function (CyberSourceSdkFactory $sdk) {
    // Read-only: a transaction search by a reference nobody uses. It proves the credentials, the
    // transport and (official) the MLE configuration work, without touching any payment.
    if ($this->option('transport')) {
        config(['services.cybersource.transport' => $this->option('transport')]);
    }
    $this->info('Transport: '.$sdk->transportName().' · mediu: '.($sdk->isProduction() ? 'production' : 'test').' · MLE cereri: '.($sdk->transportName() === CyberSourceSdkFactory::TRANSPORT_OFFICIAL && $sdk->requestMleEnabled() ? 'da' : 'nu'));
    try {
        $result = $sdk->make('MDL')->searchByReference('FLM-HEALTHCHECK-'.now()->format('YmdHis'));
    } catch (Throwable $exception) {
        $this->error('Eșec: '.$exception::class.': '.$exception->getMessage());

        return self::FAILURE;
    }
    $this->info('OK: CyberSource a răspuns ('.count($result['transactions'] ?? []).' tranzacții găsite pentru referința de test).');

    return self::SUCCESS;
})->purpose('Check the CyberSource credentials and transport with a read-only search');

Artisan::command(
    'payments:evidence {top-up : UUID, referință FLM…, ID CyberSource sau ID-ul plății} {--case= : Codul cazului din lista băncii, ex. T-UC-03} {--notes= : Note pentru bancă} {--number= : Numărul fișierului (scenario-NN)} {--out= : Dosarul de ieșire (implicit storage/app/bank-evidence)} {--refresh : Citește întâi starea capture-ului de la CyberSource}',
    function (EvidenceExporter $exporter, CaptureTrackingService $captures) {
        $topUp = $exporter->find((string) $this->argument('top-up'));
        if ($topUp === null) {
            $this->error('Nu am găsit plata cu cardul: '.$this->argument('top-up'));

            return self::FAILURE;
        }

        if ($this->option('refresh') && $captures->captureId($topUp) !== null) {
            $status = $captures->check($topUp);
            $this->info('Starea capture-ului la CyberSource: '.($status ?? 'necunoscută'));
            $topUp->refresh();
        }

        $number = $this->option('number') !== null ? (int) $this->option('number') : null;
        $data = $exporter->export($topUp, $this->option('case') ?: null, $this->option('notes') ?: null, $number);

        $dir = rtrim((string) ($this->option('out') ?: storage_path('app/bank-evidence')), '/');
        if (! is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $name = $number !== null ? sprintf('scenario-%02d.json', $number) : 'scenario-'.preg_replace('/[^A-Za-z0-9_-]+/', '_', (string) ($data['case'] ?? $topUp->provider_reference)).'.json';
        $path = $dir.'/'.$name;
        file_put_contents($path, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

        $this->table(['Câmp', 'Valoare'], [
            ['Caz', $data['case'] ?? '—'],
            ['Referință', $data['reference']],
            ['Autorizare', $data['bankIDs']['auth_request_id'] ?? '—'],
            ['Capture', $data['bankIDs']['capture_request_id'] ?? '—'],
            ['Stare capture', $data['state']['capture_status'] ?? '—'],
            ['Bonuri trimise', (string) $data['receipt_count']],
            ['Stare caz', $data['case_status']],
            ['Evenimente', (string) count($data['evidence_events'])],
        ]);
        $this->info('Scris: '.$path);

        if ($data['case_status'] !== 'VERIFIED_TEST_PAYMENT') {
            $this->warn('Cazul nu e încă complet ('.$data['case_status'].'). Capture-ul ajunge la TRANSMITTED după batch-ul zilnic: rulați din nou cu --refresh a doua zi.');
        }

        return self::SUCCESS;
    },
)->purpose('Export one card payment as a Victoriabank test-case evidence file (JSON)');

Artisan::command('payments:track-captures {--limit=100}', function (CaptureTrackingService $captures) {
    $stats = $captures->track((int) $this->option('limit'));
    $this->info(sprintf('Capture-uri verificate: %d · transmise în clearing: %d · încă în așteptare: %d · fără răspuns: %d.', $stats['checked'], $stats['transmitted'], $stats['pending'], $stats['errors']));

    return self::SUCCESS;
})->purpose('Follow captured card payments until CyberSource transmits them to clearing (TRANSMITTED)');

Artisan::command('payments:poll-topups {--limit=50}', function (TopUpPaymentGateway $payments) {
    foreach ($payments->pollPendingTopUps((int) $this->option('limit')) as $provider => $stats) {
        $this->info($provider.': '.collect($stats)->map(fn (int $count, string $key): string => "{$key} {$count}")->implode(', ').'.');
    }

    return self::SUCCESS;
})->purpose('Settle pending wallet top-ups (pay.filmoteca.md, Victoriabank MIA) whose notification never arrived');

Artisan::command('backups:run {--component=* : database, analytics, redis, media (default: the ones enabled in admin)}', function (BackupManager $manager, BackupRunner $runner) {
    try {
        $components = $this->option('component') ?: null;
        $run = $manager->queueBackup('cli', null, $components, dispatch: false);
    } catch (BackupStepException $exception) {
        $this->error($exception->getMessage());

        return self::FAILURE;
    }

    $this->info("Backup {$run->name} pornit…");
    $run = $runner->run($run);
    if (in_array($run->status, [BackupRun::STATUS_COMPLETED, BackupRun::STATUS_PARTIAL], true)) {
        $manager->prune();
    }

    $this->line($run->log ?? '');

    return $run->status === BackupRun::STATUS_COMPLETED ? self::SUCCESS : self::FAILURE;
})->purpose('Run a backup now, in this process (same as "Backup acum" in the admin)');

Artisan::command('backups:schedule', function (BackupManager $manager) {
    $run = $manager->tick();
    if ($run !== null) {
        $this->info("Scheduled backup {$run->name} queued.");
    }

    return self::SUCCESS;
})->purpose('Queue a backup when the schedule configured in the admin is due');

Artisan::command('backups:monitor', function (BackupManager $manager) {
    $result = $manager->monitor();
    $this->info("Recovered {$result['recovered']} stuck run(s)".($result['stale_alert'] ? ', stale alert sent.' : '.'));

    return self::SUCCESS;
})->purpose('Fail backups whose worker died and alert when no backup succeeded recently');

Artisan::command('backups:prune', function (BackupManager $manager) {
    $pruned = $manager->prune();
    $this->info('Pruned '.count($pruned).' backup(s).');

    return self::SUCCESS;
})->purpose('Apply the backup retention policy configured in the admin');

Artisan::command(
    'backups:restore {run : Backup name or id} {--component=database : database or analytics} {--no-safety-backup : Skip the backup taken right before restoring} {--force : Do not ask for confirmation}',
    function (BackupRestorer $restorer, BackupRunner $runner) {
        $identifier = (string) $this->argument('run');
        $source = BackupRun::query()
            ->where('type', BackupRun::TYPE_BACKUP)
            ->where(fn ($query) => $query->where('name', $identifier)->orWhere('id', ctype_digit($identifier) ? (int) $identifier : 0))
            ->first();

        if ($source === null) {
            $this->error("Backup-ul {$identifier} nu există.");

            return self::FAILURE;
        }

        $component = (string) $this->option('component');
        $database = DB::connection($runner->connectionFor($component))->getDatabaseName();

        $this->warn("Restaurarea înlocuiește TOATE datele din baza {$database} cu cele din {$source->name} ({$source->created_at}).");
        $this->warn('Oprește înainte containerele app, queue, scheduler și backup-worker, ca nimeni să nu scrie în bază.');

        if (! $this->option('force') && $this->ask("Scrie numele bazei ({$database}) pentru confirmare") !== $database) {
            $this->error('Confirmare greșită. Nu s-a modificat nimic.');

            return self::FAILURE;
        }

        try {
            $restorer->restore($source, $component, fn (string $line) => $this->line($line), ! $this->option('no-safety-backup'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Restaurare reușită. Rulează apoi: php artisan optimize:clear && php artisan search:reindex-content');

        return self::SUCCESS;
    },
)->purpose('Restore a backup over the live PostgreSQL database (takes a safety backup first)');

Schedule::command('reporting:sync')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('reporting:send-monthly-reports')->monthlyOn(5, '09:00');
Schedule::command('reporting:payouts-due')->monthlyOn(15, '09:00');
Schedule::command('analytics:flush-buffers')->everyTenMinutes();
Schedule::command('analytics:flush-ad-aggregates')->everyTenMinutes();
Schedule::command('ad-events:prune --days=7')->dailyAt('03:00');
Schedule::command('payments:poll-topups --limit=50')->everyMinute()->withoutOverlapping();
Schedule::command('payments:track-captures')->hourlyAt(17)->withoutOverlapping();
Schedule::command('payments:health')->everyTenMinutes()->withoutOverlapping();
Schedule::command('rentals:remind-unstarted')->hourly()->withoutOverlapping();
Schedule::command('analytics:recalculate-costs')->hourly();
Schedule::command('bunny:pull-stats')->dailyAt('01:30');
Schedule::command('imdb:sync-ratings')->dailyAt('05:15')->withoutOverlapping();
Schedule::command('backups:schedule')->everyMinute()->withoutOverlapping();
Schedule::command('backups:monitor')->hourly();
Schedule::command('backups:prune')->dailyAt('04:30');
