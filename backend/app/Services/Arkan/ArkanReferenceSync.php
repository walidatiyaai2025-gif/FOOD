<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ArkanReferenceSync
{
    /**
     * A previous full snapshot must not authorize materialization when rows were
     * deleted at the source or a resumed scan contains a stale extra identity.
     */
    public static function isCompleteSnapshot(int $sourceCount, int $scannedCount, int $stagedCount): bool
    {
        return $sourceCount >= 0 && $scannedCount === $sourceCount && $stagedCount === $sourceCount;
    }

    public function run(array $tables, int $budgetSeconds = 0): array
    {
        app(ArkanOperationalAccess::class)->assertRead();
        $source = app(ArkanDirectSqlSource::class);
        $settings = app(ArkanIntegrationSettings::class);
        $state = app(ArkanConvergence::class);
        $startedAt = microtime(true);
        $result = [];
        foreach ($tables as $table) {
            if ($budgetSeconds > 0 && (microtime(true) - $startedAt) >= $budgetSeconds) {
                $result[$table] = ['deferred' => true, 'reason' => 'budget_exhausted'];

                continue;
            }
            $lock = Cache::lock('arkan.preview.production.'.$table, 3600);
            if (! $lock->get()) {
                $result[$table] = ['busy' => true];

                continue;
            }
            try {
                $connection = $settings->connection('production');
                $checkpoint = $state->state('reference.checkpoint.'.$table);
                $afterId = max(0, (int) ($checkpoint['last_cursor'] ?? 0));
                $priorScanned = $afterId > 0 ? max(0, (int) ($checkpoint['scanned'] ?? 0)) : 0;
                $expectedTotal = $afterId > 0
                    ? $source->tableCount($connection, $table)
                    : null;
                $changed = 0;
                $scanned = 0;
                $lastSeenId = $afterId;
                $paused = false;
                $count = $source->streamSnapshot($connection, $table, function ($rows, $key) use (
                    $table,
                    $state,
                    $priorScanned,
                    $budgetSeconds,
                    $startedAt,
                    &$changed,
                    &$scanned,
                    &$lastSeenId,
                    &$paused,
                ) {
                    $ids = [];
                    foreach ($rows as $r) {
                        $id = filter_var($r[$key] ?? null, FILTER_VALIDATE_INT);
                        if ($id === false || $id <= $lastSeenId) {
                            throw new \RuntimeException('Invalid source snapshot order or identity');
                        }
                        $lastSeenId = $id;
                        $ids[] = $id;
                    }
                    $scanned += count($ids);
                    $prior = DB::table('arkan_preview_rows')->where('environment', 'production')->where('source_table', $table)->whereIn('source_id', $ids)->pluck('payload', 'source_id')->all();
                    $batch = [];
                    $changedRows = [];
                    foreach ($rows as $r) {
                        $id = (int) $r[$key];
                        $json = json_encode($r, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                        if (isset($prior[$id]) && json_decode($prior[$id], true) == json_decode($json, true)) {
                            continue;
                        }
                        $batch[] = ['environment' => 'production', 'source_table' => $table, 'source_id' => $id, 'payload' => $json, 'observed_at' => now()];
                        $changedRows[] = $r;
                    }
                    DB::transaction(function () use ($batch, $changedRows, $table) {
                        app(ArkanOperationalAccess::class)->assertRead();
                        if ($batch) {
                            DB::table('arkan_preview_rows')->upsert($batch, ['environment', 'source_table', 'source_id'], ['payload', 'observed_at']);
                        }
                        if ($changedRows && app(ArkanOperationalAccess::class)->canMaterialize()) {
                            app(ArkanOperationalSync::class)->enqueue($table, $changedRows);
                        }
                    });
                    $changed += count($batch);
                    $state->save('reference.checkpoint.'.$table, [
                        'last_cursor' => $lastSeenId,
                        'scanned' => $priorScanned + $scanned,
                        'updated_at' => now()->toIso8601String(),
                    ]);
                    if ($budgetSeconds > 0 && (microtime(true) - $startedAt) >= $budgetSeconds) {
                        $paused = true;

                        return false;
                    }

                    return true;
                }, $afterId);

                $staged = DB::table('arkan_preview_rows')->where('environment', 'production')->where('source_table', $table)->count();
                if ($paused) {
                    $result[$table] = [
                        'resumable' => true,
                        'last_cursor' => $lastSeenId,
                        'scanned_count' => $priorScanned + $scanned,
                        'staged_count' => $staged,
                        'changed' => $changed,
                        'complete' => false,
                        'paused_at' => now()->toIso8601String(),
                    ];
                    $state->save('reference.'.$table, $result[$table]);
                    if (in_array($table, ['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'], true)) {
                        $state->save('operational.snapshot.'.$table, [
                            'complete_at' => null,
                            'resumable' => true,
                            'last_cursor' => $lastSeenId,
                            'scanned_count' => $priorScanned + $scanned,
                            'staged_count' => $staged,
                        ]);
                    }

                    continue;
                }

                $totalExpected = $expectedTotal ?? $count;
                $totalScanned = $afterId > 0 ? ($priorScanned + $scanned) : $scanned;
                $complete = self::isCompleteSnapshot($totalExpected, $totalScanned, $staged);
                $state->save('reference.checkpoint.'.$table, [
                    'last_cursor' => 0,
                    'scanned' => 0,
                    'completed_at' => $complete ? now()->toIso8601String() : null,
                ]);
                $result[$table] = [
                    'source_count' => $totalExpected,
                    'scanned_count' => $totalScanned,
                    'staged_count' => $staged,
                    'changed' => $changed,
                    'complete' => $complete,
                    'missing_or_deleted' => max(0, $staged - $totalExpected),
                    'last_success' => now()->toIso8601String(),
                ];
                $state->save('reference.'.$table, $result[$table]);
                if (in_array($table, ['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'], true)) {
                    // Explicitly revoke a prior completion marker on a mismatched
                    // or stale snapshot; never treat stored extras as source rows.
                    $state->save('operational.snapshot.'.$table, [
                        'complete_at' => $complete ? now()->toIso8601String() : null,
                        'source_count' => $totalExpected,
                        'scanned_count' => $totalScanned,
                        'staged_count' => $staged,
                    ]);
                }
            } catch (\Throwable $e) {
                $state->failure('reference.'.$table, $e);
                $result[$table] = ['error' => class_basename($e)];
                report($e);
            } finally {
                $lock->release();
            }
        }

        return $result;
    }
}
