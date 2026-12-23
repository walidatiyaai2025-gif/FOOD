<?php

namespace App\Services\Arkan;

/**
 * Detects the actual Microsoft ODBC driver availability for the running SAPI
 * (#4454 W01). FreeTDS is reported for information only: pdo_sqlsrv cannot use
 * it and no automatic driver fallback is performed.
 */
final class ArkanOdbcDriverInventory
{
    public const SUPPORTED_MS_VERSIONS = [17, 18];

    /** @return list<string> */
    public static function parseOdbcinstIni(string $ini): array
    {
        $drivers = [];
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $ini)) as $line) {
            $line = trim($line);
            if (preg_match('/^\[([^\]]+)\]$/', $line, $m) === 1) {
                $name = trim($m[1]);
                if ($name !== '' && strcasecmp($name, 'ODBC') !== 0) {
                    $drivers[] = $name;
                }
            }
        }

        return array_values(array_unique($drivers));
    }

    /**
     * @param  list<string>  $drivers
     * @param  list<string>  $loadedExtensions
     * @return array{sapi:string,php_sqlsrv:bool,php_pdo_sqlsrv:bool,ms_odbc_drivers:list<string>,ms_odbc_versions:list<int>,supported_ms_odbc:bool,freetds_present:bool,other_drivers:list<string>,usable_for_pdo_sqlsrv:bool,blocker:string|null}
     */
    public static function evaluate(array $drivers, array $loadedExtensions, string $sapi): array
    {
        $extensions = array_map('strtolower', $loadedExtensions);
        $msDrivers = [];
        $versions = [];
        $freetds = false;
        $other = [];

        foreach ($drivers as $driver) {
            if (preg_match('/^ODBC Driver (\d+) for SQL Server$/i', $driver, $m) === 1) {
                $msDrivers[] = $driver;
                $versions[] = (int) $m[1];
            } elseif (str_contains(strtolower($driver), 'freetds')) {
                $freetds = true;
            } else {
                $other[] = $driver;
            }
        }

        $versions = array_values(array_unique($versions));
        rsort($versions);
        $supported = array_intersect($versions, self::SUPPORTED_MS_VERSIONS) !== [];
        $sqlsrv = in_array('sqlsrv', $extensions, true);
        $pdoSqlsrv = in_array('pdo_sqlsrv', $extensions, true);

        $blocker = match (true) {
            ! $pdoSqlsrv => ArkanConnectionFailureClassifier::PHP_DRIVER_MISSING,
            ! $supported => ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING,
            default => null,
        };

        return [
            'sapi' => $sapi,
            'php_sqlsrv' => $sqlsrv,
            'php_pdo_sqlsrv' => $pdoSqlsrv,
            'ms_odbc_drivers' => array_values($msDrivers),
            'ms_odbc_versions' => $versions,
            'supported_ms_odbc' => $supported,
            'freetds_present' => $freetds,
            'other_drivers' => array_values($other),
            'usable_for_pdo_sqlsrv' => $blocker === null,
            'blocker' => $blocker,
        ];
    }

    /**
     * Reads the system/user driver registries visible to this PHP process.
     *
     * @return array{sapi:string,php_sqlsrv:bool,php_pdo_sqlsrv:bool,ms_odbc_drivers:list<string>,ms_odbc_versions:list<int>,supported_ms_odbc:bool,freetds_present:bool,other_drivers:list<string>,usable_for_pdo_sqlsrv:bool,blocker:string|null}
     */
    public static function detect(): array
    {
        $sysIni = getenv('ODBCSYSINI');
        $paths = [
            '/etc/odbcinst.ini',
            '/usr/local/etc/odbcinst.ini',
            '/opt/homebrew/etc/odbcinst.ini',
        ];
        if (is_string($sysIni) && $sysIni !== '') {
            array_unshift($paths, rtrim($sysIni, '/').'/odbcinst.ini');
        }

        $drivers = [];
        foreach ($paths as $path) {
            if (@is_readable($path)) {
                $drivers = array_merge($drivers, self::parseOdbcinstIni((string) @file_get_contents($path)));
            }
        }

        return self::evaluate(array_values(array_unique($drivers)), get_loaded_extensions(), PHP_SAPI);
    }
}
