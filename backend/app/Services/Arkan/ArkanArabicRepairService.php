<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Resumable, idempotent Arabic Data Repair workflow for Arkan-linked records
 * corrupted by lossy ISO-8859-1 '?' conversion prior to UTF-8 enforcement.
 */
final class ArkanArabicRepairService
{
    /** @var array<string, array{source_table:string,target_table:string,column:string,source_fields:list<string>,columns?:array<string,list<string>>}> */
    public const TARGETS = [
        'customers' => [
            'source_table' => 'wh_Customers',
            'target_table' => 'customers',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
        ],
        'products' => [
            'source_table' => 'wh_Items',
            'target_table' => 'products',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
        ],
        'categories' => [
            'source_table' => 'wh_ItemGroups',
            'target_table' => 'categories',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_AR', 'Name_En', 'Name'],
        ],
        'warehouses' => [
            'source_table' => 'wh_Stores',
            'target_table' => 'warehouses',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
        ],
        'representatives' => [
            'source_table' => 'wh_SalesReps',
            'target_table' => 'arkan_sales_representatives',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
        ],
        'platform_customers' => [
            'source_table' => 'wh_Customers',
            'target_table' => 'platform_customers',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
            'columns' => ['name' => ['Name_Ar', 'Name_En', 'Name'], 'company_name' => ['Company_Ar', 'CompanyName_Ar', 'CompanyName', 'Company_Name', 'Name_Ar', 'Name'], 'address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1'], 'address_line1' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1'], 'billing_address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1']],
        ],
        'b2b_customers' => [
            'source_table' => 'wh_Customers',
            'target_table' => 'b2b_customers',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
            'columns' => ['name' => ['Name_Ar', 'Name_En', 'Name'], 'company_name' => ['Company_Ar', 'CompanyName_Ar', 'CompanyName', 'Company_Name', 'Name_Ar', 'Name'], 'address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1'], 'address_line1' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1'], 'billing_address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1']],
        ],
        'b2b_accounts' => [
            'source_table' => 'wh_Customers',
            'target_table' => 'b2b_accounts',
            'column' => 'company_name',
            'source_fields' => ['Company_Ar', 'CompanyName_Ar', 'CompanyName', 'Company_Name', 'Name_Ar', 'Name'],
            'columns' => ['company_name' => ['Company_Ar', 'CompanyName_Ar', 'CompanyName', 'Company_Name', 'Name_Ar', 'Name'], 'name' => ['Name_Ar', 'Name_En', 'Name'], 'address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1'], 'billing_address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1']],
        ],
        'users' => [
            // Driver/representative names; resolved via linked customer/rep
            // records when present, otherwise quarantined as unresolved.
            'source_table' => 'wh_SalesReps',
            'target_table' => 'users',
            'column' => 'name',
            'source_fields' => ['Name_Ar', 'Name_En', 'Name'],
            'columns' => ['name' => ['Name_Ar', 'Name_En', 'Name'], 'company_name' => ['Company_Ar', 'CompanyName_Ar', 'CompanyName', 'Company_Name', 'Name_Ar', 'Name'], 'address' => ['Address_Ar', 'Address', 'Addr_Ar', 'Addr', 'Address1']],
        ],
    ];

    public function __construct(
        private readonly ArkanUnicodeIntegrityService $unicode,
        private readonly ?ArkanDirectSqlSource $directSource = null,
        private readonly ?ArkanIntegrationSettings $settings = null,
    ) {}

    /**
     * Existing columns only (Schema-guarded), primary column first.
     *
     * @param  array<string,mixed>  $meta
     * @return array<string, list<string>> column => source fields
     */
    private function targetFields(array $meta): array
    {
        $table = (string) $meta['target_table'];
        if (! Schema::hasTable($table)) {
            return [];
        }
        $columns = is_array($meta['columns'] ?? null) && $meta['columns'] !== []
            ? $meta['columns']
            : [(string) $meta['column'] => $meta['source_fields']];

        return array_filter(
            $columns,
            static fn (string $column): bool => Schema::hasColumn($table, $column),
            ARRAY_FILTER_USE_KEY,
        );
    }

    /**
     * Scan linked destination records for confirmed lossy '?' / U+FFFD corruption (sanitized, no PII).
     *
     * @return array<string,mixed>
     */
    public function scan(string $environment = 'production'): array
    {
        $domains = [];
        $totalCorrupted = 0;

        foreach (self::TARGETS as $domain => $meta) {
            $table = $meta['target_table'];
            $fields = $this->targetFields($meta);
            if ($fields === []) {
                $domains[$domain] = ['table' => $table, 'checked' => 0, 'corrupted' => 0, 'sample_ids' => [], 'fields' => []];

                continue;
            }

            $checked = 0;
            $corrupted = 0;
            $sampleIds = [];
            $fieldStats = [];
            foreach (array_keys($fields) as $col) {
                $fieldStats[$col] = ['checked' => 0, 'corrupted' => 0, 'sample_ids' => []];
            }

            DB::table($table)
                ->select(['id', ...array_keys($fields)])
                ->orderBy('id')
                ->chunk(500, function ($rows) use ($fields, &$checked, &$corrupted, &$sampleIds, &$fieldStats): void {
                    foreach ($rows as $row) {
                        $checked++;
                        foreach (array_keys($fields) as $col) {
                            $fieldStats[$col]['checked']++;
                            if (! $this->unicode->validateText($row->{$col} ?? null)['valid']) {
                                $corrupted++;
                                $fieldStats[$col]['corrupted']++;
                                if (count($fieldStats[$col]['sample_ids']) < 10) {
                                    $fieldStats[$col]['sample_ids'][] = (int) $row->id;
                                }
                                if (count($sampleIds) < 10 && ! in_array((int) $row->id, $sampleIds, true)) {
                                    $sampleIds[] = (int) $row->id;
                                }
                            }
                        }
                    }
                });

            $totalCorrupted += $corrupted;
            $domains[$domain] = [
                'table' => $table,
                'checked' => $checked,
                'corrupted' => $corrupted,
                'sample_ids' => $sampleIds,
                'fields' => $fieldStats,
            ];
        }

        $result = [
            'environment' => $environment,
            'scanned_at' => now('UTC')->toIso8601String(),
            'total_corrupted' => $totalCorrupted,
            'domains' => $domains,
        ];

        Cache::put("arkan.arabic_repair.scan.{$environment}", $result, now()->addHours(2));
        if (Schema::hasTable('arkan_convergence_state')) {
            app(ArkanConvergence::class)->save("arabic_repair.scan.{$environment}", $result);
        }

        return $result;
    }

    /** @return array<string,mixed>|null */
    public function cachedScan(string $environment = 'production'): ?array
    {
        $cached = Cache::get("arkan.arabic_repair.scan.{$environment}");
        if (is_array($cached)) {
            return $cached;
        }

        if (Schema::hasTable('arkan_convergence_state')) {
            $raw = DB::table('arkan_convergence_state')
                ->where('scope', "arabic_repair.scan.{$environment}")
                ->value('state');
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded) && $decoded !== []) {
                Cache::put("arkan.arabic_repair.scan.{$environment}", $decoded, now()->addHours(2));

                return $decoded;
            }
        }

        return null;
    }

    public function enqueueScan(string $environment, int $actorId): string
    {
        $jobId = (string) Str::uuid();
        $job = [
            'id' => $jobId,
            'environment' => $environment,
            'actor_id' => $actorId,
            'status' => 'queued',
            'queued_at' => now('UTC')->toIso8601String(),
            'completed_at' => null,
            'error' => null,
        ];
        Cache::put("arkan.arabic_scan_job.{$jobId}", $job, now()->addHours(2));
        $queue = Cache::get('arkan.arabic_scan_queue', []);
        if (! is_array($queue)) {
            $queue = [];
        }
        $queue[] = $jobId;
        Cache::put('arkan.arabic_scan_queue', array_slice($queue, -10), now()->addHours(2));

        return $jobId;
    }

    /** @return array<string,mixed>|null */
    public function scanJobStatus(string $jobId): ?array
    {
        $job = Cache::get("arkan.arabic_scan_job.{$jobId}");

        return is_array($job) ? $job : null;
    }

    /** @return array<string,mixed>|null */
    public function processNextQueuedScan(): ?array
    {
        $queue = Cache::get('arkan.arabic_scan_queue', []);
        if (! is_array($queue) || $queue === []) {
            return null;
        }
        $jobId = array_shift($queue);
        Cache::put('arkan.arabic_scan_queue', $queue, now()->addHours(2));
        if (! is_string($jobId) || $jobId === '') {
            return null;
        }
        $job = Cache::get("arkan.arabic_scan_job.{$jobId}");
        if (! is_array($job)) {
            return null;
        }

        $job['status'] = 'running';
        Cache::put("arkan.arabic_scan_job.{$jobId}", $job, now()->addHours(2));
        try {
            $this->scan((string) ($job['environment'] ?? 'production'));
            $job['status'] = 'completed';
            $job['completed_at'] = now('UTC')->toIso8601String();
        } catch (Throwable $e) {
            $job['status'] = 'failed';
            $job['error'] = mb_substr($e->getMessage(), 0, 220);
        }
        Cache::put("arkan.arabic_scan_job.{$jobId}", $job, now()->addHours(2));

        return $job;
    }

    /**
     * Automatically advance the active queued/running repair run for either environment.
     *
     * @return array<string,mixed>|null
     */
    public function processActiveRunBatch(int $batchSize = 50): ?array
    {
        foreach (['production', 'local'] as $env) {
            $latest = $this->latestRun($env);
            if ($latest !== null && in_array($latest['status'] ?? '', ['queued', 'running'], true)) {
                return $this->processNextBatch((string) $latest['id'], $batchSize);
            }
        }

        return null;
    }

    /**
     * Persist a private backup snapshot of all repair candidates before mutating any rows.
     */
    public function createBackupSnapshot(string $environment, int $actorId): string
    {
        $backupId = 'repair-backup-'.now('UTC')->format('YmdHis').'-'.Str::lower(Str::random(6));
        $dir = storage_path('app/private/arkan-repair-backups');
        if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
            throw new RuntimeException('Could not create Arabic repair backup directory.');
        }

        $items = [];
        foreach (self::TARGETS as $domain => $meta) {
            $table = $meta['target_table'];
            $fields = $this->targetFields($meta);
            if ($fields === []) {
                continue;
            }

            DB::table($table)
                ->select(['id', ...array_keys($fields)])
                ->orderBy('id')
                ->chunk(500, function ($rows) use ($domain, $table, $fields, &$items): void {
                    foreach ($rows as $row) {
                        foreach (array_keys($fields) as $col) {
                            $val = $row->{$col} ?? null;
                            if (! $this->unicode->validateText($val)['valid']) {
                                $items[] = [
                                    'domain' => $domain,
                                    'table' => $table,
                                    'id' => (int) $row->id,
                                    'column' => $col,
                                    'before_sha256' => hash('sha256', (string) $val),
                                    'before_value' => (string) $val,
                                ];
                            }
                        }
                    }
                });
        }

        $payload = [
            'backup_id' => $backupId,
            'environment' => $environment,
            'actor_id' => $actorId,
            'created_at' => now('UTC')->toIso8601String(),
            'count' => count($items),
            'items' => $items,
        ];

        $path = $dir.'/'.$backupId.'.json';
        file_put_contents($path, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        return $backupId;
    }

    /** @return array<string,mixed> */
    public function start(string $environment, int $actorId): array
    {
        $latest = $this->latestRun($environment);
        if ($latest !== null && in_array($latest['status'] ?? '', ['running', 'queued'], true)) {
            return $latest;
        }

        $backupId = $this->createBackupSnapshot($environment, $actorId);
        $scan = $this->cachedScan($environment) ?? $this->scan($environment);
        $runId = (string) Str::uuid();

        $run = [
            'id' => $runId,
            'environment' => $environment,
            'actor_id' => $actorId,
            'backup_id' => $backupId,
            'status' => 'queued',
            'cursor_domain' => 'customers',
            'cursor_id' => 0,
            'batch_number' => 0,
            'total_candidates' => (int) $scan['total_corrupted'],
            'scanned_rows' => 0,
            'processed' => 0,
            'repaired' => 0,
            'unresolved' => 0,
            'failed' => 0,
            'remaining' => (int) $scan['total_corrupted'],
            'heartbeat_at' => now('UTC')->toIso8601String(),
            'created_at' => now('UTC')->toIso8601String(),
            'updated_at' => now('UTC')->toIso8601String(),
            'completed_at' => null,
            'evidence' => [],
        ];

        $this->saveRun($run);

        return $run;
    }

    /** @return array<string,mixed> */
    public function processNextBatch(string $runId, int $batchSize = 50): array
    {
        $run = $this->getRun($runId);
        if (in_array($run['status'], ['paused', 'cancelled', 'completed'], true)) {
            return $run;
        }

        $lock = Cache::lock(ArkanRuntimeOrchestrator::HEAVY_LEASE_KEY, 90);
        if (! $lock->get()) {
            return $run;
        }

        try {
            $run['status'] = 'running';
            $run['batch_number'] = (int) ($run['batch_number'] ?? 0) + 1;
            $run['heartbeat_at'] = now('UTC')->toIso8601String();
            $run['updated_at'] = now('UTC')->toIso8601String();
            $this->saveRun($run);

            $domains = array_keys(self::TARGETS);
            $domainIdx = array_search($run['cursor_domain'], $domains, true);
            if ($domainIdx === false) {
                $domainIdx = 0;
            }

            $handled = 0;
            for ($i = $domainIdx; $i < count($domains) && $handled < $batchSize; $i++) {
                $domain = $domains[$i];
                $meta = self::TARGETS[$domain];
                $table = $meta['target_table'];
                $fields = $this->targetFields($meta);
                $afterId = $i === $domainIdx ? (int) $run['cursor_id'] : 0;

                if ($fields === []) {
                    continue;
                }

                $rows = DB::table($table)
                    ->where('id', '>', $afterId)
                    ->orderBy('id')
                    ->limit($batchSize - $handled)
                    ->get(['id', ...array_keys($fields)]);

                foreach ($rows as $row) {
                    $handled++;
                    $run['scanned_rows'] = (int) ($run['scanned_rows'] ?? 0) + 1;
                    $run['cursor_domain'] = $domain;
                    $run['cursor_id'] = (int) $row->id;

                    foreach ($fields as $col => $sourceFields) {
                        $currentVal = (string) ($row->{$col} ?? '');
                        if ($this->unicode->validateText($currentVal)['valid']) {
                            continue; // idempotent: clean fields untouched
                        }

                        $run['processed']++;
                        $replacement = $this->resolveCleanSourceText($run['environment'], $domain, $meta, (int) $row->id, $sourceFields);
                        if ($replacement === null || ! $this->unicode->validateText($replacement)['valid']) {
                            $run['unresolved']++; // quarantined: ambiguous/no clean source

                            continue;
                        }

                        try {
                            $update = [$col => mb_substr($replacement, 0, 255)];
                            if (Schema::hasColumn($table, 'updated_at')) {
                                $update['updated_at'] = now();
                            }
                            DB::table($table)->where('id', $row->id)->update($update);
                            $run['repaired']++;
                            if (count($run['evidence']) < 25) {
                                $run['evidence'][] = [
                                    'domain' => $domain,
                                    'table' => $table,
                                    'column' => $col,
                                    'target_id' => (int) $row->id,
                                    'before_sha256' => hash('sha256', $currentVal),
                                    'after_sha256' => hash('sha256', $replacement),
                                    'after_len' => mb_strlen($replacement, 'UTF-8'),
                                ];
                            }
                        } catch (Throwable) {
                            $run['failed']++;
                        }
                    }
                }

                if ($rows->count() < $batchSize && $i === count($domains) - 1) {
                    $run['status'] = 'completed';
                    $run['completed_at'] = now('UTC')->toIso8601String();
                } elseif ($rows->isEmpty() && $i === count($domains) - 1) {
                    $run['status'] = 'completed';
                    $run['completed_at'] = now('UTC')->toIso8601String();
                }
            }

            $run['remaining'] = max(0, (int) ($run['total_candidates'] ?? 0) - (int) ($run['processed'] ?? 0));
            $run['heartbeat_at'] = now('UTC')->toIso8601String();
            $run['updated_at'] = now('UTC')->toIso8601String();
            $this->saveRun($run);

            return $run;
        } finally {
            $lock->release();
        }
    }

    /** @return array<string,mixed> */
    public function transition(string $runId, string $action): array
    {
        $run = $this->getRun($runId);
        $run['status'] = match ($action) {
            'pause' => 'paused',
            'resume', 'retry' => 'queued',
            'cancel' => 'cancelled',
            default => throw new RuntimeException('Unsupported repair action.'),
        };
        $run['updated_at'] = now('UTC')->toIso8601String();
        $this->saveRun($run);

        return $run;
    }

    /** @return array<string,mixed>|null */
    public function latestRun(string $environment = 'production'): ?array
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return null;
        }

        $raw = DB::table('arkan_convergence_state')->where('scope', "arabic_repair.latest.{$environment}")->value('state');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        $runId = is_array($decoded) ? ($decoded['run_id'] ?? null) : null;

        return is_string($runId) && $runId !== '' ? $this->findRun($runId) : null;
    }

    /** @return array<string,mixed> */
    public function getRun(string $runId): array
    {
        return $this->findRun($runId) ?? throw new RuntimeException('Arabic repair run not found.');
    }

    /** @return array<string,mixed>|null */
    private function findRun(string $runId): ?array
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return null;
        }

        $raw = DB::table('arkan_convergence_state')->where('scope', "arabic_repair.run.{$runId}")->value('state');
        $decoded = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($decoded) ? $decoded : null;
    }

    /** @param array<string,mixed> $run */
    private function saveRun(array $run): void
    {
        if (! Schema::hasTable('arkan_convergence_state')) {
            return;
        }

        $conv = app(ArkanConvergence::class);
        $conv->save('arabic_repair.run.'.$run['id'], $run);
        $conv->save('arabic_repair.latest.'.$run['environment'], ['run_id' => $run['id']]);
    }

    /**
     * Dry-run diff preview comparing corrupted destination values against authoritative Arkan source.
     *
     * @return array{environment:string,checked:int,resolvable:int,unresolved:int,candidates:list<array<string,mixed>>}
     */
    public function dryRun(string $environment = 'production', int $limit = 100): array
    {
        $candidates = [];
        $checked = 0;
        $resolvable = 0;
        $unresolved = 0;

        foreach (self::TARGETS as $domain => $meta) {
            $table = $meta['target_table'];
            $fields = $this->targetFields($meta);
            if ($fields === []) {
                continue;
            }

            $rows = DB::table($table)->orderBy('id')->limit(max(1, $limit))->get(['id', ...array_keys($fields)]);
            foreach ($rows as $row) {
                foreach ($fields as $col => $sourceFields) {
                    $current = (string) ($row->{$col} ?? '');
                    if ($this->unicode->validateText($current)['valid']) {
                        continue;
                    }
                    $checked++;
                    $clean = $this->resolveCleanSourceText($environment, $domain, $meta, (int) $row->id, $sourceFields);
                    $isResolvable = $clean !== null && $this->unicode->validateText($clean)['valid'];
                    if ($isResolvable) {
                        $resolvable++;
                    } else {
                        $unresolved++;
                    }
                    if (count($candidates) < $limit) {
                        $candidates[] = [
                            'domain' => $domain,
                            'table' => $table,
                            'column' => $col,
                            'target_id' => (int) $row->id,
                            'current_sha256' => hash('sha256', $current),
                            'resolvable' => $isResolvable,
                            'proposed_sha256' => $isResolvable ? hash('sha256', (string) $clean) : null,
                        ];
                    }
                }
            }
        }

        return [
            'environment' => $environment,
            'checked' => $checked,
            'resolvable' => $resolvable,
            'unresolved' => $unresolved,
            'candidates' => $candidates,
        ];
    }

    /**
     * @param  array{source_table:string,target_table:string,column:string,source_fields:list<string>}  $meta
     */
    private function resolveCleanSourceText(string $environment, string $domain, array $meta, int $targetId, ?array $sourceFields = null): ?string
    {
        $sourceFields ??= $meta['source_fields'];
        $resolved = $this->resolveSourceKey($domain, $meta, $targetId);
        if ($resolved === false) {
            return null; // ambiguous mapping: quarantine, never guess
        }
        $sourceKey = $resolved['key'] ?? null;
        $sourceTable = $resolved['source_table'] ?? $meta['source_table'];
        if ($sourceKey === null && Schema::hasTable('arkan_import_links')) {
            $sourceKey = DB::table('arkan_import_links')
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', $meta['source_table'])
                ->where('target_table', $meta['target_table'])
                ->where('target_id', $targetId)
                ->value('source_key');
        }
        if ($sourceKey === null && Schema::hasTable('legacy_import_mappings')) {
            $sourceKey = DB::table('legacy_import_mappings')
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', $meta['source_table'])
                ->where('target_table', $meta['target_table'])
                ->where('target_id', $targetId)
                ->value('source_key');
        }
        if ($sourceKey === null && $domain === 'representatives' && Schema::hasTable('arkan_sales_representatives') && Schema::hasColumn('arkan_sales_representatives', 'source_id')) {
            $sourceKey = DB::table('arkan_sales_representatives')->where('id', $targetId)->value('source_id');
        }

        if ($sourceKey === null) {
            return null;
        }

        if (Schema::hasTable('arkan_preview_rows')) {
            $payload = DB::table('arkan_preview_rows')
                ->where('environment', $environment)
                ->where('source_table', $sourceTable)
                ->where('source_id', (string) $sourceKey)
                ->value('payload');

            $decoded = is_string($payload) ? json_decode($payload, true) : null;
            if (is_array($decoded)) {
                foreach ($sourceFields as $field) {
                    $candidate = trim((string) ($decoded[$field] ?? ''));
                    if ($candidate !== '' && $this->unicode->validateText($candidate)['valid']) {
                        return $candidate;
                    }
                }
            }
        }

        // Fallback: query authoritative Arkan SQL Server source directly by integer source ID.
        if (ctype_digit((string) $sourceKey) && (int) $sourceKey > 0) {
            try {
                $settings = $this->settings ?? app(ArkanIntegrationSettings::class);
                $conn = $settings->connection($environment);
                if (($conn['mode'] ?? '') === 'direct_sql' && trim((string) ($conn['host'] ?? '')) !== '') {
                    $source = $this->directSource ?? app(ArkanDirectSqlSource::class);
                    $liveRow = $source->fetchRecordById(
                        $conn,
                        $sourceTable,
                        (int) $sourceKey,
                        array_values(array_unique(array_merge(['ID'], $sourceFields))),
                    );
                    if (is_array($liveRow)) {
                        foreach ($sourceFields as $field) {
                            $candidate = trim((string) ($liveRow[$field] ?? ''));
                            if ($candidate !== '' && $this->unicode->validateText($candidate)['valid']) {
                                return $candidate;
                            }
                        }
                    }
                }
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * Direct link, else related legacy customer link for expanded domains.
     * Returns false when multiple distinct source keys map to the target
     * (ambiguous -> quarantine), null when unmapped.
     *
     * @param  array<string,mixed>  $meta
     * @return array{key:string,source_table:string}|null|false
     */
    private function resolveSourceKey(string $domain, array $meta, int $targetId): array|null|false
    {
        $direct = $this->linkedSourceKeys((string) $meta['source_table'], (string) $meta['target_table'], $targetId);
        if (count($direct) > 1) {
            return false;
        }
        if ($direct !== []) {
            return ['key' => $direct[0], 'source_table' => (string) $meta['source_table']];
        }

        $legacyCustomerId = match ($domain) {
            'platform_customers', 'b2b_customers' => $this->columnValue((string) $meta['target_table'], $targetId, 'legacy_customer_id'),
            'b2b_accounts' => $this->b2bAccountLegacyCustomerId($targetId),
            'users' => $this->userLegacyCustomerId($targetId),
            default => null,
        };
        if ($legacyCustomerId === null) {
            return null;
        }

        $related = $this->linkedSourceKeys('wh_Customers', 'customers', $legacyCustomerId);
        if (count($related) > 1) {
            return false;
        }

        return $related === [] ? null : ['key' => $related[0], 'source_table' => 'wh_Customers'];
    }

    /** @return list<string> distinct source keys */
    private function linkedSourceKeys(string $sourceTable, string $targetTable, int $targetId): array
    {
        $keys = [];
        foreach (['arkan_import_links', 'legacy_import_mappings'] as $links) {
            if (! Schema::hasTable($links)) {
                continue;
            }
            $found = DB::table($links)
                ->where('source_system', ArkanAdditiveMaterializer::SOURCE_SYSTEM)
                ->where('source_table', $sourceTable)
                ->where('target_table', $targetTable)
                ->where('target_id', $targetId)
                ->pluck('source_key')
                ->map(static fn ($key): string => (string) $key)
                ->all();
            $keys = array_values(array_unique([...$keys, ...$found]));
        }

        return $keys;
    }

    private function columnValue(string $table, int $id, string $column): ?int
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return null;
        }
        $value = DB::table($table)->where('id', $id)->value($column);

        return $value === null ? null : (int) $value;
    }

    private function b2bAccountLegacyCustomerId(int $accountId): ?int
    {
        $b2bCustomerId = $this->columnValue('b2b_accounts', $accountId, 'b2b_customer_id');
        if ($b2bCustomerId !== null) {
            return $this->columnValue('b2b_customers', $b2bCustomerId, 'legacy_customer_id');
        }

        return $this->columnValue('b2b_accounts', $accountId, 'customer_id');
    }

    private function userLegacyCustomerId(int $userId): ?int
    {
        foreach (['b2b_customers', 'platform_customers'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'user_id') && Schema::hasColumn($table, 'legacy_customer_id')) {
                $value = DB::table($table)->where('user_id', $userId)->value('legacy_customer_id');
                if ($value !== null) {
                    return (int) $value;
                }
            }
        }
        if (Schema::hasTable('customers') && Schema::hasColumn('customers', 'user_id')) {
            $value = DB::table('customers')->where('user_id', $userId)->value('id');

            return $value === null ? null : (int) $value;
        }

        return null;
    }
}
