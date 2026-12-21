<?php

namespace Tests\Unit\Runtime;

use App\Support\Runtime\SigstoreBundleVerifier;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/** Builds a local CA + Fulcio-like leaf to exercise every verification branch offline. */
final class SigstoreBundleVerifierTest extends TestCase
{
    private const DIGEST = 'aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11aa11';

    private function material(string $identity, string $issuer = SigstoreBundleVerifier::GITHUB_ISSUER): array
    {
        $cnf = tempnam(sys_get_temp_dir(), 'cnf');
        file_put_contents($cnf, "[req]\ndistinguished_name=dn\n[dn]\n[ca_ext]\nbasicConstraints=critical,CA:true\n"
            ."[leaf_ext]\nsubjectAltName=URI:{$identity}\n1.3.6.1.4.1.57264.1.1=ASN1:UTF8String:{$issuer}\n");
        $ec = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'config' => $cnf];
        $rootKey = openssl_pkey_new($ec);
        $root = openssl_csr_sign(openssl_csr_new(['commonName' => 'test-root'], $rootKey, ['config' => $cnf]), null, $rootKey, 1,
            ['config' => $cnf, 'x509_extensions' => 'ca_ext', 'digest_alg' => 'sha256']);
        $leafKey = openssl_pkey_new($ec);
        $leaf = openssl_csr_sign(openssl_csr_new(['commonName' => 'sigstore'], $leafKey, ['config' => $cnf]), $root, $rootKey, 1,
            ['config' => $cnf, 'x509_extensions' => 'leaf_ext', 'digest_alg' => 'sha256']);
        openssl_x509_export($root, $rootPem);
        openssl_x509_export($leaf, $leafPem);

        return [$rootPem, $leafPem, $leafKey];
    }

    private static function der(string $pem): string
    {
        return preg_replace('/-----[^-]+-----|\s/', '', $pem);
    }

    private function bundle(string $leafPem, $leafKey, string $digest, ?string $payloadOverride = null): string
    {
        $payload = json_encode(['_type' => 'https://<scrubbed-url-domain>/Statement/v1', 'predicateType' => 'https://<scrubbed-url-domain>/provenance/v1',
            'subject' => [['name' => 'runtime.lock.json', 'digest' => ['sha256' => $digest]]]]);
        $type = 'application/vnd.in-toto+json';
        openssl_sign(sprintf('DSSEv1 %d %s %d %s', strlen($type), $type, strlen($payload), $payload), $sig, $leafKey, OPENSSL_ALGO_SHA256);

        return json_encode(['verificationMaterial' => ['certificate' => ['rawBytes' => self::der($leafPem)], 'tlogEntries' => [['integratedTime' => time()]]],
            'dsseEnvelope' => ['payload' => base64_encode($payloadOverride ?? $payload), 'payloadType' => $type, 'signatures' => [['sig' => base64_encode($sig)]]]]);
    }

    private function root(string $rootPem): string
    {
        return json_encode(['certificateAuthorities' => [['certChain' => ['certificates' => [['rawBytes' => self::der($rootPem)]]], 'validFor' => ['start' => '2000-01-01T00:00:00Z']]]]);
    }

    public function test_genuine_release_factory_provenance_verifies(): void
    {
        [$root, $leaf, $key] = $this->material(SigstoreBundleVerifier::FOODEX_SIGNER);
        $result = SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST), self::DIGEST);
        $this->assertSame(SigstoreBundleVerifier::FOODEX_SIGNER, $result['identity']);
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
        $forged = json_encode(['predicateType' => 'https://<scrubbed-url-domain>/provenance/v1', 'subject' => [['digest' => ['sha256' => str_repeat('c', 64)]]]]);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DSSE signature');
        SigstoreBundleVerifier::fromTrustedRootJsonl($this->root($root))->verify($this->bundle($leaf, $key, self::DIGEST, $forged), str_repeat('c', 64));
    }
}
