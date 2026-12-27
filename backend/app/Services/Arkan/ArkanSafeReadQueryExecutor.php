<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use PDO;
use PDOStatement;
use RuntimeException;

/**
 * Centralized driver-aware read-only SQL executor for Arkan SQL Server.
 *
 * Microsoft SQLSRV retains parameterized prepared statements.
 * FreeTDS PDO_ODBC (pdo_odbc_gnutls) throws SQLSTATE[HY090] on SQLBindParameter/SQLExecute,
 * so it uses strictly allowlisted identifiers, typed integer bounds, and canonical datetime literals.
 */
final class ArkanSafeReadQueryExecutor
{
    public const STRATEGY_SQLSRV = 'pdo_sqlsrv';

    public const STRATEGY_ODBC_GNUTLS = 'pdo_odbc_gnutls';

    private const EXTRA_ALLOWED_TABLES = [
        'wh_ItemStockOnHand' => ['ItemID', 'StoreID', 'BranchID', 'CurrentStock', 'StockDate'],
        'wh_vw_ItemStock2Now' => ['ItemID', 'stocK', 'StoreId', 'IsCarTrans', 'StoreCode'],
    ];

    /**
     * Validate that both connection and actual query execution (metadata + bounded read)
     * succeed under the selected driver before caching the driver strategy.
     */
    public function probeQueryCapability(PDO $pdo, string $strategy): array
    {
        $identityStmt = $pdo->query('SELECT DB_NAME() AS database_name, 1 AS query_ok');
        if ($identityStmt === false) {
            throw new RuntimeException('Arkan query capability probe failed on DB_NAME().');
        }
        try {
            $identity = $identityStmt->fetch(PDO::FETCH_ASSOC);
        } finally {
            $identityStmt->closeCursor();
            unset($identityStmt);
        }
        $dbName = is_array($identity) ? trim((string) ($identity['database_name'] ?? '')) : '';
        if ($dbName === '' || (int) ($identity['query_ok'] ?? 0) !== 1) {
            throw new RuntimeException('Arkan query capability probe returned invalid database identity.');
        }

        $columns = $this->fetchTableColumns($pdo, $strategy, 'wh_Customers');
        if ($columns === []) {
            throw new RuntimeException('Arkan query capability probe could not discover wh_Customers columns.');
        }

        $sampleStmt = $this->executeBoundedSelect($pdo, $strategy, 'wh_Customers', ['ID'], 'ID', 0, 1);
        try {
            $sampleStmt->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $sampleStmt->closeCursor();
            unset($sampleStmt);
        }

        return [
            'healthy' => true,
            'database' => $dbName,
            'strategy' => $strategy,
            'query_capability_verified' => true,
        ];
    }

    /**
     * @return list<string>
     */
    public function allowedColumns(string $table): array
    {
        $this->assertSafeIdentifier($table, 'table');

        if (isset(self::EXTRA_ALLOWED_TABLES[$table])) {
            return self::EXTRA_ALLOWED_TABLES[$table];
        }

        return ArkanSourceCatalog::allowedColumns($table);
    }

    /**
     * @return list<string>
     */
    public function fetchTableColumns(PDO $pdo, string $strategy, string $table): array
    {
        $this->allowedColumns($table);

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $stmt = $pdo->query(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 WHERE t.name = '{$table}' AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            if ($stmt === false) {
                throw new RuntimeException('Arkan source metadata query failed.');
            }
        } else {
            $stmt = $pdo->prepare(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 WHERE t.name = ? AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            $stmt->execute([$table]);
        }

        try {
            return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } finally {
            $stmt->closeCursor();
            unset($stmt);
        }
    }

    /**
     * @return list<string>
     */
    public function fetchViewColumns(PDO $pdo, string $strategy, string $view): array
    {
        $this->assertSafeIdentifier($view, 'view');
        $this->allowedColumns($view);

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $stmt = $pdo->query(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.views v ON v.object_id = c.object_id
                 WHERE SCHEMA_NAME(v.schema_id) = 'dbo' AND v.name = '{$view}' ORDER BY c.column_id",
            );
            if ($stmt === false) {
                throw new RuntimeException('Arkan stock view metadata query failed.');
            }
        } else {
            $stmt = $pdo->prepare(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.views v ON v.object_id = c.object_id
                 WHERE SCHEMA_NAME(v.schema_id) = 'dbo' AND v.name = ? ORDER BY c.column_id",
            );
            $stmt->execute([$view]);
        }

        try {
            return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
        } finally {
            $stmt->closeCursor();
            unset($stmt);
        }
    }

