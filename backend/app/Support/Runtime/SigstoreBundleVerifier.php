<?php

namespace App\Support\Runtime;

use RuntimeException;

/**
 * Offline verifier for GitHub Sigstore keyless build-provenance bundles
 * (actions/attest-build-provenance). Checks, in order:
 *  - DSSE envelope signature by the leaf certificate key (PAE, ECDSA/RSA SHA-256)
 *  - leaf certificate chains to a CA in the Sigstore trusted root, valid at the
 *    transparency-log integrated time
 *  - OIDC issuer extension = GitHub Actions; SAN = exact signer workflow identity
 *  - in-toto statement is SLSA provenance and a subject digest equals the artifact
 */
final class SigstoreBundleVerifier
{
    public const GITHUB_ISSUER = 'https://<scrubbed-url-domain>';

    public const FOODEX_SIGNER = 'https://<scrubbed-url-domain>/walidatiyaai2025-gif/FOOD/.github/workflows/release-factory.yml@refs/heads/main';

    /** @param list<array<string,mixed>> $authorities */
    public function __construct(private readonly array $authorities, private readonly string $expectedIdentity) {}

    public static function fromTrustedRootJsonl(string $jsonl, string $identity = self::FOODEX_SIGNER): self
    {
        $authorities = [];
        foreach (preg_split('/\R/', trim($jsonl)) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $root = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            foreach ((array) ($root['certificateAuthorities'] ?? []) as $ca) {
                $authorities[] = $ca;
            }
        }
        if ($authorities === []) {
            throw new RuntimeException('Sigstore trusted root contains no certificate authorities.');
        }

        return new self($authorities, $identity);
    }

    /** @return array{identity:string,integrated_time:int,digest:string} */
    public function verify(string $bundleJson, string $artifactSha256): array
    {
        $bundle = json_decode($bundleJson, true, 512, JSON_THROW_ON_ERROR);
        $material = (array) ($bundle['verificationMaterial'] ?? []);
        $raw = $material['certificate']['rawBytes'] ?? ($material['x509CertificateChain']['certificates'][0]['rawBytes'] ?? null);
        if (! is_string($raw) || ($leaf = self::pem($raw)) === null) {
            throw new RuntimeException('Provenance bundle has no signing certificate.');
        }
        $envelope = (array) ($bundle['dsseEnvelope'] ?? []);
        $payload = base64_decode((string) ($envelope['payload'] ?? ''), true);
        $type = (string) ($envelope['payloadType'] ?? '');
        $signature = base64_decode((string) ($envelope['signatures'][0]['sig'] ?? ''), true);
        if ($payload === false || $payload === '' || $signature === false || $type !== 'application/vnd.in-toto+json') {
            throw new RuntimeException('Provenance bundle has no valid DSSE envelope.');
        }
        $pae = sprintf('DSSEv1 %d %s %d %s', strlen($type), $type, strlen($payload), $payload);
        $key = openssl_pkey_get_public($leaf);
        if ($key === false || openssl_verify($pae, $signature, $key, OPENSSL_ALGO_SHA256) !== 1) {
            throw new RuntimeException('Provenance DSSE signature verification failed.');
        }

        $cert = openssl_x509_parse($leaf);
        if (! is_array($cert)) {
            throw new RuntimeException('Signing certificate is unreadable.');
        }
        $extensions = (array) ($cert['extensions'] ?? []);
        $sans = array_map('trim', explode(',', (string) ($extensions['subjectAltName'] ?? '')));
        if (! in_array('URI:'.$this->expectedIdentity, $sans, true)) {
            throw new RuntimeException('Provenance signer identity is not the trusted FOODEX Release Factory workflow.');
        }
        $issuer = (string) ($extensions['1.3.6.1.4.1.57264.1.8'] ?? '').(string) ($extensions['1.3.6.1.4.1.57264.1.1'] ?? '');
        if (! str_contains($issuer, self::GITHUB_ISSUER)) {
            throw new RuntimeException('Provenance OIDC issuer is not GitHub Actions.');
        }
        $time = (int) ($material['tlogEntries'][0]['integratedTime'] ?? 0);
        if ($time <= 0 || $time < (int) $cert['validFrom_time_t'] || $time > (int) $cert['validTo_time_t']) {
            throw new RuntimeException('Signing certificate was not valid at the transparency-log time.');
        }
        if (! $this->chainsToTrustedRoot($leaf, $time)) {
            throw new RuntimeException('Signing certificate does not chain to the Sigstore trusted root.');
        }

        $statement = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (! str_starts_with((string) ($statement['predicateType'] ?? ''), 'https://<scrubbed-url-domain>/provenance/')) {
            throw new RuntimeException('Provenance predicate is not SLSA build provenance.');
        }
        $want = strtolower($artifactSha256);
        foreach ((array) ($statement['subject'] ?? []) as $subject) {
            if (hash_equals($want, strtolower((string) ($subject['digest']['sha256'] ?? '')))) {
                return ['identity' => $this->expectedIdentity, 'integrated_time' => $time, 'digest' => $want];
            }
        }

        throw new RuntimeException('Artifact digest is not a subject of the provenance statement.');
    }

    private function chainsToTrustedRoot(string $leaf, int $time): bool
    {
        foreach ($this->authorities as $ca) {
            $start = strtotime((string) ($ca['validFor']['start'] ?? '')) ?: 0;
            $end = isset($ca['validFor']['end']) ? (strtotime((string) $ca['validFor']['end']) ?: PHP_INT_MAX) : PHP_INT_MAX;
            if ($time < $start || $time > $end) {
                continue;
            }
            $chain = [];
            foreach ((array) ($ca['certChain']['certificates'] ?? []) as $c) {
                $pem = self::pem((string) ($c['rawBytes'] ?? ''));
                if ($pem !== null) {
                    $chain[] = $pem;
                }
            }
            if ($chain === []) {
                continue;
            }
            $ok = openssl_x509_verify($leaf, $chain[0]) === 1;
            for ($i = 0; $ok && $i < count($chain) - 1; $i++) {
                $ok = openssl_x509_verify($chain[$i], $chain[$i + 1]) === 1;
            }
            if ($ok && openssl_x509_verify($chain[count($chain) - 1], $chain[count($chain) - 1]) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function pem(string $base64Der): ?string
    {
        $der = base64_decode($base64Der, true);
        if ($der === false || $der === '') {
            return null;
        }

        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
    }
}
