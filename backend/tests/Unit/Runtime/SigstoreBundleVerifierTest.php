<?php

namespace Tests\Unit\Runtime;

use App\Support\Runtime\SigstoreBundleVerifier;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Builds a local CA + Fulcio-like leaf to exercise every verification branch offline. */
final class SigstoreBundleVerifierTest extends TestCase
{
    private const DIGEST = 'aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11';

    /** @var list<string> */
    private array $configs = [];

    protected function tearDown(): void
    {
        foreach ($this->configs as $config) {
            @unlink($config);
        }
        $this->configs = [];
    }

    private static function opensslErrors(): string
    {
        $errors = [];
        while (($error = openssl_error_string()) !== false) {
            $errors[] = $error;
        }

        return implode('; ', $errors);
    }

    /**
     * PHP's openssl_pkey_new() rejects any key request whose private_key_bits resolves below
     * its minimum length, for every key type including EC. A custom 'config' without
     * default_bits resolves it to 0, so the fixture must set default_bits and pass an
     * explicit private_key_bits. Stale RAND/default-config errors are drained first so a
     * genuine failure reports its own OpenSSL error.
     *
     * @return array{0:string,1:string,2:OpenSSLAsymmetricKey}
     */
    private function material(string $identity, string $issuer = SigstoreBundleVerifier::GITHUB_ISSUER): array
    {
        $config = (string) tempnam(sys_get_temp_dir(), 'cnf');
        $this->configs[] = $config;
        $written = file_put_contents($config, "[req]\ndistinguished_name=dn\ndefault_md=sha256\ndefault_bits=2048\nprompt=no\n[dn]\nCN=foodex-test\n"
            ."[ca_ext]\nbasicConstraints=critical,CA:true\nkeyUsage=critical,keyCertSign,cRLSign\n"
            ."[leaf_ext]\nbasicConstraints=critical,CA:false\nkeyUsage=critical,digitalSignature\n"
            ."subjectAltName=URI:{$identity}\n1.3.6.1.4.1.57264.1.1=ASN1:UTF8String:{$issuer}\n");
        $this->assertNotFalse($written, 'fixture OpenSSL config must be writable');

        $options = ['config' => $config, 'digest_alg' => 'sha256'];
        $keyOptions = $options + ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048];

        self::opensslErrors();
        $rootKey = openssl_pkey_new($keyOptions);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $rootKey, 'root key: '.self::opensslErrors());
        self::opensslErrors();
        $rootCsr = openssl_csr_new(['commonName' => 'foodex-test-root'], $rootKey, $options);
        $this->assertNotFalse($rootCsr, 'root CSR: '.self::opensslErrors());
        $root = openssl_csr_sign($rootCsr, null, $rootKey, 1, $options + ['x509_extensions' => 'ca_ext']);
        $this->assertNotFalse($root, 'root certificate: '.self::opensslErrors());

        self::opensslErrors();
        $leafKey = openssl_pkey_new($keyOptions);
        $this->assertInstanceOf(OpenSSLAsymmetricKey::class, $leafKey, 'leaf key: '.self::opensslErrors());
        $leafCsr = openssl_csr_new(['commonName' => 'sigstore-intermediate-test'], $leafKey, $options);
        $this->assertNotFalse($leafCsr, 'leaf CSR: '.self::opensslErrors());
        $leaf = openssl_csr_sign($leafCsr, $root, $rootKey, 1, $options + ['x509_extensions' => 'leaf_ext'], random_int(1, PHP_INT_MAX));
        $this->assertNotFalse($leaf, 'leaf certificate: '.self::opensslErrors());

        $this->assertTrue(openssl_x509_export($root, $rootPem), 'root export: '.self::opensslErrors());
        $this->assertTrue(openssl_x509_export($leaf, $leafPem), 'leaf export: '.self::opensslErrors());
        $this->assertIsString($rootPem);
        $this->assertIsString($leafPem);

        // Validate the fixture is what the verifier expects before exercising it.
        $this->assertSame(1, openssl_x509_verify($leafPem, $rootPem), 'leaf must chain to its root');
        $parsed = openssl_x509_parse($leafPem);
        $this->assertIsArray($parsed);
        $this->assertStringContainsString('URI:'.$identity, (string) ($parsed['extensions']['subjectAltName'] ?? ''));
        $this->assertStringContainsString($issuer, (string) ($parsed['extensions']['1.3.6.1.4.1.57264.1.1'] ?? ''));

        return [$rootPem, $leafPem, $leafKey];
    }

    private static function der(string $pem): string
    {
        return (string) preg_replace('/-----[^-]+-----|\s/', '', $pem);
    }

    private function bundle(string $leafPem, OpenSSLAsymmetricKey $leafKey, string $digest, ?string $payloadOverride = null): string
    {
        $payload = (string) json_encode(['_type' => 'https://<scrubbed-url-domain>/Statement/v1', 'predicateType' => 'https://<scrubbed-url-domain>/provenance/v1',
            'subject' => [['name' => 'runtime.lock.json', 'digest' => ['sha256' => $digest]]]]);
        $type = 'application/vnd.in-toto+json';
        $this->assertTrue(openssl_sign(sprintf('DSSEv1 %d %s %d %s', strlen($type), $type, strlen($payload), $payload), $sig, $leafKey, OPENSSL_ALGO_SHA256));

        return (string) json_encode(['verificationMaterial' => ['certificate' => ['rawBytes' => self::der($leafPem)], 'tlogEntries' => [['integratedTime' => time()]]],
            'dsseEnvelope' => ['payload' => base64_encode($payloadOverride ?? $payload), 'payloadType' => $type, 'signatures' => [['sig' => base64_encode((string) $sig)]]]]);
    }

    private function root(string $rootPem): string
    {
        return (string) json_encode(['certificateAuthorities' => [['certChain' => ['certificates' => [['rawBytes' => self::der($rootPem)]]], 'validFor' => ['start' => '2000-01-01T00:00:00Z']]]]);
    }

    public function test_genuine_release_factory_provenance_verifies(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $result = SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
        $this->assertSame(SigstoreBundleVerifier::FOODEX_SIGNER, $result['identity']);
        $this->assertSame(self::DIGEST, $result['digest']);
    }

    public function test_digest_mismatch_is_rejected(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $this->expectExceptionMessage('not a subject');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), str_repeat('b', 64));
    }

    public function test_other_workflow_identity_is_rejected(): void
    {
        [$root, $leaf, $key] = $this->material('https://<scrubbed-url-domain>/attacker/FOOD/.github/workflows/release-factory.yml@refs/heads/main');
        $this->expectExceptionMessage('signer identity');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
    }

    public function test_non_github_issuer_is_rejected(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER, 'https://<scrubbed-url-domain>');
        $this->expectExceptionMessage('OIDC issuer');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
    }

    public function test_untrusted_root_is_rejected(): void
    {
        [, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        [$otherRoot] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $this->expectExceptionMessage('trusted root');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($otherRoot))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
    }

    public function test_tampered_payload_fails_signature(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $forged = (string) json_encode(['predicateType' => 'https://<scrubbed-url-domain>/provenance/v1', 'subject' => [['digest' => ['sha256' => str_repeat('c', 64)]]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DSSE signature');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST, $forged), str_repeat('c', 64));
    }
}