    /**
     * @param  list<string>  $columns
     */
    public function executeBoundedSelect(
        PDO $pdo,
        string $strategy,
        string $table,
        array $columns,
        string $key,
        int $afterId,
        int $limit,
    ): PDOStatement {
        $allowed = $this->allowedColumns($table);
        $selected = array_values(array_intersect($allowed, $columns));
        if ($selected === [] || ! in_array($key, $allowed, true)) {
            throw new RuntimeException('Invalid Arkan select column set.');
        }

        if ($afterId < 0 || $limit < 1 || $limit > 500) {
            throw new RuntimeException('Invalid Arkan page boundary.');
        }

        $identifiers = implode(', ', array_map(
            static fn (string $column): string => '['.$column.']',
            $selected,
        ));

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $cursor = (int) $afterId;
            $stmt = $pdo->query("SELECT TOP {$limit} {$identifiers} FROM [dbo].[{$table}] WHERE [{$key}] > {$cursor} ORDER BY [{$key}]");
            if ($stmt === false) {
                throw new RuntimeException('Arkan source page query failed.');
            }

            return $stmt;
        }

        $stmt = $pdo->prepare("SELECT TOP {$limit} {$identifiers} FROM [dbo].[{$table}] WHERE [{$key}] > ? ORDER BY [{$key}]");
        $stmt->bindValue(1, $afterId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt;
    }

    /**
     * @return array<string,string> map of column name => lowercase SQL Server type name
     */
    public function fetchTableColumnTypes(PDO $pdo, string $strategy, string $table): array
    {
        $this->allowedColumns($table);

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $stmt = $pdo->query(
                "SELECT c.name AS column_name, ty.name AS column_type
                 FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 JOIN sys.types ty ON ty.user_type_id = c.user_type_id
                 WHERE t.name = '{$table}' AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            if ($stmt === false) {
                throw new RuntimeException('Arkan source metadata query failed.');
            }
        } else {
            $stmt = $pdo->prepare(
                "SELECT c.name AS column_name, ty.name AS column_type
                 FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 JOIN sys.types ty ON ty.user_type_id = c.user_type_id
                 WHERE t.name = ? AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            $stmt->execute([$table]);
        }

        try {
            $types = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $name = (string) ($row['column_name'] ?? '');
                if ($name !== '') {
                    $types[$name] = strtolower((string) ($row['column_type'] ?? ''));
                }
            }

            return $types;
        } finally {
            $stmt->closeCursor();
            unset($stmt);
        }
    }

