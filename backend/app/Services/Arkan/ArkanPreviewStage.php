<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ArkanPreviewStage
{
    public function run(string $environment, string $table, int $maxPages = 10): array
    {
        if (! app()->environment('local')) {
            if ($environment !== 'production') {
                throw new RuntimeException('Invalid production preview scope');
            }
            app(ArkanOperationalAccess::class)->assertRead();
        }
        if (! in_array($environment, ['local', 'production'], true) || $maxPages < 1 || $maxPages > 100) {
            throw new RuntimeException('Invalid preview scope');
        }
        ArkanSourceCatalog::allowedColumns($table);
        $key = match ($table) {
            'wh_TransHeader' => 'HeaderId','wh_TransDetails' => 'DetailId','gl_EntryDetails' => 'DetailId','gl_EntryHeader' => 'HeaderID','wh_PrTransTypes' => 'PrTypeId', 'gl_TempEntryDetails' => 'DetailID', 'gl_TempEntryHeader' => 'HeaderID', 'wh_PrTransDtls' => 'DetailId', default => 'ID'
        };
        $connection = app(ArkanIntegrationSettings::class)->connection($environment);
        $source = app(ArkanSourceFactory::class)->for($connection);
        $probe = $source->probe($connection);
        if (! ($probe['healthy'] ?? false) || strcasecmp($probe['database'] ?? '', 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }
        $lock = Cache::lock('arkan.preview.'.$environment.'.'.$table, 600);
        if (! $lock->get()) {
            throw new RuntimeException('Preview busy');
        }
        try {
            $cursor = (int) DB::table('arkan_preview_rows')->where('environment', $environment)->where('source_table', $table)->max('source_id');
            $count = 0;
            for ($i = 0; $i < $maxPages; $i++) {
                $page = $source->page($connection, $table, $cursor, 100);
                $last = $cursor;
                $batch = [];
                foreach ($page['rows'] as $row) {
                    $id = filter_var($row[$key] ?? null, FILTER_VALIDATE_INT);
                    if ($id === false || $id <= $last) {
                        throw new RuntimeException('Invalid source key');
                    }
                    $last = $id;
                    $batch[] = ['environment' => $environment, 'source_table' => $table, 'source_id' => $id, 'payload' => json_encode($row, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE), 'observed_at' => now()];
                }
                if ($batch) {
                    DB::table('arkan_preview_rows')->upsert($batch, ['environment', 'source_table', 'source_id'], ['payload', 'observed_at']);
                }
                $count += count($batch);
                if ($page['next_cursor'] === null) {
                    return ['read' => $count, 'complete' => true, 'cursor' => $last];
                }
                if ($page['next_cursor'] !== $last || $last <= $cursor) {
                    throw new RuntimeException('Invalid continuation');
                }
                $cursor = $last;
            }

            return ['read' => $count, 'complete' => false, 'cursor' => $cursor];
        } finally {
            $lock->release();
        }
    }
}
