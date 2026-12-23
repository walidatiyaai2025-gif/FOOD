<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final class ArkanStockPreview
{
    public function run(string $environment): array
    {
        if (! in_array($environment, ['local', 'production'], true)) {
            throw new RuntimeException('Invalid preview scope');
        }
        if (! app()->environment('local')) {
            if ($environment !== 'production') {
                throw new RuntimeException('Invalid production preview scope');
            }
            app(ArkanOperationalAccess::class)->assertRead();
        }
        $lock = Cache::lock('arkan.stock.preview.'.$environment, 120);
        if (! $lock->get()) {
            throw new RuntimeException('Busy');
        }
        try {
            $c = app(ArkanIntegrationSettings::class)->connection($environment);
            if (($c['mode'] ?? 'direct_sql') !== 'direct_sql') {
                throw new RuntimeException('Direct SQL required');
            }
            $rows = app(ArkanDirectSqlSource::class)->stockSnapshot($c);
            DB::transaction(function () use ($rows, $environment) {
                DB::table('arkan_stock_preview')->where('environment', $environment)->delete();
                foreach ($rows as $row) {
                    $key = json_encode([$row['ItemID'], $row['StoreID'], $row['BranchID'], $row['StockDate']], JSON_THROW_ON_ERROR);
                    DB::table('arkan_stock_preview')->insert(['environment' => $environment, 'source_key' => hash('sha256', $key), 'payload' => json_encode($row, JSON_THROW_ON_ERROR), 'observed_at' => now()]);
                }
            });

            return ['read' => count($rows), 'complete' => true];
        } finally {
            $lock->release();
        }
    }
}
