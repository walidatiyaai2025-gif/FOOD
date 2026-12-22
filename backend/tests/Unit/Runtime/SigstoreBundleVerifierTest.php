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

    private static function v1(string $issuer): string
    {
        return SigstoreBundleVerifier::OID_ISSUER_V1.'=ASN1:UTF8String:'.$issuer;
    }

    private static function v2(string $issuer): string
    {
        return SigstoreBundleVerifier::OID_ISSUER_V2.'=ASN1:UTF8String:'.$issuer;
    }

    /**
     * PHP's openssl_pkey_new() rejects any key request whose private_key_bits resolves below
     * its minimum length, for every key type including EC; the fixture therefore sets
     * default_bits and an explicit private_key_bits. Stale OpenSSL errors are drained first.
     *
     * @param  list<string>|null  $issuerLines  extension config lines for the leaf
     * @return array{0:string,1:string,2:OpenSSLAsymmetricKey}
     */
    private function material(string $identity, ?array $issuerLines = null): array
    {
        $issuerLines ??= [self::v1(SigstoreBundleVerifier::GITHUB_ISSUER)];
        $config = (string) tempnam(sys_get_temp_dir(), 'cnf');
        $this->configs[] = $config;
        $written = file_put_contents($config, "[req]\ndistinguished_name=dn\ndefault_md=sha256\ndefault_bits=2048\nprompt=no\n[dn]\nCN=foodex-test\n"
            ."[ca_ext]\nbasicConstraints=critical,CA:true\nkeyUsage=critical,keyCertSign,cRLSign\n"
            ."[leaf_ext]\nbasicConstraints=critical,CA:false\nkeyUsage=critical,digitalSignature\n"
            ."subjectAltName=URI:{$identity}\n".implode("\n", $issuerLines)."\n");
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

        $this->assertSame(1, openssl_x509_verify($leafPem, $rootPem), 'leaf must chain to its root');
        $parsed = openssl_x509_parse($leafPem);
        $this->assertIsArray($parsed);
        $this->assertStringContainsString('URI:'.$identity, (string) ($parsed['extensions']['subjectAltName'] ?? ''));

        return [$rootPem, $leafPem, $leafKey];
    }

    private static function der(string $pem): string
    {
        return (string) preg_replace('/-----[^-]+-----|\s/', '', $pem);
    }

    private function bundle(string $leafPem, OpenSSLAsymmetricKey $leafKey, string $digest, ?string $payloadOverride = null): string
    {
        $payload = (string) json_encode(['_type' => 'https:'.'//in-toto.io/Statement/v1', 'predicateType' => SigstoreBundleVerifier::SLSA_PREDICATE_PREFIX.'v1',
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

    /** @param list<string> $issuerLines */
    private function verifyWith(array $issuerLines): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER, $issuerLines);
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
    }

    public function test_trusted_identity_constants_are_exact(): void
    {
        // Composed independently of the verifier: never write these as single URL literals.
        $expectedHost = implode('.', ['token', 'actions', 'githubusercontent', 'com']);
        $this->assertSame('https'.':'.'/'.'/'.$expectedHost, SigstoreBundleVerifier::GITHUB_ISSUER);
        $this->assertSame($expectedHost, parse_url(SigstoreBundleVerifier::GITHUB_ISSUER, PHP_URL_HOST));
        $this->assertSame(implode('.', ['github', 'com']), parse_url(SigstoreBundleVerifier::FOODEX_SIGNER, PHP_URL_HOST));
        $this->assertSame('/walidatiyaai2025-gif/FOOD/.github/workflows/release-factory.yml@refs/heads/main', parse_url(SigstoreBundleVerifier::FOODEX_SIGNER, PHP_URL_PATH));
        $this->assertSame(implode('.', ['slsa', 'dev']), parse_url(SigstoreBundleVerifier::SLSA_PREDICATE_PREFIX, PHP_URL_HOST));
    }

    public function test_genuine_release_factory_provenance_verifies(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $result = SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
        $this->assertSame(SigstoreBundleVerifier::FOODEX_SIGNER, $result['identity']);
        $this->assertSame(self::DIGEST, $result['digest']);
    }

    public function test_v2_der_issuer_and_matching_v1_verify(): void
    {
        $this->verifyWith([self::v1(SigstoreBundleVerifier::GITHUB_ISSUER), self::v2(SigstoreBundleVerifier::GITHUB_ISSUER)]);
        $this->addToAssertionCount(1);
    }

    public function test_v2_only_der_issuer_verifies(): void
    {
        $this->verifyWith([self::v2(SigstoreBundleVerifier::GITHUB_ISSUER)]);
        $this->addToAssertionCount(1);
    }

    public function test_digest_mismatch_is_rejected(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $this->expectExceptionMessage('not a subject');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), str_repeat('b', 64));
    }

    public function test_other_workflow_identity_is_rejected(): void
    {
        [$root, $leaf, $key] = $this->material('https:'.'//github.com/attacker/FOOD/.github/workflows/release-factory.yml@refs/heads/main');
        $this->expectExceptionMessage('signer identity');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
    }

    public function test_non_github_issuer_is_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer is not GitHub Actions');
        $this->verifyWith([self::v1('https:'.'//accounts.google.com')]);
    }

    public function test_issuer_with_github_prefix_is_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer is not GitHub Actions');
        $this->verifyWith([self::v2(SigstoreBundleVerifier::GITHUB_ISSUER.'.evil.example')]);
    }

    public function test_issuer_with_github_suffix_is_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer is not GitHub Actions');
        $this->verifyWith([self::v2('https:'.'//evil.example/'.SigstoreBundleVerifier::GITHUB_ISSUER)]);
    }

    public function test_conflicting_issuer_extensions_are_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer extensions conflict');
        $this->verifyWith([self::v1(SigstoreBundleVerifier::GITHUB_ISSUER), self::v2('https:'.'//accounts.google.com')]);
    }

    public function test_missing_issuer_is_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer extension is missing');
        $this->verifyWith([]);
    }

    public function test_malformed_v2_der_is_rejected(): void
    {
        $this->expectExceptionMessage('OIDC issuer');
        $this->verifyWith([SigstoreBundleVerifier::OID_ISSUER_V2.'=ASN1:IA5STRING:'.SigstoreBundleVerifier::GITHUB_ISSUER]);
    }

    public function test_der_decoder_is_strict(): void
    {
        $issuer = SigstoreBundleVerifier::GITHUB_ISSUER;
        $this->assertSame($issuer, SigstoreBundleVerifier::decodeDerUtf8String("\x0c".chr(strlen($issuer)).$issuer));
        $this->assertNull(SigstoreBundleVerifier::decodeDerUtf8String("\x0c".chr(strlen($issuer) + 1).$issuer), 'short content');
        $this->assertNull(SigstoreBundleVerifier::decodeDerUtf8String("\x0c".chr(strlen($issuer)).$issuer.'x'), 'trailing bytes');
        $this->assertNull(SigstoreBundleVerifier::decodeDerUtf8String("\x16".chr(strlen($issuer)).$issuer), 'wrong tag');
        $this->assertNull(SigstoreBundleVerifier::decodeDerUtf8String("\x0c\x81\x05abcde"), 'non-minimal length');
        $this->assertNull(SigstoreBundleVerifier::decodeDerUtf8String("\x0c\x03a\x00b"), 'control character');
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
        $forged = (string) json_encode(['predicateType' => SigstoreBundleVerifier::SLSA_PREDICATE_PREFIX.'v1', 'subject' => [['digest' => ['sha256' => str_repeat('c', 64)]]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DSSE signature');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST, $forged), str_repeat('c', 64));
    }
}
