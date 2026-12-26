<?php

use App\Domain\Analytics\ReadModel\AnalyticsFactMaterializer;
use App\Domain\Assistant\Intelligence\AssistantAnalysisPipeline;
use App\Domain\Assistant\Intelligence\AssistantBriefService;
use App\Domain\Assistant\Performance\RefreshAssistantAnalyticsJob;
use App\Domain\SmartOrdering\LoyaltyService;
use App\Domain\SmartOrdering\SmartOrderingAnalyticsService;
use App\Domain\SmartOrdering\SmartOrderingRevisionService;
use App\Domain\SmartOrdering\WhatsApp\SmartOrderingScheduledReminderService;
use App\Domain\WhatsApp\CampaignService;
use App\Domain\WhatsApp\CertificationAuthority;
use App\Domain\WhatsApp\StateManager;
use App\Domain\WhatsApp\TransportRetryService;
use App\Enterprise\Scheduling\EnterpriseSchedulerAdapter;
use App\Models\User;
use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanConvergence;
use App\Services\Arkan\ArkanCurrentStockSync;
use App\Services\Arkan\ArkanDirectSqlSource;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanLegacyTlsOdbcConfig;
use App\Services\Arkan\ArkanLivePreviewSync;
use App\Services\Arkan\ArkanOperationalAccess;
use App\Services\Arkan\ArkanOperationalSync;
use App\Services\Arkan\ArkanReferenceSync;
use App\Services\Arkan\ArkanRepresentativeDriverProjection;
use App\Services\Arkan\ArkanRuntimeOrchestrator;
use App\Services\Arkan\ArkanSyncScheduleService;
use App\Services\B2BVanFulfillmentCutoverService;
use App\Services\B2BVanFulfillmentMigrationAudit;
use App\Services\FlashOfferNotificationDispatcher;
use App\Services\FlashOfferService;
use App\Services\MobileReleaseArtifactMirror;
use App\Services\NotificationCampaignDispatcher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('foodex:arkan-dispatch-due', function (ArkanSyncScheduleService $schedules): int {
    $queued = $schedules->dispatchDue(true);
    $this->info("Queued {$queued} due Arkan synchronization(s).");

    return 0;
})->purpose('Queue only approved, due Arkan schedules with a safe asynchronous worker.');

Schedule::command('foodex:arkan-dispatch-due')
    ->everyMinute()
    ->withoutOverlapping(2)
    ->when(fn () => config('queue.default') === 'redis');

Artisan::command('foodex:version', function (): void {
    $this->info(trim((string) @file_get_contents(base_path('../VERSION'))));
});

Artisan::command(
    'foodex:analytics-refresh {--from= : Backfill start date, YYYY-MM-DD} {--to= : Backfill end date, YYYY-MM-DD} {--store=* : Restrict to one or more store IDs}',
    function (AnalyticsFactMaterializer $materializer): int {
        $storeIds = collect((array) $this->option('store'))
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
        $from = trim((string) ($this->option('from') ?? ''));
        $to = trim((string) ($this->option('to') ?? ''));

        if (($from === '') !== ($to === '')) {
            $this->error('Provide both --from and --to for an analytics backfill.');

            return 2;
        }

        $result = $from !== ''
            ? $materializer->backfill($from, $to, $storeIds)
            : $materializer->refreshIncremental($storeIds);

        $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return 0;
    },
)->purpose('Materialize bounded canonical AI analytics facts without granting the model SQL access.');

Schedule::job(new RefreshAssistantAnalyticsJob)
    ->everyFifteenMinutes()
    ->withoutOverlapping(10);

Artisan::command('foodex:assistant-analysis:coordinate', function (AssistantAnalysisPipeline $pipeline): int {
    $runId = $pipeline->coordinate();
    $this->line($runId === null
        ? 'FOODEX AI platform analysis is already current or has an active run.'
        : 'FOODEX AI platform analysis run #'.$runId.' is active.');

    return 0;
})->purpose('Create or resume one bounded background AI analysis run without waiting for the provider.');

