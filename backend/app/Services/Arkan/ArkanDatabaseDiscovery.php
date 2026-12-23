<?php

namespace App\Services\Arkan;

use PDO;
use RuntimeException;

final class ArkanDatabaseDiscovery
{
    /**
     * Metadata only: no SELECT from business tables and no arbitrary SQL.
     * All identifiers come from the SQL Server system catalog.
     *
     * @param  array<string, mixed>  $connection
     * @return array<string, mixed>
     */
    public function inspect(array $connection): array
    {
        if (! extension_loaded('pdo_sqlsrv')) {
            throw new RuntimeException('The PDO SQL Server extension is unavailable. Use a trusted Arkan Connector.');
        }

        $host = trim((string) ($connection['host'] ?? ''));
        $database = trim((string) ($connection['database'] ?? ''));
        $port = (int) ($connection['port'] ?? 1433);
        if (! preg_match('/^[A-Za-z0-9._\\\\-]{1,160}$/D', $host)
            || ! preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $database)
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid SQL Server connection configuration.');
        }

        $trustCert = (bool) ($connection['trust_server_certificate'] ?? false);
        $trustFlag = $trustCert ? 'yes' : 'no';
        $pdo = new PDO(
            "sqlsrv:Server={$host},{$port};Database={$database};Encrypt=yes;TrustServerCertificate={$trustFlag};LoginTimeout=5",
            (string) ($connection['username'] ?? ''),
            (string) ($connection['password'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLSRV_ATTR_QUERY_TIMEOUT => 8],
        );

        $identity = $pdo->query('SELECT DB_NAME() AS name')->fetch(PDO::FETCH_ASSOC);
        if (strcasecmp((string) ($identity['name'] ?? ''), 'Foodex') !== 0) {
            throw new RuntimeException('Unrecognized Arkan database identity.');
        }

        $rows = $pdo->query(<<<'SQL'
            SELECT s.name AS schema_name, t.name AS table_name,
                c.name AS column_name, ty.name AS data_type,
                c.max_length, c.precision AS numeric_precision, c.scale AS numeric_scale,
                c.is_nullable, c.is_identity,
                CASE WHEN pk.column_id IS NOT NULL THEN 1 ELSE 0 END AS is_primary_key,
                COALESCE(sz.estimated_rows, 0) AS estimated_rows
            FROM sys.tables t
            JOIN sys.schemas s ON s.schema_id = t.schema_id
            JOIN sys.columns c ON c.object_id = t.object_id
            JOIN sys.types ty ON ty.user_type_id = c.user_type_id
            LEFT JOIN (
                SELECT ic.object_id, ic.column_id
                FROM sys.indexes i
                JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
                WHERE i.is_primary_key = 1
            ) pk ON pk.object_id = c.object_id AND pk.column_id = c.column_id
            LEFT JOIN (
                SELECT object_id, SUM(rows) AS estimated_rows
                FROM sys.partitions
                WHERE index_id IN (0, 1)
                GROUP BY object_id
            ) sz ON sz.object_id = t.object_id
            WHERE t.is_ms_shipped = 0
            ORDER BY s.name, t.name, c.column_id
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $tables = [];
        foreach ($rows as $row) {
            $key = (string) $row['schema_name'].'.'.(string) $row['table_name'];
            $tables[$key] ??= [
                'schema' => (string) $row['schema_name'],
                'name' => (string) $row['table_name'],
                'estimated_rows' => (int) $row['estimated_rows'],
                'columns' => [],
            ];
            $tables[$key]['columns'][] = [
                'name' => (string) $row['column_name'],
                'type' => (string) $row['data_type'],
                'max_length' => (int) $row['max_length'],
                'precision' => (int) $row['numeric_precision'],
                'scale' => (int) $row['numeric_scale'],
                'nullable' => (bool) $row['is_nullable'],
                'identity' => (bool) $row['is_identity'],
                'primary_key' => (bool) $row['is_primary_key'],
            ];
        }

        $relations = $pdo->query(<<<'SQL'
            SELECT OBJECT_SCHEMA_NAME(fk.parent_object_id) AS source_schema,
                OBJECT_NAME(fk.parent_object_id) AS source_table,
                pc.name AS source_column,
                OBJECT_SCHEMA_NAME(fk.referenced_object_id) AS target_schema,
                OBJECT_NAME(fk.referenced_object_id) AS target_table,
                rc.name AS target_column, fk.name AS constraint_name
            FROM sys.foreign_key_columns fkc
            JOIN sys.foreign_keys fk ON fk.object_id = fkc.constraint_object_id
            JOIN sys.columns pc ON pc.object_id = fkc.parent_object_id AND pc.column_id = fkc.parent_column_id
            JOIN sys.columns rc ON rc.object_id = fkc.referenced_object_id AND rc.column_id = fkc.referenced_column_id
            ORDER BY source_schema, source_table, fk.name, fkc.constraint_column_id
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $indexes = $pdo->query(<<<'SQL'
            SELECT s.name AS schema_name, t.name AS table_name, i.name AS index_name,
                i.is_unique, i.is_primary_key, ic.key_ordinal, c.name AS column_name
            FROM sys.indexes i
            JOIN sys.tables t ON t.object_id = i.object_id
            JOIN sys.schemas s ON s.schema_id = t.schema_id
            JOIN sys.index_columns ic ON ic.object_id = i.object_id AND ic.index_id = i.index_id
            JOIN sys.columns c ON c.object_id = ic.object_id AND c.column_id = ic.column_id
            WHERE i.name IS NOT NULL AND ic.is_included_column = 0 AND t.is_ms_shipped = 0
            ORDER BY s.name, t.name, i.name, ic.key_ordinal
            SQL)->fetchAll(PDO::FETCH_ASSOC);

        $catalog = ['wh_Customers', 'wh_Items', 'wh_PriceTypes', 'wh_ItemBarCodes',
            'wh_Stores', 'wh_TransHeader', 'wh_TransDetails', 'wh_SalesReps'];
        $available = array_map(static fn (array $table): string => $table['name'], array_values($tables));
        $report = [
            'format' => 'foodex-arkan-discovery-v1',
            'generated_at_utc' => now('UTC')->toIso8601String(),
            'database' => 'Foodex',
            'read_only' => true,
            'data_rows_included' => false,
            'estimates_not_exact_counts' => true,
            'summary' => [
                'tables' => count($tables),
                'columns' => array_sum(array_map(static fn (array $table): int => count($table['columns']), $tables)),
                'foreign_key_columns' => count($relations),
                'index_columns' => count($indexes),
            ],
            'mapping_hints' => [
                'expected_tables' => $catalog,
                'available_expected_tables' => array_values(array_intersect($catalog, $available)),
                'missing_expected_tables' => array_values(array_diff($catalog, $available)),
                'note' => 'Names are hypotheses. Verify actual IDs, product units, invoice status and warehouse stock rules before implementation.',
            ],
            'tables' => array_values($tables),
            'foreign_keys' => $relations,
            'indexes' => $indexes,
        ];

        // Never export server hostname, user identity, passwords or connection strings.
        return $report;
    }
}
