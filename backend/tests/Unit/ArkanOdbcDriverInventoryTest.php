<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanOdbcDriverInventory;
use PHPUnit\Framework\TestCase;

class ArkanOdbcDriverInventoryTest extends TestCase
{
    public function test_parses_odbcinst_sections(): void
    {
        $ini = "[ODBC]\r\nTrace=No\n\n[ODBC Driver 18 for SQL Server]\nDriver=/opt/microsoft/msodbcsql18/lib64/libmsodbcsql-18.so\n\n[FreeTDS]\nDriver=/usr/lib/libtdsodbc.so\n";

        $this->assertSame(['ODBC Driver 18 for SQL Server', 'FreeTDS'], ArkanOdbcDriverInventory::parseOdbcinstIni($ini));
    }

    public function test_production_evidence_php_drivers_present_but_ms_odbc_missing_is_blocked(): void
    {
        $result = ArkanOdbcDriverInventory::evaluate(['FreeTDS'], ['Core', 'sqlsrv', 'pdo_sqlsrv'], 'fpm-fcgi');

        $this->assertTrue($result['php_sqlsrv']);
        $this->assertTrue($result['php_pdo_sqlsrv']);
        $this->assertFalse($result['supported_ms_odbc']);
        $this->assertTrue($result['freetds_present']);
        // FreeTDS is informational only: no insecure automatic fallback.
        $this->assertFalse($result['usable_for_pdo_sqlsrv']);
        $this->assertSame(ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING, $result['blocker']);
    }

    public function test_odbc_17_and_18_are_supported(): void
    {
        foreach ([17, 18] as $version) {
            $result = ArkanOdbcDriverInventory::evaluate(["ODBC Driver {$version} for SQL Server"], ['pdo_sqlsrv', 'sqlsrv'], 'cli');

            $this->assertTrue($result['usable_for_pdo_sqlsrv']);
            $this->assertSame([$version], $result['ms_odbc_versions']);
            $this->assertNull($result['blocker']);
        }
    }

    public function test_missing_pdo_extension_is_reported_before_odbc(): void
    {
        $result = ArkanOdbcDriverInventory::evaluate(['ODBC Driver 18 for SQL Server'], ['sqlsrv'], 'cli');

        $this->assertSame(ArkanConnectionFailureClassifier::PHP_DRIVER_MISSING, $result['blocker']);
    }

    public function test_cli_and_web_sapi_are_reported_independently(): void
    {
        $web = ArkanOdbcDriverInventory::evaluate([], ['pdo_sqlsrv'], 'fpm-fcgi');
        $cli = ArkanOdbcDriverInventory::evaluate(['ODBC Driver 18 for SQL Server'], ['pdo_sqlsrv'], 'cli');

        $this->assertSame('fpm-fcgi', $web['sapi']);
        $this->assertFalse($web['usable_for_pdo_sqlsrv']);
        $this->assertTrue($cli['usable_for_pdo_sqlsrv']);
    }
}