Artisan::command('foodex:assistant-analysis:work', function (AssistantAnalysisPipeline $pipeline): int {
    $result = $pipeline->workOne();

    if ($result === null) {
        $this->line('No pending FOODEX AI analysis chunk.');

        return 0;
    }

    $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    return ($result['status'] ?? null) === 'failed' ? 1 : 0;
})->purpose('Process one bounded analysis chunk and wait for the configured AI agent response before completing it.');

Schedule::command('foodex:assistant-analysis:coordinate')
    ->everyTenMinutes()
    ->withoutOverlapping(2);

Schedule::command('foodex:assistant-analysis:work')
    ->everyMinute()
    ->runInBackground()
    ->withoutOverlapping(5);

Artisan::command(
    'foodex:assistant-intelligence-briefs {cadence=daily : daily or weekly} {--limit=200 : Maximum subscriptions processed per run}',
    function (AssistantBriefService $briefs): int {
        $cadence = strtolower(trim((string) $this->argument('cadence')));
        if (! in_array($cadence, ['daily', 'weekly'], true)) {
            $this->error('Cadence must be daily or weekly.');

            return 2;
        }

        $count = $briefs->runCadence($cadence, (int) $this->option('limit'));
        $this->info("Delivered {$count} {$cadence} proactive intelligence brief(s).");

        return 0;
    },
)->purpose('Generate and deliver idempotent FOODEX proactive intelligence briefs through authorized in-app notifications.');

Schedule::command('foodex:assistant-intelligence-briefs daily --limit=200')
    ->dailyAt('07:00')
    ->timezone('Asia/Kuwait')
    ->withoutOverlapping(30);

Schedule::command('foodex:assistant-intelligence-briefs weekly --limit=200')
    ->weeklyOn(1, '07:15')
    ->timezone('Asia/Kuwait')
    ->withoutOverlapping(30);

Artisan::command('foodex:dispatch-scheduled-notifications', function (): void {
    $count = app(NotificationCampaignDispatcher::class)->dispatchDue();
    $this->info("Dispatched {$count} scheduled notification campaign(s).");
});

Schedule::command('foodex:dispatch-scheduled-notifications')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command(
    'foodex:publish-scheduled-smart-ordering {--limit=25 : Maximum due revisions published per scheduler tick}',
    function (SmartOrderingRevisionService $revisions): int {
        $count = $revisions->dispatchDueScheduled((int) $this->option('limit'));
        $this->info("Published {$count} scheduled Smart Ordering revision(s).");

        return 0;
    },
)->purpose('Publish one bounded slice of due Smart Ordering revisions through the existing Laravel scheduler.');

Schedule::command('foodex:publish-scheduled-smart-ordering --limit=25')
    ->everyMinute()
    ->withoutOverlapping(2);

Artisan::command(
    'foodex:dispatch-enterprise-outbox {--limit=50 : Maximum Enterprise outbox rows claimed per scheduler tick}',
    function (EnterpriseSchedulerAdapter $enterprise): int {
        $count = $enterprise->dispatchDue((int) $this->option('limit'));
        $this->info("Dispatched {$count} Enterprise outbox message(s).");

        return 0;
    },
)->purpose('Dispatch one bounded Enterprise outbox slice through the existing FOODEX scheduler contract.');

Schedule::command('foodex:dispatch-enterprise-outbox --limit=50')
    ->everyMinute()
    ->withoutOverlapping(2);

Artisan::command('foodex:dispatch-flash-offer-notifications', function (): void {
    $count = app(FlashOfferNotificationDispatcher::class)->dispatchDue();
    $this->info("Dispatched {$count} Flash offer notification channel(s).");
});

Schedule::command('foodex:dispatch-flash-offer-notifications')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command(
    'foodex:certify-whatsapp-ga {user : SUPER_ADMIN user ID} {revision : Current WhatsApp module revision}',
    function (StateManager $manager): int {
        $user = User::query()->find((int) $this->argument('user'));
        if ($user === null) {
            $this->error('Certification actor not found.');

            return 2;
        }

        try {
            $manager->certifyGaReady($user, (int) $this->argument('revision'));
        } catch (Throwable $exception) {
            $this->error('WhatsApp GA certification rejected: '.$exception->getMessage());

            return 1;
        }

        $reference = app(CertificationAuthority::class)->validEvidenceReference();
        $this->info('WhatsApp CRM promoted to GA_READY with certificate '.$reference.'.');
        $this->warn('Emergency outbound stop is engaged. Production remains disabled until explicit Super Admin activation.');

        return 0;
    },
)->purpose('Apply the source-controlled #1407 WhatsApp CRM GA certificate without enabling production.');

