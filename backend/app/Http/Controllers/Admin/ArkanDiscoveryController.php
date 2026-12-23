<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Arkan\ArkanDatabaseDiscovery;
use App\Services\Arkan\ArkanGateService;
use App\Services\Arkan\ArkanIntegrationSettings;
use App\Services\Arkan\ArkanSourceCatalog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ArkanDiscoveryController extends Controller
{
    public function download(
        Request $request,
        ArkanIntegrationSettings $settings,
        ArkanDatabaseDiscovery $discovery,
    ): Response {
        $user = $request->user();
        abort_unless($user instanceof User && $user->hasRole('SUPER_ADMIN') && $user->is_active, 403);
        $input = $request->validate(['environment' => ['required', 'in:local,production']]);
        abort_unless(app()->environment('local') || app(ArkanGateService::class)->allowsRealSourceTrials(), 403);

        $connection = $settings->connection($input['environment']);
        try {
            if (($connection['mode'] ?? 'direct_sql') === 'connector_api') {
                $report = $this->fromConnector($connection);
            } else {
                $report = $discovery->inspect($connection);
            }
        } catch (Throwable $exception) {
            // Avoid logging nested SQL Server exception messages or endpoint credentials.
            return redirect()->route('admin.arkan-integration.index', ['tab' => 'discovery'])
                ->with('arkan_error', __('arkan_integration.discovery_failed'));
        }

        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return response($json, 200, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="FOODEX-Arkan-Database-Discovery.json"',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @param array<string, mixed> $connection */
    private function fromConnector(array $connection): array
    {
        $endpoint = rtrim(trim((string) ($connection['endpoint'] ?? '')), '/');
        $parts = parse_url($endpoint);
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment'])
            || (string) ($connection['token'] ?? '') === '') {
            throw new RuntimeException('Invalid secure Arkan Connector configuration.');
        }
        $response = Http::acceptJson()->withToken((string) $connection['token'])
            ->timeout(30)->connectTimeout(5)->withoutRedirecting()
            ->get($endpoint.'/v1/discovery');
        if (! $response->successful() || strlen($response->body()) > 8_000_000) {
            throw new RuntimeException('Arkan Connector discovery response failed.');
        }
        $report = $response->json();
        if (! is_array($report) || ($report['format'] ?? '') !== 'foodex-arkan-discovery-v1'
            || ($report['database'] ?? '') !== 'Foodex'
            || ($report['read_only'] ?? false) !== true
            || ($report['data_rows_included'] ?? true) !== false
            || ! is_array($report['tables'] ?? null)) {
            throw new RuntimeException('Invalid Arkan metadata report.');
        }
        // Never trust connector-supplied report fields; build a strict metadata-only projection.
        $tables = [];
        foreach (array_slice($report['tables'], 0, 3000) as $table) {
            if (! is_array($table)) {
                throw new RuntimeException('Invalid table metadata.');
            }
            $name = $this->identifier($table['name'] ?? null);
            $schema = $this->identifier($table['schema'] ?? null);
            $columns = [];
            foreach (array_slice((array) ($table['columns'] ?? []), 0, 1000) as $column) {
                if (! is_array($column)) {
                    throw new RuntimeException('Invalid column metadata.');
                }
                $columns[] = [
                    'name' => $this->identifier($column['name'] ?? null),
                    'type' => $this->identifier($column['type'] ?? null),
                    'max_length' => (int) ($column['max_length'] ?? 0),
                    'precision' => (int) ($column['precision'] ?? 0),
                    'scale' => (int) ($column['scale'] ?? 0),
                    'nullable' => ($column['nullable'] ?? false) === true,
                    'identity' => ($column['identity'] ?? false) === true,
                    'primary_key' => ($column['primary_key'] ?? false) === true,
                ];
            }
            $tables[] = [
                'schema' => $schema, 'name' => $name,
                'estimated_rows' => max(0, (int) ($table['estimated_rows'] ?? 0)),
                'columns' => $columns,
            ];
        }
        $relationships = [];
        foreach (array_slice((array) ($report['foreign_keys'] ?? []), 0, 20000) as $relation) {
            if (! is_array($relation)) {
                throw new RuntimeException('Invalid foreign key metadata.');
            }
            $safe = [];
            foreach (['source_schema', 'source_table', 'source_column', 'target_schema', 'target_table', 'target_column', 'constraint_name'] as $key) {
                $safe[$key] = $this->identifier($relation[$key] ?? null);
            }
            $relationships[] = $safe;
        }
        $indexes = [];
        foreach (array_slice((array) ($report['indexes'] ?? []), 0, 20000) as $index) {
            if (! is_array($index)) {
                throw new RuntimeException('Invalid index metadata.');
            }
            $safe = [];
            foreach (['schema_name', 'table_name', 'index_name', 'column_name'] as $key) {
                $safe[$key] = $this->identifier($index[$key] ?? null);
            }
            $safe['key_ordinal'] = (int) ($index['key_ordinal'] ?? 0);
            $safe['is_unique'] = ($index['is_unique'] ?? false) === true || ($index['is_unique'] ?? 0) === 1;
            $safe['is_primary_key'] = ($index['is_primary_key'] ?? false) === true || ($index['is_primary_key'] ?? 0) === 1;
            $indexes[] = $safe;
        }
        $expected = ArkanSourceCatalog::tables();
        $available = array_column($tables, 'name');

        return [
            'format' => 'foodex-arkan-discovery-v1',
            'generated_at_utc' => now('UTC')->toIso8601String(),
            'database' => 'Foodex',
            'read_only' => true,
            'data_rows_included' => false,
            'estimates_not_exact_counts' => true,
            'summary' => [
                'tables' => count($tables),
                'columns' => array_sum(array_map(static fn (array $t): int => count($t['columns']), $tables)),
                'foreign_key_columns' => count($relationships),
                'index_columns' => count($indexes),
            ],
            'mapping_hints' => [
                'expected_tables' => $expected,
                'available_expected_tables' => array_values(array_intersect($expected, $available)),
                'missing_expected_tables' => array_values(array_diff($expected, $available)),
            ],
            'tables' => $tables, 'foreign_keys' => $relationships, 'indexes' => $indexes,
        ];
    }

    private function identifier(mixed $value): string
    {
        if (! is_string($value) || ! preg_match('/^[A-Za-z0-9_ .-]{1,128}$/D', $value)) {
            throw new RuntimeException('Invalid connector metadata identifier.');
        }

        return $value;
    }
}
