<?php

namespace App\Services\Arkan;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use PDO;
use RuntimeException;
use Throwable;

class ArkanDirectSqlSource implements ArkanReadSource
{
    public const STRATEGY_SQLSRV = 'pdo_sqlsrv';

    public const STRATEGY_ODBC_GNUTLS = 'pdo_odbc_gnutls';

    private ?string $lastEffectiveDriver = null;

    private bool $lastUsedLegacyTls = false;

    public function lastEffectiveDriver(): ?string
    {
        return $this->lastEffectiveDriver;
    }

    public function lastUsedLegacyTls(): bool
    {
        return $this->lastUsedLegacyTls;
    }

    public function probe(array $connection): array
    {
        $pdo = $this->connect($connection);
        $result = $pdo->query('SELECT DB_NAME() AS database_name, 1 AS query_ok');

        if ($result === false) {
            throw new RuntimeException('Arkan database query failed.');
        }

        $row = $result->fetch(PDO::FETCH_ASSOC);

        return [
            'healthy' => is_array($row)
                && trim((string) ($row['database_name'] ?? '')) !== ''
                && (int) ($row['query_ok'] ?? 0) === 1,
            'database' => (string) ($row['database_name'] ?? ''),
            'mode' => 'direct_sql',
            'effective_driver' => $this->lastEffectiveDriver,
            'legacy_tls' => $this->lastUsedLegacyTls,
        ];
    }

    public function schema(array $connection): array
    {
        $pdo = $this->connect($connection);
        // Trusted, fixed metadata query. No admin-supplied SQL or business table reads.
        $sql = "SELECT t.name AS table_name, c.name AS column_name, ty.name AS column_type
            FROM sys.tables t
            JOIN sys.columns c ON c.object_id = t.object_id
            JOIN sys.types ty ON ty.user_type_id = c.user_type_id
            WHERE SCHEMA_NAME(t.schema_id) = 'dbo' AND t.name IN ('wh_Customers', 'wh_Items', 'wh_PriceTypes', 'wh_ItemBarCodes',
                'wh_Stores', 'wh_TransHeader', 'wh_TransDetails', 'wh_SalesReps')
            ORDER BY t.name, c.column_id";
        $statement = $pdo->query($sql);

        if ($statement === false) {
            throw new RuntimeException('Arkan schema discovery failed.');
        }

        $tables = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) ($row['table_name'] ?? '');
            if ($name === '') {
                continue;
            }

            if (! isset($tables[$name])) {
                $tables[$name] = ['name' => $name, 'columns' => []];
            }

