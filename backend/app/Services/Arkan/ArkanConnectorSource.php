<?php

namespace App\Services\Arkan;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class ArkanConnectorSource implements ArkanReadSource
{
    public function probe(array $connection): array
    {
        $result = $this->get($connection, '/v1/health');

        if (($result['ok'] ?? false) !== true || ! is_string($result['database'] ?? null)) {
            throw new RuntimeException('Arkan Connector health response is invalid.');
        }

        return [
            'healthy' => true,
            'database' => mb_substr($result['database'], 0, 128),
            'mode' => 'connector_api',
        ];
    }

    public function schema(array $connection): array
    {
        $result = $this->get($connection, '/v1/schema');

        if (($result['ok'] ?? false) !== true || ! is_array($result['tables'] ?? null)) {
            throw new RuntimeException('Arkan Connector schema response is invalid.');
        }

        $allowed = array_merge(ArkanSourceCatalog::tables(), [ArkanReadinessService::REQUIRED_STOCK_VIEW]);
        $tables = [];

        foreach (array_slice($result['tables'], 0, 40) as $table) {
            if (! is_array($table) || ! in_array($table['name'] ?? '', $allowed, true)) {
                continue;
            }

            $columns = [];
            foreach (array_slice((array) ($table['columns'] ?? []), 0, 80) as $column) {
                if (! is_array($column)) {
                    continue;
                }

                $name = (string) ($column['name'] ?? '');
                $type = (string) ($column['type'] ?? '');
                if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,127}$/D', $name)) {
                    $columns[] = ['name' => $name, 'type' => mb_substr($type, 0, 40)];
                }
            }

            $tables[] = ['name' => $table['name'], 'columns' => $columns];
        }

        return $tables;
    }

    /**
     * @param  array<string,mixed>  $connection
     * @return array{rows:list<array<string,mixed>>,next_cursor:int|null}
     */
    public function page(array $connection, string $table, int $afterId = 0, int $limit = 100): array
    {
        $allowed = ArkanSourceCatalog::allowedColumns($table);
        $key = ArkanSourceCatalog::primaryKey($table);
        if ($afterId < 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid Arkan page boundary.');
        }

        $json = $this->get($connection, '/v1/rows', [
            'table' => $table,
            'after_id' => $afterId,
            'limit' => $limit,
        ]);

        if (($json['ok'] ?? false) !== true || ! is_array($json['rows'] ?? null)
            || count($json['rows']) > $limit) {
            throw new RuntimeException('Arkan Connector row page is invalid.');
        }

        $rows = [];
        $last = $afterId;
        foreach ($json['rows'] as $row) {
            $id = is_array($row) ? ($row[$key] ?? $row['ID'] ?? null) : null;
            if (! is_array($row)
                || (! is_int($id) && ! is_string($id))
                || ! preg_match('/^[1-9][0-9]*$/D', (string) $id)
                || filter_var($id, FILTER_VALIDATE_INT) === false
                || (int) $id <= $last) {
                throw new RuntimeException('Arkan Connector source key order is invalid.');
            }

            $last = (int) $id;
            $rows[] = array_intersect_key($row, array_flip($allowed));
        }

        $next = $json['next_cursor'] ?? null;
        if ($next !== null && (! is_int($next) || $next !== $last || $rows === [])) {
            throw new RuntimeException('Arkan Connector continuation cursor is invalid.');
        }

        return ['rows' => $rows, 'next_cursor' => $next];
    }

    /** @return list<array<string,mixed>> */
    public function currentStockSnapshot(array $connection): array
    {
        $json = $this->get($connection, '/v1/current-stock');
        if (($json['ok'] ?? false) !== true || ! is_array($json['rows'] ?? null)) {
            throw new RuntimeException('Arkan Connector current stock response is invalid.');
        }

        return array_values(array_filter($json['rows'], 'is_array'));
    }

    /** @return array<string,int> */
    public function sourceCounts(array $connection): array
    {
        $json = $this->get($connection, '/v1/counts');
        if (($json['ok'] ?? false) !== true || ! is_array($json['counts'] ?? null)) {
            throw new RuntimeException('Arkan Connector table counts response is invalid.');
        }

        $out = [];
        foreach ($json['counts'] as $table => $count) {
            if (is_string($table) && is_numeric($count)) {
                $out[$table] = max(0, (int) $count);
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function get(array $connection, string $path, array $query = []): array
    {
        $url = rtrim(trim((string) ($connection['endpoint'] ?? '')), '/');
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $localHttp = $scheme === 'http'
            && in_array($host, ['localhost', '127.0.0.1', '::1'], true)
            && app()->environment('local', 'testing');

        if (($scheme !== 'https' && ! $localHttp)
            || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_IPV6) === false
                && ! preg_match('/^[a-z0-9.-]+$/D', $host)) {
            throw new RuntimeException('Arkan Connector must use a valid HTTPS endpoint.');
        }

        $token = (string) ($connection['token'] ?? '');
        if ($token === '') {
            throw new RuntimeException('Arkan Connector token is not configured.');
        }

        $attempts = 0;
        $lastResponse = null;
        while ($attempts < 3) {
            $attempts++;
            try {
                $response = Http::acceptJson()
                    ->withToken($token)
                    ->timeout(8)
                    ->connectTimeout(3)
                    ->withoutRedirecting()
                    ->get($url.$path, $query);

                if ($response->successful()) {
                    $json = $response->json();
                    if (! is_array($json)) {
                        throw new RuntimeException('Arkan Connector returned an invalid payload.');
                    }

                    return $json;
                }

                $lastResponse = $response;
                if (! in_array($response->status(), [429, 502, 503, 504], true)) {
                    break;
                }
            } catch (ConnectionException $exception) {
                if ($attempts >= 3) {
                    throw new RuntimeException('Arkan Connector request failed after retries.', 0, $exception);
                }
            }

            if ($attempts < 3 && ! app()->runningUnitTests()) {
                usleep($attempts === 1 ? 200_000 : 600_000);
            }
        }

        throw new RuntimeException('Arkan Connector returned an unsuccessful response'.($lastResponse ? ' (HTTP '.$lastResponse->status().')' : '').'.');
    }
}