    /**
     * @param  list<string>  $columns
     * @param  list<string>  $dateColumns
     * @param  array<string,string>  $columnTypes
     * @return list<array<string,mixed>>
     */
    public function fetchLiveChanges(
        PDO $pdo,
        string $strategy,
        string $table,
        array $columns,
        array $dateColumns,
        string $key,
        string $since,
        int $limit = 10001,
        array $columnTypes = [],
    ): array {
        $allowed = $this->allowedColumns($table);
        $selected = array_values(array_intersect($allowed, $columns));
        $dates = array_values(array_intersect(['InsertDateTime', 'UpdateDateTime'], $dateColumns, $selected));
        if ($selected === [] || $dates === [] || ! in_array($key, $selected, true)) {
            throw new RuntimeException('Invalid Arkan liveChanges specification.');
        }
        if ($limit < 1 || $limit > 10001) {
            throw new RuntimeException('Invalid Arkan liveChanges boundary.');
        }

        $parsed = $this->parseTimestampCutoff($since);
        $bigintCutoff = $parsed->format('YmdHis');
        $datetimeCutoff = $parsed->format('Y-m-d H:i:s');
        $fields = implode(',', array_map(static fn (string $c): string => '['.$c.']', $selected));

        $predicates = [];
        $bindings = [];
        foreach ($dates as $col) {
            $type = strtolower((string) ($columnTypes[$col] ?? 'bigint'));
            $isDatetime = in_array($type, ['datetime', 'datetime2', 'smalldatetime', 'datetimeoffset', 'date'], true);
            if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
                $predicates[] = $isDatetime
                    ? "[{$col}] >= '{$datetimeCutoff}'"
                    : "[{$col}] >= {$bigintCutoff}";
            } else {
                $predicates[] = "[{$col}] >= ?";
                $bindings[] = $isDatetime ? $datetimeCutoff : $bigintCutoff;
            }
        }
        $where = implode(' OR ', $predicates);

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $stmt = $pdo->query("SELECT TOP {$limit} {$fields} FROM [dbo].[{$table}] WHERE {$where} ORDER BY [{$key}]");
            if ($stmt === false) {
                throw new RuntimeException('Arkan source changes query failed.');
            }
        } else {
            $stmt = $pdo->prepare("SELECT TOP {$limit} {$fields} FROM [dbo].[{$table}] WHERE {$where} ORDER BY [{$key}]");
            $stmt->execute($bindings);
        }

        try {
            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $stmt->closeCursor();
            unset($stmt);
        }
    }

    private function parseTimestampCutoff(string $since): CarbonImmutable
    {
        $trimmed = trim($since);
        if ($trimmed === '') {
            throw new RuntimeException('Invalid Arkan timestamp cutoff.');
        }

        if (preg_match('/^\d{14}$/D', $trimmed) === 1) {
            $dt = CarbonImmutable::createFromFormat('YmdHis', $trimmed, 'UTC');
            if ($dt === null || $dt->format('YmdHis') !== $trimmed) {
                throw new RuntimeException('Invalid 14-digit Arkan timestamp cutoff.');
            }

            return $dt;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $trimmed) !== 1) {
            throw new RuntimeException('Malformed Arkan timestamp cutoff.');
        }

        return CarbonImmutable::parse($trimmed, 'UTC');
    }

    /**
     * @param  list<string>  $columns
     */
    public function executeSnapshotQuery(
        PDO $pdo,
        string $strategy,
        string $table,
        array $columns,
        string $key,
        int $afterId = 0,
    ): PDOStatement {
        $allowed = $this->allowedColumns($table);
        $selected = array_values(array_intersect($allowed, $columns));
        if ($selected === [] || ! in_array($key, $selected, true)) {
            throw new RuntimeException('Invalid Arkan snapshot specification.');
        }
        if ($afterId < 0) {
            throw new RuntimeException('Invalid Arkan snapshot cursor.');
        }

        $fields = implode(',', array_map(static fn (string $c): string => '['.$c.']', $selected));

        if ($afterId === 0) {
            $stmt = $pdo->query("SELECT {$fields} FROM [dbo].[{$table}] ORDER BY [{$key}]");
            if ($stmt === false) {
                throw new RuntimeException('Arkan snapshot query failed: '.$table);
            }

            return $stmt;
        }

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $cursor = (int) $afterId;
            $stmt = $pdo->query("SELECT {$fields} FROM [dbo].[{$table}] WHERE [{$key}] > {$cursor} ORDER BY [{$key}]");
            if ($stmt === false) {
                throw new RuntimeException('Arkan snapshot query failed: '.$table);
            }

            return $stmt;
        }

        $stmt = $pdo->prepare("SELECT {$fields} FROM [dbo].[{$table}] WHERE [{$key}] > ? ORDER BY [{$key}]");
        $stmt->bindValue(1, $afterId, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt;
    }

    /**
     * Fetch a single allowlisted row by integer primary key for authoritative Unicode repair.
     *
     * @param  list<string>  $columns
     * @return array<string,mixed>|null
     */
    public function fetchRecordById(
        PDO $pdo,
        string $strategy,
        string $table,
        string $key,
        int $id,
        array $columns,
    ): ?array {
        if ($id < 1) {
            return null;
        }

        $allowed = $this->allowedColumns($table);
        $available = $this->fetchTableColumns($pdo, $strategy, $table);
        $selected = array_values(array_intersect($allowed, $available, $columns));
        if (! in_array($key, $allowed, true) || $selected === []) {
            return null;
        }
        if (! in_array($key, $selected, true)) {
            array_unshift($selected, $key);
        }

        $fields = implode(', ', array_map(static fn (string $c): string => '['.$c.']', $selected));

        if ($strategy === self::STRATEGY_ODBC_GNUTLS) {
            $stmt = $pdo->query("SELECT TOP 1 {$fields} FROM [dbo].[{$table}] WHERE [{$key}] = {$id}");
            if ($stmt === false) {
                throw new RuntimeException('Arkan single-record read failed.');
            }
        } else {
            $stmt = $pdo->prepare("SELECT TOP 1 {$fields} FROM [dbo].[{$table}] WHERE [{$key}] = ?");
            $stmt->bindValue(1, $id, PDO::PARAM_INT);
            $stmt->execute();
        }

        try {
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return is_array($row) ? $row : null;
        } finally {
            $stmt->closeCursor();
            unset($stmt);
        }
    }

    private function assertSafeIdentifier(string $identifier, string $kind): void
    {
        if (preg_match('/^[A-Za-z0-9_]+$/D', $identifier) !== 1) {
            throw new RuntimeException("Invalid Arkan source {$kind} identifier.");
        }
    }
}