Artisan::command('foodex:dispatch-smart-ordering-whatsapp-reminders', function (SmartOrderingScheduledReminderService $reminders): void {
    $count = $reminders->dispatchDue();
    $this->info("Queued {$count} Smart Ordering WhatsApp reminder(s).");
});

Schedule::command('foodex:dispatch-smart-ordering-whatsapp-reminders')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('foodex:retry-whatsapp-transport', function (TransportRetryService $retry): void {
    $count = $retry->dispatchDue();
    $this->info("Dispatched {$count} due WhatsApp transport retry job(s).");
});

Schedule::command('foodex:retry-whatsapp-transport')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('foodex:dispatch-whatsapp-campaigns', function (CampaignService $campaigns): void {
    $count = $campaigns->dispatchDue();
    $this->info("Queued {$count} WhatsApp campaign recipient(s).");
});

Schedule::command('foodex:dispatch-whatsapp-campaigns')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('foodex:prune-smart-ordering-analytics', function (SmartOrderingAnalyticsService $analytics): void {
    $count = $analytics->pruneExpired();
    $this->info("Pruned {$count} expired Smart Ordering analytics event(s).");
});

Schedule::command('foodex:prune-smart-ordering-analytics')
    ->dailyAt('03:20')
    ->withoutOverlapping();

Artisan::command('foodex:expire-smart-ordering-loyalty', function (LoyaltyService $loyalty): void {
    $count = $loyalty->expireAllDue();
    $this->info("Expired {$count} Smart Ordering loyalty point(s).");
});

Schedule::command('foodex:expire-smart-ordering-loyalty')
    ->hourly()
    ->withoutOverlapping();

Artisan::command('foodex:expire-flash-reservations', function (): void {
    $count = app(FlashOfferService::class)->expireDue();
    $this->info("Expired {$count} Flash reservation(s).");
});

Schedule::command('foodex:expire-flash-reservations')
    ->everyMinute()
    ->withoutOverlapping();

Artisan::command('foodex:audit-b2b-van-cutover {--json}', function (B2BVanFulfillmentMigrationAudit $audit): int {
    $report = $audit->report();

    if ((bool) $this->option('json')) {
        $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return 0;
    }

    $this->info('FOODEX B2B -> Van cutover dry-run (read-only)');
    $this->table(
        ['Metric', 'Count'],
        collect($report['counts'])->map(fn ($value, $key): array => [(string) $key, (int) $value])->values()->all(),
    );

    if ($report['rows'] !== []) {
        $this->table(
            ['Order', 'Channel', 'Expected', 'Issues'],
            collect($report['rows'])->map(fn (array $row): array => [
                $row['order_number'].' (#'.$row['order_id'].')',
                $row['channel'],
                $row['expected_actor'],
                implode(', ', $row['issues']),
            ])->all(),
        );
    }

    $this->warn('Dry-run only: no assignments or order state were modified.');

    return 0;
})->purpose('Inventory open B2B/B2C fulfillment actor contradictions without changing data.');

