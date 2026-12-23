<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class ArkanReferenceSync
{
    public function run(array $tables): array
    {
        app(ArkanOperationalAccess::class)->assertRead();
        $source = app(ArkanDirectSqlSource::class);
        $settings = app(ArkanIntegrationSettings::class);
        $state = app(ArkanConvergence::class);
        $result = [];
        foreach ($tables as $table) {
            $lock = Cache::lock('arkan.preview.production.'.$table, 3600);
            if (! $lock->get()) {
                $result[$table] = ['busy' => true];

                continue;
            }
            try {
                $changed = 0;
                $count = $source->streamSnapshot($settings->connection('production'), $table, function ($rows, $key) use ($table, &$changed) {
                    $ids = array_map(fn ($r) => (int) $r[$key], $rows);
                    if (in_array(0, $ids, true) || count(array_unique($ids)) !== count($ids)) {
                        throw new \RuntimeException('Invalid source identity');
                    }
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
                        }if ($changedRows && app(ArkanOperationalAccess::class)->canMaterialize()) {
                            app(ArkanOperationalSync::class)->enqueue($table, $changedRows);
                        }
                    });
                    $changed += count($batch);
                });
                $staged = DB::table('arkan_preview_rows')->where('environment', 'production')->where('source_table', $table)->count();
                $result[$table] = ['source_count' => $count, 'staged_count' => $staged, 'changed' => $changed, 'missing_or_deleted' => max(0, $staged - $count), 'last_success' => now()->toIso8601String()];
                $state->save('reference.'.$table, $result[$table]);
                if (in_array($table, ['wh_TransHeader', 'wh_TransDetails', 'wh_PrTrans'], true) && $staged >= $count) {
                    $state->save('operational.snapshot.'.$table, ['complete_at' => now()->toIso8601String(), 'source_count' => $count]);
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
