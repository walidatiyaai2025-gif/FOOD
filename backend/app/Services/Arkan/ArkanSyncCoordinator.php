<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class ArkanSyncCoordinator
{
    public function __construct(
        private readonly ArkanIntegrationSettings $settings,
        private readonly ArkanSourceFactory $sources,
        private readonly ArkanAdditiveMaterializer $materializer,
    ) {}

    /**
     * Application-only import preparation; real Arkan source calls require a separate,
     * explicitly authorized operator trial after all P0–P3 code is complete.
     *
     * @return array<string,mixed>
     */
    public function run(
        string $domain,
        string $environment,
        string $mode,
        int $storeId,
        ?int $catalogId = null,
        ?int $unitId = null,
        ?int $actorId = null,
        ?int $scheduleId = null,
        ?string $dispatchToken = null,
        int $resumeAfterId = 0,
    ): array {
        $id = (string) Str::uuid();
        $summary = ['created' => 0, 'linked' => 0, 'skipped' => 0,
            'conflicts' => 0, 'observations' => 0, 'read' => 0,
            'last_completed_cursor' => 0];
        $lock = null;
        $adapter = null;
        $connection = [];
        $stage = 'preflight';

        try {
            $table = match ($domain) {
                'customers', 'assignments' => 'wh_Customers',
                'products' => 'wh_Items',
                'representatives' => 'wh_SalesReps',
                'categories' => 'wh_ItemGroups',
                default => throw new RuntimeException('Unsupported Arkan sync domain.'),
            };

            if (! in_array($environment, ['local', 'production'], true)
                || ! in_array($mode, ['preview', 'apply'], true)) {
                throw new RuntimeException('Unsupported Arkan sync mode or environment.');
            }

            if ($scheduleId !== null) {
                $this->assertScheduleActive($scheduleId, $dispatchToken);
            }

            // Real-source synchronization requires either explicit env override or Super Admin Production Gate approval.
            if (! app(ArkanGateService::class)->allowsRealSourceTrials()) {
                throw new RuntimeException('Arkan source trials require readiness check and Super Admin approval.');
            }

            $snapshot = $this->settings->snapshot();
            $flag = match ($domain) {
                'customers' => 'customers_enabled',
                'products', 'categories' => 'products_enabled',
                'representatives' => 'representatives_enabled',
                'assignments' => 'assignments_enabled',
            };

            if ($mode === 'apply'
                && (! $snapshot['enabled'] || ! $snapshot[$flag]
                    || $environment !== $snapshot['environment']
                    || (app()->environment('production') && $environment !== 'production'))) {
                throw new RuntimeException('Arkan import requires the active, approved source environment and domain.');
            }

            // Products need a stable B2B store catalog and unit, not a user-entered arbitrary ID.
            if ($domain === 'products' && ($catalogId === null || $unitId === null)) {
                throw new RuntimeException('Select an existing B2B catalog and base unit.');
            }

            if (! DB::table('stores')
                ->join('store_types', 'store_types.id', '=', 'stores.store_type_id')
                ->where('stores.id', $storeId)
                ->where('store_types.code', 'B2B')->exists()) {
                throw new RuntimeException('Arkan integration is restricted to wholesale/B2B stores.');
            }

            if ($domain === 'products') {
                $validCatalog = DB::table('catalogs')
                    ->where('id', $catalogId)->where('store_id', $storeId)
                    ->whereRaw('LOWER(channel) = ?', ['b2b'])->where('is_active', true)
                    ->where('is_migration_quarantine', false)->exists();

                if (! $validCatalog || ! DB::table('units')->where('id', $unitId)->exists()) {
                    throw new RuntimeException('B2B catalog or base unit is not valid.');
                }
            }

            $stage = 'source_probe';
            $connection = $this->settings->connection($environment);
            $adapter = $this->sources->for($connection);
            $probe = $adapter->probe($connection);
            if (! ($probe['healthy'] ?? false)
                || strcasecmp((string) ($probe['database'] ?? ''), 'Foodex') !== 0) {
                $probeDetail = (string) ($probe['error'] ?? $probe['message'] ?? $probe['error_code'] ?? 'Arkan source identity must be validated before reading.');
                throw new RuntimeException($probeDetail);
            }

            $stage = 'lock';
            $key = 'arkan.sync.'.$environment.'.'.$domain;
            $lock = Cache::lock($key, 300);
            if (! $lock->get()) {
                throw new RuntimeException('Arkan synchronization is already in progress.');
            }

            $stage = 'sync';
            // A 300-second lock must never silently expire mid-import and let a
            // second worker mutate the same identities. Stop at a page boundary
            // with 60 seconds of headroom; full resume orchestration is a separate
            // acceptance gate, not an excuse to overrun an expired lease.
            $budget = new ArkanSyncLeaseBudget(hrtime(true) / 1_000_000_000);
            DB::table('arkan_sync_runs')->insert([
                'id' => $id,
                'environment' => $environment,
                'domain' => $domain,
                'mode' => $mode,
                'status' => 'running',
                'source_identity' => 'foodex_sqlserver:Foodex',
                'actor_id' => $actorId,
                'store_id' => $storeId,
                'schedule_id' => $scheduleId,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $afterId = max(0, $resumeAfterId);
            // Bounded batches avoid exhausting cPanel; a checkpointed job resumes cleanly across restarts.
            for ($pageIndex = 0; $pageIndex < 1000; $pageIndex++) {
                if ($scheduleId !== null) {
                    $this->assertScheduleActive($scheduleId, $dispatchToken);
                }
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan sync exceeded its safe lease budget; reconcile before retry.');
                }
                $page = $this->fetchPageWithBackoff($adapter, $connection, $table, $afterId);
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan source page exceeded the safe lease budget.');
                }
                $rows = $page['rows'];
                $summary['read'] += count($rows);

                if ($mode === 'apply') {
                    if ($scheduleId !== null) {
                        $this->assertScheduleActive($scheduleId, $dispatchToken);
                    }
                    if ($this->settings->snapshot()['revision'] !== $snapshot['revision']
                        || ! $this->settings->snapshot()['enabled']) {
                        throw new RuntimeException('Arkan configuration changed; stopped safely.');
                    }

                    $result = $this->materializer->apply($domain, $rows, $storeId, $catalogId, $unitId);
                    foreach ($result as $field => $count) {
                        $summary[$field] += $count;
                    }
                }

                if ($page['next_cursor'] === null) {
                    DB::table('arkan_sync_runs')->where('id', $id)->update([
                        'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                        'status' => 'completed',
                        'updated_at' => now(),
                    ]);

                    return ['run_id' => $id, 'mode' => $mode, 'summary' => $summary];
                }

                $next = $page['next_cursor'];
                if ($next <= $afterId) {
                    throw new RuntimeException('Arkan source cursor did not advance.');
                }
                $afterId = $next;
                $summary['last_completed_cursor'] = $afterId;
                // Persist a non-secret diagnostic checkpoint after each
                // successful page, including during preview-only runs. This
                // is NOT automatic resume or evidence of source reconciliation.
                DB::table('arkan_sync_runs')->where('id', $id)->update([
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);
                if ($budget->exhausted()) {
                    throw new RuntimeException('Arkan sync stopped safely before lock expiry; reconcile before retry.');
                }
            }

            throw new RuntimeException('Arkan import reached its bounded page limit; use resumable processing.');
        } catch (Throwable $exception) {
            $classified = ArkanConnectionFailureClassifier::classify($exception->getMessage());
            $correlationId = (string) Str::uuid();
            $effectiveDriver = ($adapter !== null && method_exists($adapter, 'lastEffectiveDriver'))
                ? $adapter->lastEffectiveDriver()
                : ($connection['mode'] ?? 'connector_api');

            $errorCode = $classified['category'] !== ArkanConnectionFailureClassifier::UNKNOWN
                ? $classified['category']
                : ($stage === 'preflight' ? 'configuration' : ($stage === 'source_probe' ? 'source_probe_failed' : 'unclassified_runtime_error'));

            $summary['failure'] = [
                'correlation_id' => $correlationId,
                'category' => $errorCode,
                'layer' => $classified['layer'],
                'stage' => $stage,
                'sqlstate' => $classified['sqlstate'],
                'effective_driver' => $effectiveDriver,
                'exception_class' => $exception::class,
                'file' => basename($exception->getFile()),
                'line' => $exception->getLine(),
                'context' => PHP_SAPI,
                'retryable' => $stage === 'preflight' ? false : $classified['retryable'],
                'cursor' => $summary['last_completed_cursor'],
                'message_en' => $classified['category'] !== ArkanConnectionFailureClassifier::UNKNOWN
                    ? $classified['message_en']
                    : ArkanSecretRedactor::redact($exception->getMessage()),
                'message_ar' => $classified['message_ar'],
                'remediation_en' => $classified['remediation_en'],
                'remediation_ar' => $classified['remediation_ar'],
                'sanitized_detail' => $classified['detail'],
            ];

            $exists = DB::table('arkan_sync_runs')->where('id', $id)->exists();
            if ($exists) {
                DB::table('arkan_sync_runs')->where('id', $id)->update([
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'status' => 'failed',
                    'error_code' => mb_substr($errorCode, 0, 60),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('arkan_sync_runs')->insert([
                    'id' => $id,
                    'environment' => $environment,
                    'domain' => $domain,
                    'mode' => $mode,
                    'status' => 'failed',
                    'error_code' => mb_substr($errorCode, 0, 60),
                    'source_identity' => 'foodex_sqlserver:Foodex',
                    'actor_id' => $actorId,
                    'store_id' => $storeId,
                    'schedule_id' => $scheduleId,
                    'summary' => json_encode($summary, JSON_THROW_ON_ERROR),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
            throw new RuntimeException('Arkan import halted ['.$errorCode.'/'.$stage.']: '.$summary['failure']['message_en'], 0, $exception);
        } finally {
            $lock?->release();
        }
    }

    /** Enqueue a manual sync run without blocking an HTTP request. */
    public function enqueueManual(
        string $domain,
        string $environment,
        string $mode,
        int $storeId,
        ?int $catalogId = null,
        ?int $unitId = null,
        ?int $actorId = null,
    ): string {
        if (! app(ArkanGateService::class)->allowsRealSourceTrials()) {
            throw new RuntimeException('Arkan source trials require readiness check and Super Admin approval.');
        }

        $id = (string) Str::uuid();
        DB::table('arkan_sync_runs')->insert([
            'id' => $id,
            'environment' => $environment,
            'domain' => $domain,
            'mode' => $mode,
            'status' => 'queued',
            'source_identity' => 'foodex_sqlserver:Foodex',
            'actor_id' => $actorId,
            'store_id' => $storeId,
            'summary' => json_encode([
                'queued' => true,
                'catalog_id' => $catalogId,
                'unit_id' => $unitId,
                'created' => 0,
                'linked' => 0,
                'skipped' => 0,
                'conflicts' => 0,
                'read' => 0,
                'last_completed_cursor' => 0,
            ], JSON_THROW_ON_ERROR),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $id;
    }

    /** @return array<string,mixed> */
    public function runQueued(string $runId): array
    {
        $row = DB::table('arkan_sync_runs')->where('id', $runId)->first();
        if ($row === null || $row->status !== 'queued') {
            return ['run_id' => $runId, 'skipped' => true];
        }

        $meta = json_decode((string) ($row->summary ?? '{}'), true) ?: [];
        DB::table('arkan_sync_runs')->where('id', $runId)->where('status', 'queued')->update([
            'status' => 'cancelled',
            'updated_at' => now(),
        ]);

        return $this->run(
            (string) $row->domain,
            (string) $row->environment,
            (string) $row->mode,
            (int) $row->store_id,
            isset($meta['catalog_id']) ? (int) $meta['catalog_id'] : null,
            isset($meta['unit_id']) ? (int) $meta['unit_id'] : null,
            $row->actor_id !== null ? (int) $row->actor_id : null,
        );
    }

    private function assertScheduleActive(int $scheduleId, ?string $dispatchToken): void
    {
        $schedule = DB::table('arkan_sync_schedules')
            ->where('id', $scheduleId)->where('dispatch_token', $dispatchToken)
            ->where('enabled', true)->where('last_status', 'running')->first();

        // Re-check authorization, source approvals, active domain, owner role
        // and asynchronous queue safety at every page boundary. A revoked
        // connection must not keep reading the source with a valid old token.
        if ($dispatchToken === null || $schedule === null
            || ! app(ArkanSyncScheduleService::class)
                ->isAllowed($schedule, $this->settings->snapshot())) {
            throw new RuntimeException('Arkan schedule changed or was disabled; import stopped.');
        }
    }

    /** @return array{rows:list<array<string,mixed>>,next_cursor:int|null} */
    private function fetchPageWithBackoff(ArkanReadSource $adapter, array $connection, string $table, int $afterId): array
    {
        $attempt = 0;
        while ($attempt < 3) {
            $attempt++;
            try {
                return $adapter->page($connection, $table, $afterId, 100);
            } catch (Throwable $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
                if (! app()->runningUnitTests()) {
                    usleep($attempt === 1 ? 250_000 : 750_000);
                }
            }
        }

        return ['rows' => [], 'next_cursor' => null];
    }
}