            if (count($tables[$name]['columns']) < 80) {
                $tables[$name]['columns'][] = [
                    'name' => (string) ($row['column_name'] ?? ''),
                    'type' => (string) ($row['column_type'] ?? ''),
                ];
            }
        }

        return array_values($tables);
    }

    /**
     * @param  array<string,mixed>  $connection
     * @return array{rows:list<array<string,mixed>>,next_cursor:int|null}
     */
    public function page(array $connection, string $table, int $afterId = 0, int $limit = 100): array
    {
        $allowed = ArkanSourceCatalog::allowedColumns($table);
        $key = match ($table) {
            'wh_TransHeader' => 'HeaderId', 'wh_TransDetails' => 'DetailId', 'gl_EntryDetails' => 'DetailId', 'gl_EntryHeader' => 'HeaderID', 'gl_TempEntryDetails' => 'DetailID', 'gl_TempEntryHeader' => 'HeaderID', 'wh_PrTransDtls' => 'DetailId', 'wh_PrTransTypes' => 'PrTypeId', default => 'ID'
        };
        if ($afterId < 0 || $limit < 1 || $limit > 100) {
            throw new RuntimeException('Invalid Arkan page boundary.');
        }

        $pdo = $this->connect($connection);
        if (preg_match('/^[A-Za-z0-9_]+$/D', $table) !== 1) {
            throw new RuntimeException('Invalid Arkan source table identifier.');
        }
        // The schema preview is limited to 80 columns for display. Do not use it
        // to select import columns: wide Arkan tables may have price/package fields
        // after that limit. Query metadata on the same read-only connection instead.
        if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
            // FreeTDS pdo_odbc throws SQLSTATE[HY090] on SQLBindParameter/SQLExecute;
            // use strictly allowlisted identifiers and typed integer cursor literals.
            $metadata = $pdo->query(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 WHERE t.name = '{$table}' AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            if ($metadata === false) {
                throw new RuntimeException('Arkan source metadata query failed.');
            }
        } else {
            $metadata = $pdo->prepare(
                "SELECT c.name FROM sys.columns c
                 JOIN sys.tables t ON c.object_id = t.object_id
                 WHERE t.name = ? AND SCHEMA_NAME(t.schema_id) = 'dbo' ORDER BY c.column_id",
            );
            $metadata->execute([$table]);
        }
        $columns = $metadata->fetchAll(PDO::FETCH_COLUMN);

        $selected = array_values(array_intersect($allowed, $columns));
        if (! in_array($key, $selected, true)) {
            throw new RuntimeException('Arkan source ID column is unavailable.');
        }

        $identifiers = implode(', ', array_map(
            static fn (string $column): string => '['.$column.']',
            $selected,
        ));
        $size = $limit + 1;
        // Table and column identifiers can only come from the closed allowlist above.
        if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
            $cursor = max(0, (int) $afterId);
            $statement = $pdo->query("SELECT TOP {$size} {$identifiers} FROM [dbo].[{$table}] WHERE [{$key}] > {$cursor} ORDER BY [{$key}]");
            if ($statement === false) {
                throw new RuntimeException('Arkan source page query failed.');
            }
        } else {
            $statement = $pdo->prepare("SELECT TOP {$size} {$identifiers} FROM [dbo].[{$table}] WHERE [{$key}] > ? ORDER BY [{$key}]");
            $statement->bindValue(1, $afterId, PDO::PARAM_INT);
            $statement->execute();
        }
        $records = $statement->fetchAll(PDO::FETCH_ASSOC);
        $nextCursor = count($records) > $limit
            ? (int) $records[$limit - 1][$key]
            : null;

        return [
            'rows' => array_slice($records, 0, $limit),
            'next_cursor' => $nextCursor,
        ];
    }

    public function stockSnapshot(array $connection): array
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch.');
        }
        $rows = $pdo->query('SELECT TOP 10001 ItemID, StoreID, BranchID, CurrentStock, StockDate FROM dbo.wh_ItemStockOnHand ORDER BY ItemID, StoreID, BranchID, StockDate')->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 10000) {
            throw new RuntimeException('Stock snapshot exceeds safe limit.');
        }

        return $rows;
    }

    public function sourceCounts(array $connection): array
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch.');
        }
        $counts = [];
        foreach (array_merge(ArkanSourceCatalog::tables(), ['wh_ItemStockOnHand']) as $table) {
            $counts[$table] = (int) $pdo->query("SELECT COUNT_BIG(*) FROM [dbo].[{$table}]")->fetchColumn();
        }

        return $counts;
    }

    public function customerSnapshot(array $connection): array
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }
        $columns = ArkanSourceCatalog::allowedColumns('wh_Customers');
        $actual = $pdo->query("SELECT name FROM sys.columns WHERE object_id=OBJECT_ID('dbo.wh_Customers')")->fetchAll(PDO::FETCH_COLUMN);
        $columns = array_values(array_intersect($columns, $actual));
        if (! in_array('ID', $columns, true)) {
            throw new RuntimeException('Missing customer key');
        }
        $fields = implode(',', array_map(fn ($c) => '['.$c.']', $columns));
        $rows = $pdo->query("SELECT TOP 20001 {$fields} FROM dbo.wh_Customers ORDER BY ID")->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 20000) {
            throw new RuntimeException('Customer snapshot exceeds cap');
        }

        return $rows;
    }

    public function liveChanges(array $connection, string $table, string $since): array
    {
        $allowed = ArkanSourceCatalog::allowedColumns($table);
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }
        $m = $pdo->prepare('SELECT name FROM sys.columns WHERE object_id=OBJECT_ID(?)');
        $m->execute(['dbo.'.$table]);
        $columns = array_values(array_intersect($allowed, $m->fetchAll(PDO::FETCH_COLUMN)));
        $key = match ($table) {
            'wh_TransHeader' => 'HeaderId','wh_TransDetails' => 'DetailId','gl_EntryHeader','gl_TempEntryHeader' => 'HeaderID','gl_EntryDetails','wh_PrTransDtls' => 'DetailId','gl_TempEntryDetails' => 'DetailID',default => 'ID'
        };
        if (! in_array($key, $columns, true)) {
            throw new RuntimeException('Missing key');
        }
        $dates = array_values(array_intersect(['InsertDateTime', 'UpdateDateTime'], $columns));
        if (! $dates) {
            throw new RuntimeException('No change timestamp');
        }
        $fields = implode(',', array_map(fn ($c) => '['.$c.']', $columns));
        if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
            $sinceTs = CarbonImmutable::parse($since)->format('Y-m-d H:i:s');
            $where = implode(' OR ', array_map(fn ($c) => "[{$c}] >= '{$sinceTs}'", $dates));
            $s = $pdo->query("SELECT TOP 10001 {$fields} FROM dbo.[{$table}] WHERE {$where} ORDER BY [{$key}]");
            if ($s === false) {
                throw new RuntimeException('Arkan source changes query failed.');
            }
        } else {
            $where = implode(' OR ', array_map(fn ($c) => '['.$c.'] >= ?', $dates));
            $s = $pdo->prepare("SELECT TOP 10001 {$fields} FROM dbo.[{$table}] WHERE {$where} ORDER BY [{$key}]");
            $s->execute(array_fill(0, count($dates), $since));
        }
        $rows = $s->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 10000) {
            throw new RuntimeException('Change window exceeds cap');
        }

        return ['key' => $key, 'rows' => $rows];
    }

    public function sourceClock(array $connection): string
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }

        return (string) $pdo->query("SELECT CONVERT(char(8),GETDATE(),112)+REPLACE(CONVERT(char(8),GETDATE(),108),':','')")->fetchColumn();
    }

    /** Stream allowlisted source fields using a read-only query and bounded batches. */
    public function tableCount(array $connection, string $table): int
    {
        ArkanSourceCatalog::allowedColumns($table);
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }

        return (int) $pdo->query("SELECT COUNT_BIG(*) FROM dbo.[{$table}]")->fetchColumn();
    }

    public function streamSnapshot(array $connection, string $table, callable $consume, int $afterId = 0): int
    {
        $allowed = ArkanSourceCatalog::allowedColumns($table);
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }
        $key = match ($table) {
            'wh_TransHeader' => 'HeaderId','wh_TransDetails' => 'DetailId','gl_EntryHeader','gl_TempEntryHeader' => 'HeaderID','gl_EntryDetails','wh_PrTransDtls' => 'DetailId','gl_TempEntryDetails' => 'DetailID','wh_PrTransTypes' => 'PrTypeId',default => 'ID'
        };
        if (preg_match('/^[A-Za-z0-9_]+$/D', $table) !== 1) {
            throw new RuntimeException('Invalid Arkan source table identifier.');
        }
        if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
            $m = $pdo->query("SELECT name FROM sys.columns WHERE object_id=OBJECT_ID('dbo.{$table}')");
            if ($m === false) {
                throw new RuntimeException('Missing snapshot metadata: '.$table);
            }
        } else {
            $m = $pdo->prepare('SELECT name FROM sys.columns WHERE object_id=OBJECT_ID(?)');
            $m->execute(['dbo.'.$table]);
        }
        $columns = array_values(array_intersect($allowed, $m->fetchAll(PDO::FETCH_COLUMN)));
        if (! in_array($key, $columns, true)) {
            throw new RuntimeException('Missing snapshot identity: '.$table);
        }
        $fields = implode(',', array_map(fn ($c) => '['.$c.']', $columns));
        if ($afterId > 0) {
            if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
                $cursor = (int) $afterId;
                $statement = $pdo->query("SELECT {$fields} FROM dbo.[{$table}] WHERE [{$key}] > {$cursor} ORDER BY [{$key}]");
                if ($statement === false) {
                    throw new RuntimeException('Arkan snapshot query failed: '.$table);
                }
            } else {
                $statement = $pdo->prepare("SELECT {$fields} FROM dbo.[{$table}] WHERE [{$key}] > ? ORDER BY [{$key}]");
                $statement->bindValue(1, $afterId, PDO::PARAM_INT);
                $statement->execute();
            }
        } else {
            $statement = $pdo->query("SELECT {$fields} FROM dbo.[{$table}] ORDER BY [{$key}]");
        }
        $batch = [];
        $total = 0;
        $stopped = false;
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $batch[] = $row;
            $total++;
            if (count($batch) >= 500) {
                if ($consume($batch, $key) === false) {
                    $stopped = true;
                    $batch = [];
                    break;
                }
                $batch = [];
            }
        }
        if (! $stopped && $batch !== []) {
            $consume($batch, $key);
        }

        return $total;
    }

    /** Canonical current-stock view, not the historical opening snapshot. */
    public function currentStockSnapshot(array $connection): array
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }
        $rows = $pdo->query('SELECT TOP 50001 ItemID, stocK AS CurrentStock, StoreId, IsCarTrans, StoreCode FROM dbo.wh_vw_ItemStock2Now')->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 50000) {
            throw new RuntimeException('Current stock exceeds safe snapshot limit');
        }

        return $rows;
    }

    /**
     * Read-only metadata & permission audit for SQL Server connectivity Readiness checks.
     *
     * @param  list<string>  $requiredTables
     * @param  list<string>  $stockViewColumns
     * @return array{permissions:array<string,bool|null>,tables:array{available:list<string>,missing:list<string>},stock_view:array{exists:bool,columns:list<string>,missing_columns:list<string>}}
     */
    public function inspectReadiness(
        array $connection,
        array $requiredTables,
        string $stockViewName,
        array $stockViewColumns,
    ): array {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }

        $viewDef = (int) $pdo->query("SELECT COALESCE(HAS_PERMS_BY_NAME(DB_NAME(), 'DATABASE', 'VIEW DEFINITION'), 0)")->fetchColumn() === 1;
        $isWriter = (int) $pdo->query("SELECT CASE WHEN IS_ROLEMEMBER('db_owner') = 1 OR IS_ROLEMEMBER('db_datawriter') = 1 OR IS_SRVROLEMEMBER('sysadmin') = 1 THEN 1 ELSE 0 END")->fetchColumn() === 1;

        $existingTables = $pdo->query("SELECT name FROM sys.tables WHERE SCHEMA_NAME(schema_id) = 'dbo'")->fetchAll(PDO::FETCH_COLUMN);
        $existingSet = array_flip(array_map('strval', $existingTables));
        $available = [];
        $missing = [];
        foreach ($requiredTables as $table) {
            if (isset($existingSet[$table])) {
                $available[] = $table;
            } else {
                $missing[] = $table;
            }
        }

        if (preg_match('/^[A-Za-z0-9_]+$/D', $stockViewName) !== 1) {
            throw new RuntimeException('Invalid Arkan stock view identifier.');
        }
        if ($this->lastEffectiveDriver === self::STRATEGY_ODBC_GNUTLS) {
            $viewStmt = $pdo->query("SELECT c.name FROM sys.columns c JOIN sys.views v ON v.object_id = c.object_id WHERE SCHEMA_NAME(v.schema_id) = 'dbo' AND v.name = '{$stockViewName}' ORDER BY c.column_id");
            if ($viewStmt === false) {
                throw new RuntimeException('Arkan stock view metadata query failed.');
            }
        } else {
            $viewStmt = $pdo->prepare("SELECT c.name FROM sys.columns c JOIN sys.views v ON v.object_id = c.object_id WHERE SCHEMA_NAME(v.schema_id) = 'dbo' AND v.name = ? ORDER BY c.column_id");
            $viewStmt->execute([$stockViewName]);
        }
        $viewCols = array_values(array_map('strval', $viewStmt->fetchAll(PDO::FETCH_COLUMN)));
        $missingCols = array_values(array_diff($stockViewColumns, $viewCols));

        return [
            'permissions' => [
                'select_catalog' => true,
                'view_definition' => $viewDef,
                'read_only_recommended' => ! $isWriter,
            ],
            'tables' => [
                'available' => $available,
                'missing' => $missing,
            ],
            'stock_view' => [
                'exists' => $viewCols !== [],
                'columns' => $viewCols,
                'missing_columns' => $missingCols,
            ],
        ];
    }

    protected function connect(array $connection): PDO
    {
        $host = trim((string) ($connection['host'] ?? ''));
        $database = trim((string) ($connection['database'] ?? ''));
        $port = (int) ($connection['port'] ?? 1433);

        if (preg_match('/^[a-zA-Z0-9._\\\\-]{1,160}$/D', $host) !== 1
            || preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $database) !== 1
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid Arkan SQL connection settings.');
        }

        $fingerprint = hash('sha256', implode('|', [
            $host,
            (string) $port,
            $database,
            (string) (bool) ($connection['trust_server_certificate'] ?? false),
        ]));
        $sapiBucket = PHP_SAPI === 'cli' ? 'cli' : 'web';
        $cacheKey = 'arkan.driver.strategy.'.$sapiBucket.'.'.$fingerprint;
        $cachedStrategy = Cache::get($cacheKey);
        $inventory = ArkanOdbcDriverInventory::detect();

        $canSqlsrv = (bool) ($inventory['php_pdo_sqlsrv'] ?? false);
        $canOdbcGnutls = ArkanLegacyTlsOdbcConfig::isCapable();

        if ($cachedStrategy === self::STRATEGY_ODBC_GNUTLS && $canOdbcGnutls) {
            try {
                return $this->connectOdbcGnutls($connection, $cacheKey, $fingerprint);
            } catch (Throwable $e) {
                $classified = ArkanConnectionFailureClassifier::classify($e)['category'];
                if ($classified !== ArkanConnectionFailureClassifier::AUTHENTICATION) {
                    Cache::forget($cacheKey);
                }
                throw $e;
            }
        }

        if ($canSqlsrv && ($inventory['supported_ms_odbc'] ?? true)) {
            try {
                $pdo = $this->connectSqlsrv($connection, $host, $port, $database);
                $this->lastEffectiveDriver = self::STRATEGY_SQLSRV;
                $this->lastUsedLegacyTls = false;
                Cache::put($cacheKey, self::STRATEGY_SQLSRV, now()->addHours(12));

                return $pdo;
            } catch (Throwable $e) {
                $classified = ArkanConnectionFailureClassifier::classify($e)['category'];
                // Never treat SQL Server error 18456 authentication rejection as a TLS failure,
                // and never retry authentication across drivers after an auth rejection.
                if ($classified === ArkanConnectionFailureClassifier::AUTHENTICATION) {
                    throw $e;
                }
                Cache::forget($cacheKey);
                if ($canOdbcGnutls && in_array($classified, [
                    ArkanConnectionFailureClassifier::TLS,
                    ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING,
                ], true)) {
                    return $this->connectOdbcGnutls($connection, $cacheKey, $fingerprint);
                }
                throw $e;
            }
        }

        if ($canOdbcGnutls) {
            return $this->connectOdbcGnutls($connection, $cacheKey, $fingerprint);
        }

        if (! $canSqlsrv) {
            throw new RuntimeException('PHP pdo_sqlsrv and PDO_ODBC/FreeTDS drivers are unavailable.');
        }

        return $this->connectSqlsrv($connection, $host, $port, $database);
    }

    private function connectSqlsrv(array $connection, string $host, int $port, string $database): PDO
    {
        $trustCert = (bool) ($connection['trust_server_certificate'] ?? false);
        $trustFlag = $trustCert ? 'yes' : 'no';
        $dsn = "sqlsrv:Server={$host},{$port};Database={$database};Encrypt=yes;TrustServerCertificate={$trustFlag};LoginTimeout=5";

        $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
        if (defined('PDO::SQLSRV_ATTR_QUERY_TIMEOUT')) {
            $options[PDO::SQLSRV_ATTR_QUERY_TIMEOUT] = 8;
        }
        if (defined('PDO::SQLSRV_ATTR_ENCODING') && defined('PDO::SQLSRV_ENCODING_UTF8')) {
            $options[PDO::SQLSRV_ATTR_ENCODING] = PDO::SQLSRV_ENCODING_UTF8;
        }

        return new PDO(
            $dsn,
            (string) ($connection['username'] ?? ''),
            (string) ($connection['password'] ?? ''),
            $options,
        );
    }

    private function connectOdbcGnutls(array $connection, string $cacheKey, string $fingerprint): PDO
    {
        $scope = (app()->environment('local') ? 'local-' : 'prod-').substr($fingerprint, 0, 12);
        $pdo = (new ArkanLegacyTlsOdbcConfig)->connect($connection, $scope);
        $this->lastEffectiveDriver = self::STRATEGY_ODBC_GNUTLS;
        $this->lastUsedLegacyTls = true;
        Cache::put($cacheKey, self::STRATEGY_ODBC_GNUTLS, now()->addHours(12));

        return $pdo;
    }
}
