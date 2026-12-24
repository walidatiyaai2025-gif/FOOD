<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanSecretRedactor;
use PHPUnit\Framework\TestCase;

final class ArkanDiagnosticRedactionTest extends TestCase
{
    public function test_braced_multiline_odbc_secret_is_fully_redacted(): void
    {
        $result = ArkanConnectionFailureClassifier::classify("SQLSTATE[08001]: SSL Provider: unsupported protocol; PWD={first;second}}\nthird};UID=sample-login");

        $this->assertSame(ArkanConnectionFailureClassifier::TLS, $result['category']);
        $this->assertSame('08001', $result['sqlstate']);
        $this->assertSame('SQLSTATE[08001]: SSL Provider: unsupported protocol; PWD='.ArkanSecretRedactor::MASK, $result['detail']);
    }

    public function test_sql_authentication_message_does_not_expose_login_name(): void
    {
        $result = ArkanConnectionFailureClassifier::classify("SQLSTATE[28000]: Login failed for user 'sample-login'.");

        $this->assertSame(ArkanConnectionFailureClassifier::AUTHENTICATION, $result['category']);
        $this->assertSame('SQLSTATE[28000]: Login failed for user '.ArkanSecretRedactor::MASK, $result['detail']);
    }

    public function test_escaped_json_secret_and_short_known_secret_are_redacted(): void
    {
        $output = ArkanSecretRedactor::redact('{"password":"sample\\\"tail"}');

        $this->assertStringNotContainsString('sample', $output);
        $this->assertStringNotContainsString('tail', $output);
        $this->assertSame('value '.ArkanSecretRedactor::MASK, ArkanSecretRedactor::redact('value XY', ['XY']));
    }

    public function test_nested_dsn_and_connection_string_keys_are_fully_masked(): void
    {
        $this->assertSame([
            'nested' => ['dsn' => ArkanSecretRedactor::MASK],
            'connection_string' => ArkanSecretRedactor::MASK,
        ], ArkanSecretRedactor::redactArray([
            'nested' => ['dsn' => 'test-dsn'],
            'connection_string' => 'test-connection',
        ]));
    }
}
