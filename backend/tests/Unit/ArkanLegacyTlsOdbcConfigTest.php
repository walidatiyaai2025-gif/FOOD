<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanLegacyTlsOdbcConfig;
use App\Services\Arkan\ArkanOdbcDriverInventory;
use PHPUnit\Framework\TestCase;

final class ArkanLegacyTlsOdbcConfigTest extends TestCase
{
    public function test_builds_isolated_gnutls_policy_with_tls10_and_low_verification_profile(): void
    {
        $base = "[overrides]\ndefault-priority-string = NORMAL\nmin-verification-profile = medium\n";
        $policy = ArkanLegacyTlsOdbcConfig::buildGnuTlsPolicyContent($base);

        self::assertStringContainsString('enabled-version = TLS1.0', $policy);
        self::assertStringContainsString('min-verification-profile = low', $policy);
        self::assertStringNotContainsString('min-verification-profile = medium', $policy);
    }

    public function test_builds_credential_free_freetds_and_odbc_configs_and_rejects_injection(): void
    {
        $payloads = ArkanLegacyTlsOdbcConfig::buildConfigPayloads([
            'host' => 'arkancloud.com',
            'port' => 1433,
            'database' => 'Foodex',
            'username' => 'secret_user',
            'password' => 'secret_pass',
        ], '/usr/lib64/libtdsodbc.so');

        self::assertStringContainsString('[arkan_gnutls]', $payloads['freetds']);
        self::assertStringContainsString('encryption = require', $payloads['freetds']);
        self::assertStringContainsString('enable tls v1 = yes', $payloads['freetds']);
        self::assertStringContainsString('[ArkanGnuTLS]', $payloads['odbc']);
        self::assertStringContainsString('Driver = /usr/lib64/libtdsodbc.so', $payloads['odbc']);
        self::assertStringNotContainsString('secret_user', $payloads['freetds'].$payloads['odbc']);
        self::assertStringNotContainsString('secret_pass', $payloads['freetds'].$payloads['odbc']);

        $this->expectException(\RuntimeException::class);
        ArkanLegacyTlsOdbcConfig::buildConfigPayloads([
            'host' => "arkancloud.com\n[evil]",
            'port' => 1433,
            'database' => 'Foodex',
        ], '/usr/lib64/libtdsodbc.so');
    }

    public function test_inventory_recognizes_pdo_odbc_and_freetds_capability(): void
    {
        $eval = ArkanOdbcDriverInventory::evaluate(['FreeTDS'], ['pdo_odbc'], 'fpm-fcgi');
        self::assertTrue($eval['freetds_present']);
        self::assertTrue($eval['usable_for_pdo_odbc_gnutls']);
        self::assertNull($eval['blocker']);
    }
}
