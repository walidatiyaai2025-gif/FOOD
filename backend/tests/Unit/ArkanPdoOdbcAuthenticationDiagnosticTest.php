<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanConnectionFailureClassifier;
use PHPUnit\Framework\TestCase;

final class ArkanPdoOdbcAuthenticationDiagnosticTest extends TestCase
{
    public function test_freetds_login_rejection_with_tls_in_login_name_is_authentication(): void
    {
        $result = ArkanConnectionFailureClassifier::classify("SQLSTATE[42000] SQLConnect: 18456 [unixODBC][FreeTDS][SQL Server]Login failed for user '__tls_probe__'.");

        $this->assertSame('42000', $result['sqlstate']);
        $this->assertSame(ArkanConnectionFailureClassifier::AUTHENTICATION, $result['category']);
        $this->assertSame('auth', $result['layer']);
        $this->assertFalse($result['retryable']);
        $this->assertStringNotContainsString('__tls_probe__', $result['detail']);
    }

    public function test_transport_failure_is_not_authenticated_even_if_message_contains_18456(): void
    {
        $result = ArkanConnectionFailureClassifier::classify('SQLSTATE[08001]: SSL Provider: unsupported protocol; trace 18456');

        $this->assertSame(ArkanConnectionFailureClassifier::TLS, $result['category']);
        $this->assertFalse($result['retryable']);
    }

    public function test_invalid_explicit_sqlstate_is_not_returned_in_diagnostics(): void
    {
        $result = ArkanConnectionFailureClassifier::classify('SQLSTATE[08001]: SSL Provider: unsupported protocol', 'not-a-sqlstate');

        $this->assertSame('08001', $result['sqlstate']);
    }
}
