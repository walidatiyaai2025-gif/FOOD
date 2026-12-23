<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

final class ArkanLivePreviewSync
{
    public function run(): array
    {
        $access = app(ArkanOperationalAccess::class);
        $access->assertRead();
        $source = app(ArkanDirectSqlSource::class);
        $connection = app(ArkanIntegrationSettings::class)->connection('production');
        $engine = app(ArkanConvergence::class);
        $results = [];
        foreach (['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans', 'wh_CustomerItemsPrice'] as $table) {
            $lock = Cache::lock('arkan.preview.production.'.$table, 120);
            if (! $lock->get()) {
                $results[$table] = ['busy' => true];

                continue;
            }
            $scope = 'delta.'.$table;
            try {
                $previous = $engine->state($scope);
                $clock = CarbonImmutable::createFromFormat('YmdHis', $source->sourceClock($connection), 'UTC');
                $since = $previous['source_watermark'] ?? $clock->subMinutes(10)->format('YmdHis');
                $next = $clock->subMinutes(5)->format('YmdHis');
                if (strcmp($next, $since) < 0) {
                    throw new RuntimeException('Source clock moved backwards');
                }
                $result = $source->liveChanges($connection, $table, $since);
                $ids = array_map(fn ($row) => (int) ($row[$result['key']] ?? 0), $result['rows']);
                $prior = [];
                foreach (array_chunk($ids, 500) as $chunk) {
                    $prior += DB::table('arkan_preview_rows')->where('environment', 'production')->where('source_table', $table)->whereIn('source_id', $chunk)->pluck('payload', 'source_id')->all();
                }
                $batch = [];
                $changed = [];
                foreach ($result['rows'] as $row) {
                    $id = filter_var($row[$result['key']] ?? null, FILTER_VALIDATE_INT);
                    if ($id === false || $id <= 0) {
                        throw new RuntimeException('Invalid source identity');
                    }
                    $json = json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
                    if (isset($prior[$id]) && json_decode($prior[$id], true) == json_decode($json, true)) {
                        continue;
                    }
                    $batch[] = ['environment' => 'production', 'source_table' => $table, 'source_id' => $id, 'payload' => $json, 'observed_at' => now()];
                    $changed[] = $row;
                }
                $state = ['source_watermark' => $next, 'last_success' => now()->toIso8601String(), 'read' => count($batch)];
                DB::transaction(function () use ($access, $batch, $changed, $table, $engine, $scope, $state): void {
                    $access->assertRead();
                    foreach (array_chunk($batch, 100) as $rows) {
                        DB::table('arkan_preview_rows')->upsert($rows, ['environment', 'source_table', 'source_id'], ['payload', 'observed_at']);
                    }
                    if ($changed && app(ArkanOperationalAccess::class)->canMaterialize()) {
                        app(ArkanOperationalSync::class)->enqueue($table, $changed);
                    }
                    $engine->save($scope, $state);
                });
                $results[$table] = $state;
            } catch (Throwable $e) {
                $engine->failure($scope, $e);
                $results[$table] = ['error' => class_basename($e)];
            } finally {
                $lock->release();
            }
        }

        return $results;
    }
}
