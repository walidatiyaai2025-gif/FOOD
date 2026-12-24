<?php

namespace App\Services\Arkan;

use Illuminate\Support\Facades\Cache;
use PDO;
use RuntimeException;

/**
 * Generates private, atomic, credential-free FreeTDS/unixODBC/GnuTLS configuration
 * files for legacy SQL Server TLS 1.0 endpoints (scoped strictly to Arkan).
 */
final class ArkanLegacyTlsOdbcConfig
{
    public const DSN_NAME = 'ArkanGnuTLS';

    public const SERVER_NAME = 'arkan_gnutls';

    public const DRIVER_PATHS = [
        '/usr/lib64/libtdsodbc.so',
        '/usr/lib/x86_64-linux-gnu/odbc/libtdsodbc.so',
        '/usr/lib/libtdsodbc.so',
        '/usr/local/lib/libtdsodbc.so',
    ];

    public const SYSTEM_GNUTLS_POLICY = '/etc/crypto-policies/back-ends/gnutls.config';

    public static function detectFreeTdsDriverPath(): ?string
    {
        foreach (self::DRIVER_PATHS as $path) {
            if (@is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    public static function isCapable(): bool
    {
        return extension_loaded('pdo_odbc')
            && in_array('odbc', PDO::getAvailableDrivers(), true)
            && self::detectFreeTdsDriverPath() !== null;
    }

    /**
     * Build the isolated GnuTLS crypto policy content with TLS 1.0 enabled
     * and min-verification-profile = low, scoped only to this file.
     */
    public static function buildGnuTlsPolicyContent(?string $basePolicyContent = null): string
    {
        $base = $basePolicyContent !== null && trim($basePolicyContent) !== ''
            ? str_replace(["\r\n", "\r"], "\n", $basePolicyContent)
            : "[overrides]\ndefault-priority-string = NORMAL\n";

        $lines = explode("\n", $base);
        $hasEnabledTls10 = false;
        $hasMinProfile = false;
        $out = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^min-verification-profile\s*=/i', $trimmed) === 1) {
                $out[] = 'min-verification-profile = low';
                $hasMinProfile = true;

                continue;
            }
            if (preg_match('/^enabled-version\s*=\s*TLS1\.0\b/i', $trimmed) === 1) {
                $hasEnabledTls10 = true;
            }
            $out[] = $line;
        }

        if (! $hasEnabledTls10) {
            $out[] = 'enabled-version = TLS1.0';
        }
        if (! $hasMinProfile) {
            $out[] = 'min-verification-profile = low';
        }

        return implode("\n", $out)."\n";
    }

    /**
     * Build credential-free FreeTDS & unixODBC INI contents with strict injection prevention.
     *
     * @param  array<string,mixed>  $connection
     * @return array{freetds:string,odbc:string,gnutls:string,driver_path:string}
     */
    public static function buildConfigPayloads(array $connection, ?string $driverPath = null, ?string $basePolicy = null): array
    {
        $host = trim((string) ($connection['host'] ?? ''));
        $database = trim((string) ($connection['database'] ?? ''));
        $port = (int) ($connection['port'] ?? 1433);

        if (preg_match('/^[A-Za-z0-9._-]{1,160}$/D', $host) !== 1
            || preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $database) !== 1
            || $port < 1 || $port > 65535) {
            throw new RuntimeException('Invalid Arkan SQL Server host, database or port for ODBC configuration.');
        }

        $resolvedDriver = $driverPath ?? self::detectFreeTdsDriverPath();
        if ($resolvedDriver === null || preg_match('/^[A-Za-z0-9_.\/-]{1,255}$/D', $resolvedDriver) !== 1) {
            throw new RuntimeException('FreeTDS ODBC driver library (libtdsodbc.so) is unavailable.');
        }

        $freetds = implode("\n", [
            '['.self::SERVER_NAME.']',
            "host = {$host}",
            "port = {$port}",
            'tds version = 7.4',
            'client charset = UTF-8',
            'encryption = require',
            'enable tls v1 = yes',
            'connect timeout = 10',
            'timeout = 10',
            '',
        ]);

        $odbc = implode("\n", [
            '['.self::DSN_NAME.']',
            "Driver = {$resolvedDriver}",
            'Servername = '.self::SERVER_NAME,
            "Database = {$database}",
            'ClientCharset = UTF-8',
            '',
        ]);

        $gnutls = self::buildGnuTlsPolicyContent($basePolicy);

        return [
            'freetds' => $freetds,
            'odbc' => $odbc,
            'gnutls' => $gnutls,
            'driver_path' => $resolvedDriver,
        ];
    }