Artisan::command(
    'foodex:cutover-b2b-van {--apply : Apply the cutover} {--rollback= : Roll back one cutover run UUID} {--json}',
    function (
        B2BVanFulfillmentMigrationAudit $audit,
        B2BVanFulfillmentCutoverService $cutover,
    ): int {
        $apply = (bool) $this->option('apply');
        $rollback = trim((string) ($this->option('rollback') ?? ''));

        if ($apply && $rollback !== '') {
            $this->error('Choose either --apply or --rollback, not both.');

            return 2;
        }

        if ($rollback !== '') {
            $result = $cutover->rollback($rollback);
        } elseif ($apply) {
            $result = $cutover->apply();
        } else {
            $result = $audit->report();
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return 0;
        }

        if (! $apply && $rollback === '') {
            $this->info('FOODEX B2B -> Van cutover preview (read-only)');
            $this->table(
                ['Metric', 'Count'],
                collect($result['counts'])->map(
                    fn ($value, $key): array => [(string) $key, (int) $value]
                )->values()->all(),
            );
            $this->warn('Preview only. Re-run with --apply to perform the cutover.');

            return 0;
        }

        $this->info('FOODEX B2B -> Van cutover run '.$result['run_id']);
        $this->line('Status: '.$result['status']);
        $this->line('Snapshots: '.$result['snapshot_count']);

        if (isset($result['summary']['postflight'])) {
            $this->table(
                ['Postflight metric', 'Count'],
                collect($result['summary']['postflight'])->map(
                    fn ($value, $key): array => [(string) $key, (int) $value]
                )->values()->all(),
            );
        }

        if (isset($result['summary']['rollback'])) {
            $this->table(
                ['Rollback metric', 'Count'],
                collect($result['summary']['rollback'])->map(
                    fn ($value, $key): array => [(string) $key, (int) $value]
                )->values()->all(),
            );
        }

        return $result['status'] === 'partial_rollback' ? 3 : 0;
    }
)->purpose('Safely cut over open B2B fulfillment from Driver to Van with snapshots and rollback.');

require __DIR__.'/legacy_import.php';

