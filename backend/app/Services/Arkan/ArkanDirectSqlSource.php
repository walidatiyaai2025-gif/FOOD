<?php

namespace App\Services\Arkan;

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

    private ?ArkanSafeReadQueryExecutor $executor = null;

    public function __construct(
        ?ArkanSafeReadQueryExecutor $executor = null,
    ) {
        $this->executor = $executor ?? new ArkanSafeReadQueryExecutor;
    }

    private function executor(): ArkanSafeReadQueryExecutor
    {
        return $this->executor ??= new ArkanSafeReadQueryExecutor;
    }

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
        $probe = $this->executor()->probeQueryCapability($pdo, (string) $this->lastEffectiveDriver);

        return [
            'healthy' => (bool) ($probe['healthy'] ?? false),
            'database' => (string) ($probe['database'] ?? ''),
            'mode' => 'direct_sql',
            'effective_driver' => $this->lastEffectiveDriver,
            'legacy_tls' => $this->lastUsedLegacyTls,
            'query_capability_verified' => (bool) ($probe['query_capability_verified'] ?? false),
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
        $strategy = (string) $this->lastEffectiveDriver;
        // The schema preview is limited to 80 columns for display. Do not use it
        // to select import columns: wide Arkan tables may have price/package fields
        // after that limit. Query metadata on the same read-only connection instead.
        $columns = $this->executor()->fetchTableColumns($pdo, $strategy, $table);

        $selected = array_values(array_intersect($allowed, $columns));
        if (! in_array($key, $selected, true)) {
            throw new RuntimeException('Arkan source ID column is unavailable.');
        }

        $statement = $this->executor()->executeBoundedSelect($pdo, $strategy, $table, $selected, $key, $afterId, $limit + 1);
        try {
            $records = $statement->fetchAll(PDO::FETCH_ASSOC);
        } finally {
            $statement->closeCursor();
            unset($statement);
        }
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
        $strategy = (string) $this->lastEffectiveDriver;
        $columnTypes = $this->executor()->fetchTableColumnTypes($pdo, $strategy, $table);
        $columns = array_values(array_intersect($allowed, array_keys($columnTypes)));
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
        $rows = $this->executor()->fetchLiveChanges($pdo, $strategy, $table, $columns, $dates, $key, $since, 10001, $columnTypes);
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
        $strategy = (string) $this->lastEffectiveDriver;
        $columns = array_values(array_intersect($allowed, $this->executor()->fetchTableColumns($pdo, $strategy, $table)));
        if (! in_array($key, $columns, true)) {
            throw new RuntimeException('Missing snapshot identity: '.$table);
        }
        $statement = $this->executor()->executeSnapshotQuery($pdo, $strategy, $table, $columns, $key, $afterId);
        $batch = [];
        $total = 0;
        $stopped = false;
        try {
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
        } finally {
            $statement->closeCursor();
            unset($statement);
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
        $dbStmt = $pdo->query('SELECT DB_NAME()');
        $dbName = $dbStmt !== false ? (string) $dbStmt->fetchColumn() : '';
        if ($dbStmt !== false) {
            $dbStmt->closeCursor();
            unset($dbStmt);
        }
        if (strcasecmp($dbName, 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }

        // Resolve IsCarTrans from authoritative wh_Cars / wh_Stores membership rather than raw view flag.
        $sql = 'SELECT TOP 50001 v.ItemID, v.stocK AS CurrentStock, v.StoreId, '
            .'CASE '
            .'WHEN EXISTS (SELECT 1 FROM dbo.wh_Cars c WHERE c.ID = v.StoreId) '
            .'AND NOT EXISTS (SELECT 1 FROM dbo.wh_Stores w WHERE w.ID = v.StoreId) THEN 1 '
            .'WHEN EXISTS (SELECT 1 FROM dbo.wh_Stores w WHERE w.ID = v.StoreId) '
            .'AND NOT EXISTS (SELECT 1 FROM dbo.wh_Cars c WHERE c.ID = v.StoreId) THEN 0 '
            .'ELSE -1 END AS IsCarTrans, '
            .'v.StoreCode FROM dbo.wh_vw_ItemStock2Now v';

        $stmt = $pdo->query($sql);
        if ($stmt === false) {
            throw new RuntimeException('Current stock snapshot query failed');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        unset($stmt);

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

        $viewCols = $this->executor()->fetchViewColumns($pdo, (string) $this->lastEffectiveDriver, $stockViewName);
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

    /**
     * Fetch a single allowlisted record by integer key for authoritative Arabic Unicode recovery.
     *
     * @param  list<string>  $columns
     * @return array<string,mixed>|null
     */
    public function fetchRecordById(array $connection, string $table, int $id, array $columns, string $key = 'ID'): ?array
    {
        $pdo = $this->connect($connection);
        if (strcasecmp((string) $pdo->query('SELECT DB_NAME()')->fetchColumn(), 'Foodex') !== 0) {
            throw new RuntimeException('Source identity mismatch');
        }

        return $this->executor()->fetchRecordById($pdo, (string) $this->lastEffectiveDriver, $table, $key, $id, $columns);
    }

    private function connectOdbcGnutls(array $connection, string $cacheKey, string $fingerprint): PDO
    {
        $circuitKey = 'arkan.driver.circuit.'.(PHP_SAPI === 'cli' ? 'cli' : 'web').'.'.$fingerprint.'.'.self::STRATEGY_ODBC_GNUTLS;
        if ((int) Cache::get($circuitKey, 0) >= 3) {
            Cache::forget($cacheKey);
            throw new RuntimeException('Arkan FreeTDS driver circuit breaker open after repeated query-compatibility failures.');
        }

        $scope = (app()->environment('local') ? 'local-' : 'prod-').substr($fingerprint, 0, 12);
        $pdo = (new ArkanLegacyTlsOdbcConfig)->connect($connection, $scope);
        try {
            $this->executor()->probeQueryCapability($pdo, self::STRATEGY_ODBC_GNUTLS);
        } catch (Throwable $e) {
            Cache::forget($cacheKey);
            Cache::put($circuitKey, (int) Cache::get($circuitKey, 0) + 1, now()->addMinutes(5));
            throw $e;
        }

        Cache::forget($circuitKey);
        $this->lastEffectiveDriver = self::STRATEGY_ODBC_GNUTLS;
        $this->lastUsedLegacyTls = true;
        Cache::put($cacheKey, self::STRATEGY_ODBC_GNUTLS, now()->addHours(12));

        return $pdo;
    }
}