    /**
     * Atomically write private configuration files outside the public web root.
     *
     * @param  array<string,mixed>  $connection
     * @return array{dir:string,freetds_conf:string,odbc_ini:string,gnutls_file:string,driver_path:string}
     */
    public function materialize(array $connection, ?string $baseDir = null, string $scope = 'default', ?string $driverPath = null): array
    {
        $safeScope = preg_replace('/[^A-Za-z0-9_-]/', '', $scope) ?: 'default';
        $dir = $baseDir ?? storage_path('app/private/arkan-odbc/'.$safeScope);
        $basePolicy = @is_readable(self::SYSTEM_GNUTLS_POLICY)
            ? (string) @file_get_contents(self::SYSTEM_GNUTLS_POLICY)
            : null;
        $payloads = self::buildConfigPayloads($connection, $driverPath, $basePolicy);

        $paths = [
            'dir' => $dir,
            'freetds_conf' => $dir.'/freetds.conf',
            'odbc_ini' => $dir.'/odbc.ini',
            'gnutls_file' => $dir.'/gnutls-arkan.config',
            'driver_path' => $payloads['driver_path'],
        ];

        $write = function () use ($dir, $paths, $payloads): void {
            if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
                throw new RuntimeException('Unable to create private Arkan ODBC directory.');
            }
            @chmod($dir, 0700);

            $this->atomicWrite($paths['freetds_conf'], $payloads['freetds']);
            $this->atomicWrite($paths['odbc_ini'], $payloads['odbc']);
            $this->atomicWrite($paths['gnutls_file'], $payloads['gnutls']);
        };

        if (function_exists('app') && app()->bound('cache')) {
            Cache::lock('arkan.odbc.config.write', 15)->block(5, $write);
        } else {
            $write();
        }

        return $paths;
    }

    /**
     * Establish an environment-isolated PDO_ODBC connection with FreeTDS/GnuTLS.
     * Never writes credentials to DSN files or shell arguments.
     *
     * @param  array<string,mixed>  $connection
     */
    public function connect(array $connection, string $scope = 'default'): PDO
    {
        if (! self::isCapable()) {
            throw new RuntimeException('PDO_ODBC with FreeTDS (libtdsodbc.so) is not available on this host.');
        }

        $paths = $this->materialize($connection, null, $scope);

        putenv('GNUTLS_SYSTEM_PRIORITY_FILE='.$paths['gnutls_file']);
        putenv('FREETDSCONF='.$paths['freetds_conf']);
        putenv('ODBCINI='.$paths['odbc_ini']);
        $_ENV['GNUTLS_SYSTEM_PRIORITY_FILE'] = $paths['gnutls_file'];
        $_ENV['FREETDSCONF'] = $paths['freetds_conf'];
        $_ENV['ODBCINI'] = $paths['odbc_ini'];

        return new PDO(
            'odbc:'.self::DSN_NAME,
            (string) ($connection['username'] ?? ''),
            (string) ($connection['password'] ?? ''),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_TIMEOUT => 10,
            ],
        );
    }

    /**
     * Execute a bounded read-only SQL query in a fresh PHP subprocess with GnuTLS
     * environment variables established BEFORE libgnutls initializes.
     * Credentials are passed solely via stdin JSON (never in CLI arguments or logs).
     *
     * @param  array<string,mixed>  $connection
     * @param  list<scalar|null>  $params
     * @return list<array<string,mixed>>
     */
    public function queryViaSubprocess(array $connection, string $sql, array $params = [], string $scope = 'default'): array
    {
        if (! self::isCapable()) {
            throw new RuntimeException('PDO_ODBC with FreeTDS (libtdsodbc.so) is not available on this host.');
        }
        if (! function_exists('proc_open')) {
            throw new RuntimeException('proc_open is disabled on this host.');
        }

        $paths = $this->materialize($connection, null, $scope);
        $script = <<<'PHP'
$input = json_decode(stream_get_contents(STDIN), true);
if (!is_array($input)) { fwrite(STDERR, "Invalid stdin payload"); exit(2); }
try {
    $pdo = new PDO('odbc:' . $input['dsn'], (string)$input['u'], (string)$input['p'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $stmt = $pdo->prepare((string)$input['sql']);
    $stmt->execute((array)$input['params']);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    echo json_encode(['ok' => true, 'rows' => $rows], JSON_THROW_ON_ERROR);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'code' => (string)$e->getCode()]);
    exit(1);
}
PHP;
        $env = [
            'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
            'GNUTLS_SYSTEM_PRIORITY_FILE' => $paths['gnutls_file'],
            'FREETDSCONF' => $paths['freetds_conf'],
            'ODBCINI' => $paths['odbc_ini'],
        ];
        $proc = @proc_open(
            [PHP_BINARY, '-r', $script],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        if (! is_resource($proc)) {
            throw new RuntimeException('Unable to start isolated Arkan ODBC subprocess.');
        }

        fwrite($pipes[0], json_encode([
            'dsn' => self::DSN_NAME,
            'u' => (string) ($connection['username'] ?? ''),
            'p' => (string) ($connection['password'] ?? ''),
            'sql' => $sql,
            'params' => $params,
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        $decoded = json_decode($stdout, true);
        if ($exit !== 0 || ! is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            $msg = is_array($decoded) ? (string) ($decoded['error'] ?? 'ODBC subprocess query failed') : ($stderr ?: 'ODBC subprocess failed');
            throw new RuntimeException($msg);
        }

        return is_array($decoded['rows'] ?? null) ? $decoded['rows'] : [];
    }

    private function atomicWrite(string $target, string $content): void
    {
        $tmp = $target.'.tmp.'.bin2hex(random_bytes(6));
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            throw new RuntimeException('Failed to write private Arkan ODBC configuration file.');
        }
        @chmod($tmp, 0600);
        if (! @rename($tmp, $target)) {
            @unlink($tmp);
            throw new RuntimeException('Failed to atomically replace private Arkan ODBC configuration file.');
        }
        @chmod($target, 0600);
    }
}