Artisan::command('foodex:arkan-representative-drivers', function (ArkanRepresentativeDriverProjection $sync): int {
    $this->line(json_encode($sync->synchronize(), JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Provision pending native driver accounts without fabricated telephone numbers.');

Artisan::command('foodex:arkan-operational-retry {--errors} {--review}', function (ArkanOperationalSync $sync): int {
    $statuses = [];
    if ($this->option('errors')) {
        $statuses[] = 'error';
    }
    if ($this->option('review')) {
        $statuses[] = 'review';
    }
    if ($statuses === []) {
        $statuses = ['error', 'review'];
    }
    $this->line(json_encode(['retried' => $sync->retryJobs($statuses)], JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Re-queue failed or review Arkan operational jobs cleanly.');

if (app()->environment('local')) {

    Artisan::command('foodex:arkan-operational {--seed} {--seed-history} {--enable} {--disable} {--status} {--retry-errors} {--retry-review} {--limit=100} {--drain} {--partition=0} {--partitions=1}', function (ArkanOperationalSync $sync, ArkanConvergence $state): int {
        if ($this->option('disable')) {
            $state->save('operational.control', ['enabled' => false]);
            $this->info('Operational synchronization disabled');

            return 0;
        }
        if ($this->option('seed')) {
            $sync->seed();
        } if ($this->option('seed-history')) {
            $this->info('Queued history: '.$sync->seedHistory());
        }
        if ($this->option('enable')) {
            $sync->seed();
            $sync->seedHistory();
            $state->save('operational.control', ['enabled' => true]);
            $this->info('Operational synchronization enabled locally');
        }
        if ($this->option('retry-errors') || $this->option('retry-review')) {
            $statuses = [];
            if ($this->option('retry-errors')) {
                $statuses[] = 'error';
            }if ($this->option('retry-review')) {
                $statuses[] = 'review';
            }
            DB::table('arkan_operational_jobs')->whereIn('status', $statuses)->update(['status' => 'pending', 'reason' => null, 'updated_at' => now()]);
        }
        if ($this->option('status')) {
            $this->line(json_encode(['control' => $state->state('operational.control'), 'jobs' => $sync->health()], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));

            return 0;
        }
        if (! ($state->state('operational.control')['enabled'] ?? false)) {
            $this->warn('Operational sync is disabled. Use --enable after a complete snapshot.');

            return 0;
        }
        do {
            $r = $sync->run((int) $this->option('limit'), (int) $this->option('partition'), (int) $this->option('partitions'));
            $this->line(json_encode($r));
            if ($r['waiting'] ?? false) {
                sleep(2);
            }
        } while ($this->option('drain') && ($r['remaining'] ?? 0) > 0 && ! ($r['busy'] ?? false));

        return 0;
    })->purpose('Apply mapped local Arkan history without sending writes to Arkan.');
    Schedule::command('foodex:arkan-operational --limit=100')->everyFifteenSeconds()->runInBackground()->withoutOverlapping(10)->when(fn () => ! Cache::has('arkan.operational.initial_drain'));

    Artisan::command('foodex:arkan-customer-outbox-scan', function (ArkanConvergence $engine): int {
        $this->line(json_encode($engine->scanNativeCustomers()));

        return 0;
    });
    Schedule::command('foodex:arkan-customer-outbox-scan')->everyFifteenSeconds()->runInBackground()->withoutOverlapping(2);
}

$arkanReadAllowed = fn () => app(ArkanOperationalAccess::class)->canRead();
$arkanDedicatedWorker = fn () => config('queue.default') === 'redis' || app()->environment('local');
Artisan::command('foodex:arkan-cron-tick', function (ArkanRuntimeOrchestrator $orchestrator): int {
    $result = $orchestrator->tick();
    $this->info('Arkan cron tick ['.(string) ($result['status'] ?? 'ok').'] processed '.(int) ($result['dispatched'] ?? 0).' schedule(s).');

    return 0;
})->purpose('Shared-hosting cPanel safe cron tick for Arkan schedules, stale lease recovery, probes and heartbeat.');
Schedule::command('foodex:arkan-cron-tick')->everyMinute()->withoutOverlapping(2);
Artisan::command('foodex:arkan-production-customer-outbox', function (ArkanConvergence $engine): int {
    $this->line(json_encode($engine->scanNativeCustomers(), JSON_THROW_ON_ERROR));

    return 0;
});
Schedule::command('foodex:arkan-production-customer-outbox')->everyMinute()->runInBackground()->withoutOverlapping(2)
    ->when(fn () => $arkanDedicatedWorker() && ! app()->environment('local') && app(ArkanOperationalAccess::class)->canRead());

// Native production writes remain gated separately from read-only staging.
Artisan::command('foodex:arkan-production-materialize', function (ArkanOperationalSync $sync, ArkanConvergence $state): int {
    app(ArkanOperationalAccess::class)->assertMaterialization();
    foreach (['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'] as $table) {
        if (! isset($state->state('operational.snapshot.'.$table)['complete_at'])) {
            return 0;
        }
    }
    $control = $state->state('operational.control');
    if (array_key_exists('enabled', $control) && ! $control['enabled']) {
        return 0;
    }
    if (! isset($state->state('operational.production_bootstrap')['complete_at'])) {
        $sync->seed();
        $sync->seedHistory();
        $state->save('operational.production_bootstrap', ['complete_at' => now()->toIso8601String()]);
    }
    if (! ($control['enabled'] ?? false)) {
        $state->save('operational.control', ['enabled' => true]);
    }
    $this->line(json_encode($sync->run(100), JSON_THROW_ON_ERROR));

    return 0;
});
Schedule::command('foodex:arkan-production-materialize')->everyMinute()->runInBackground()->withoutOverlapping(120)->when(fn () => ! app()->environment('local') && app(ArkanOperationalAccess::class)->canMaterialize());

// Disabled integrations and web heartbeat must not hold schedule:run open for a minute.
$arkanFrequency = app()->runningInConsole() && (app()->environment('local') || (config('arkan.allow_real_source_trials', false) && config('arkan.allow_operational_reads', false))) ? 'everyFifteenSeconds' : 'everyMinute';

Artisan::command('foodex:arkan-preview-customers', function (ArkanReferenceSync $sync): int {
    $this->line(json_encode($sync->run(['wh_Customers']), JSON_THROW_ON_ERROR));

    return 0;
});
Artisan::command('foodex:arkan-preview-delta', function (ArkanLivePreviewSync $sync): int {
    $this->line(json_encode($sync->run(), JSON_THROW_ON_ERROR));

    return 0;
});
Schedule::command('foodex:arkan-preview-customers')->{$arkanFrequency}()->runInBackground()->withoutOverlapping(2)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());
Schedule::command('foodex:arkan-preview-delta')->{$arkanFrequency}()->runInBackground()->withoutOverlapping(2)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());

Artisan::command('foodex:arkan-reference {--accounting} {--history}', function (ArkanReferenceSync $sync): int {
    $tables = $this->option('history') ? ['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'] : ($this->option('accounting') ? ['wh_PrTransDtls', 'gl_TempEntryHeader', 'gl_TempEntryDetails', 'gl_EntryHeader', 'gl_EntryDetails'] : ['wh_Items', 'wh_CustomerItemsPrice', 'wh_ItemBarCodes', 'wh_SalesReps', 'wh_Stores', 'wh_Cars', 'wh_PriceTypes', 'wh_PrTransTypes', 'wh_TransTypes', 'gl_Currencys']);
    $this->line(json_encode($sync->run($tables, 45), JSON_PRETTY_PRINT));

    return 0;
});
Schedule::command('foodex:arkan-reference')->{$arkanFrequency}()->runInBackground()->withoutOverlapping(5)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());
Schedule::command('foodex:arkan-reference --history')->dailyAt('01:00')->runInBackground()->withoutOverlapping(120)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());
// Bootstrap historical staging immediately rather than waiting for the nightly reconciliation.
Artisan::command('foodex:arkan-bootstrap-history', function (ArkanReferenceSync $sync, ArkanConvergence $state): int {
    foreach (['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'] as $table) {
        if (! isset($state->state('operational.snapshot.'.$table)['complete_at'])) {
            $result = $sync->run([$table], 45);
            $this->line(json_encode($result, JSON_THROW_ON_ERROR));

            return isset($result[$table]['error']) ? 1 : 0;
        }
    }

    return 0;
});
Schedule::command('foodex:arkan-bootstrap-history')->everyMinute()->runInBackground()->withoutOverlapping(120)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed())->when(function () {
    $state = app(ArkanConvergence::class);
    foreach (['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'] as $table) {
        if (! isset($state->state('operational.snapshot.'.$table)['complete_at'])) {
            return true;
        }
    }

    return false;
});

Schedule::command('foodex:arkan-reference --accounting')->dailyAt('02:15')->runInBackground()->withoutOverlapping(120)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());

Artisan::command('foodex:arkan-current-stock', function (ArkanCurrentStockSync $sync): int {
    $this->line(json_encode($sync->run()));

    return 0;
});
Schedule::command('foodex:arkan-current-stock')->{$arkanFrequency}()->runInBackground()->withoutOverlapping(4)->when(fn () => $arkanDedicatedWorker() && $arkanReadAllowed());

Artisan::command('foodex:mobile-artifacts-sync', function (MobileReleaseArtifactMirror $mirror): int {
    $synced = $mirror->syncPendingVersions();
    $this->info('Mobile artifact sync processed '.count($synced).' version(s).');

    return 0;
})->purpose('Mirror pending FOODEX mobile APK artifacts in the background without blocking HTTP requests.');
Schedule::command('foodex:mobile-artifacts-sync')->everyFiveMinutes()->withoutOverlapping(5);

Artisan::command('foodex:arkan-cli-runtime-probe {--environment=production}', function (
    ArkanIntegrationSettings $settings,
    ArkanDirectSqlSource $source,
): int {
    $env = (string) $this->option('environment');
    $conn = $settings->connection($env);
    $probe = null;
    $probeError = null;
    if (! empty($conn['host']) && ! empty($conn['database'])) {
        try {
            $probe = $source->probe($conn);
        } catch (Throwable $e) {
            $probeError = ArkanConnectionFailureClassifier::classify($e->getMessage());
        }
    }

    $this->line(json_encode([
        'php_binary' => PHP_BINARY,
        'php_version' => PHP_VERSION,
        'php_sapi' => PHP_SAPI,
        'pdo_drivers' => class_exists('PDO') ? PDO::getAvailableDrivers() : [],
        'pdo_sqlsrv' => extension_loaded('pdo_sqlsrv'),
        'pdo_odbc' => extension_loaded('pdo_odbc'),
        'freetds_driver_path' => ArkanLegacyTlsOdbcConfig::detectFreeTdsDriverPath(),
        'probe' => $probe,
        'probe_error' => $probeError,
        'checked_at' => now('UTC')->toIso8601String(),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

    return 0;
})->purpose('Verify actual PHP CLI runtime drivers and Arkan SQL connectivity without Web SAPI assumptions.');
