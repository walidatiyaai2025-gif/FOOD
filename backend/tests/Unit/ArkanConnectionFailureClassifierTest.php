<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanConnectionFailureClassifier;
use App\Services\Arkan\ArkanSecretRedactor;
use PHPUnit\Framework\TestCase;

class ArkanConnectionFailureClassifierTest extends TestCase
{
    public function test_missing_microsoft_odbc_is_classified_as_driver_and_never_as_authentication(): void
    {
        $result = ArkanConnectionFailureClassifier::classify(
            'SQLSTATE[IMSSP]: This extension requires the Microsoft ODBC Driver for SQL Server to communicate with SQL Server.',
        );

        $this->assertSame(ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING, $result['category']);
        $this->assertSame('IMSSP', $result['sqlstate']);
        $this->assertSame('driver', $result['layer']);
        $this->assertFalse($result['retryable']);
        $this->assertStringContainsString('لا تغيّر كلمة المرور', $result['remediation_ar']);
        $this->assertStringContainsString('Do not change the password', $result['remediation_en']);
    }

    public function test_each_failure_layer_is_distinguished(): void
    {
        $cases = [
            'could not find driver' => ArkanConnectionFailureClassifier::PHP_DRIVER_MISSING,
            'SQLSTATE[08001]: [Microsoft][ODBC Driver 18 for SQL Server]TCP Provider: Error code 0x2749' => ArkanConnectionFailureClassifier::TCP,
            'SQLSTATE[08001]: TCP Provider: No such host is known.' => ArkanConnectionFailureClassifier::DNS,
            'SQLSTATE[08001]: SSL Provider: The certificate chain was issued by an authority that is not trusted.' => ArkanConnectionFailureClassifier::TLS,
            "SQLSTATE[28000]: Login failed for user 'reader'." => ArkanConnectionFailureClassifier::AUTHENTICATION,
            'SQLSTATE[42000]: The SELECT permission was denied on the object wh_Customers.' => ArkanConnectionFailureClassifier::PERMISSION,
            "SQLSTATE[42S02]: Invalid object name 'dbo.wh_vw_ItemStock2Now'." => ArkanConnectionFailureClassifier::SCHEMA,
            'SQLSTATE[HYT00]: Login timeout expired' => ArkanConnectionFailureClassifier::TIMEOUT,
            'Invalid Arkan SQL connection settings.' => ArkanConnectionFailureClassifier::CONFIGURATION,
            'something unexpected' => ArkanConnectionFailureClassifier::UNKNOWN,
        ];

        foreach ($cases as $message => $expected) {
            $this->assertSame($expected, ArkanConnectionFailureClassifier::classify($message)['category'], $message);
        }
    }

    public function test_odbc_18_tls_failures_are_not_driver_or_network_failures(): void
    {
        foreach (['SSL Provider: unsupported protocol', 'SSL Provider: peer did not return a certificate'] as $message) {
            $result = ArkanConnectionFailureClassifier::classify('SQLSTATE[08001]: [Microsoft][ODBC Driver 18 for SQL Server]'.$message);

            $this->assertSame('08001', $result['sqlstate']);
            $this->assertSame(ArkanConnectionFailureClassifier::TLS, $result['category']);
            $this->assertSame('tls', $result['layer']);
            $this->assertFalse($result['retryable']);
        }
    }

    public function test_every_category_has_arabic_and_english_remediation(): void
    {
        $this->assertContains(ArkanConnectionFailureClassifier::ODBC_DRIVER_MISSING, ArkanConnectionFailureClassifier::categories());
        $this->assertContains(ArkanConnectionFailureClassifier::DRIVER_QUERY_COMPATIBILITY, ArkanConnectionFailureClassifier::categories());
        $this->assertCount(12, ArkanConnectionFailureClassifier::categories());
    }

    public function test_detail_is_redacted(): void
    {
        $result = ArkanConnectionFailureClassifier::classify(
            "SQLSTATE[28000]: Login failed for user 'reader'. Server=10.1.2.3,1433;PWD=S3cr3t!;",
            null,
            ['S3cr3t!'],
        );

        $this->assertStringNotContainsString('S3cr3t!', $result['detail']);
        $this->assertStringNotContainsString('10.1.2.3', $result['detail']);
        $this->assertStringContainsString(ArkanSecretRedactor::MASK, $result['detail']);
    }

    public function test_redactor_masks_secret_keys_recursively(): void
    {
        $out = ArkanSecretRedactor::redactArray([
            'host' => 'db.example.com',
            'password' => 'hunter22',
            'nested' => ['api_token' => 'abc', 'note' => 'Bearer abc.def.ghi'],
            'empty_password' => '',
        ]);

        $this->assertSame(ArkanSecretRedactor::MASK, $out['password']);
        $this->assertIsArray($out['nested']);
        $this->assertSame(ArkanSecretRedactor::MASK, $out['nested']['api_token']);
        $this->assertIsString($out['nested']['note']);
        $this->assertStringNotContainsString('abc.def.ghi', $out['nested']['note']);
        $this->assertSame('', $out['empty_password']);
    }
}
