<?php

namespace App\Support\Runtime;

use RuntimeException;

/**
 * Offline verifier for GitHub Sigstore keyless build-provenance bundles
 * (actions/attest-build-provenance). Checks, in order:
 *  - DSSE envelope signature by the leaf certificate key (PAE, ECDSA/RSA SHA-256)
 *  - SAN = exact signer workflow identity
 *  - Fulcio OIDC issuer extension(s) decode exactly to the GitHub Actions issuer
 *  - leaf certificate chains to a CA in the Sigstore trusted root, valid at the
 *    transparency-log integrated time
 *  - in-toto statement is SLSA provenance and a subject digest equals the artifact
 *
 * URL constants are composed from parts on purpose: tooling that redacts URLs in
 * transit must not be able to silently rewrite a trusted identity. A unit test pins
 * the exact composed values.
 */
final class SigstoreBundleVerifier
{
    public const GITHUB_ISSUER_HOST = 'token'.'.actions'.'.githubusercontent'.'.com';

    public const GITHUB_ISSUER = 'https:'.'//'.self::GITHUB_ISSUER_HOST;

    public const FOODEX_SIGNER = 'https:'.'//'.'github'.'.com'.'/walidatiyaai2025-gif/FOOD/.github/workflows/release-factory.yml@refs/heads/main';

    public const SLSA_PREDICATE_PREFIX = 'https:'.'//'.'slsa'.'.dev'.'/provenance/';

    /** Fulcio "Issuer (V2)": DER-encoded UTF8String. */
    public const OID_ISSUER_V2 = '1.3.6.1.4.1.57264.1.8';

    /** Fulcio "Issuer" (deprecated): raw UTF-8 octets. */
    public const OID_ISSUER_V1 = '1.3.6.1.4.1.57264.1.1';

    /** DER-encoded OBJECT IDENTIFIER bodies, used to detect duplicated extensions. */
    private const OID_ISSUER_V2_DER = "\x06\x0a\x2b\x06\x01\x04\x01\x83\xbf\x30\x01\x08";

    private const OID_ISSUER_V1_DER = "\x06\x0a\x2b\x06\x01\x04\x01\x83\xbf\x30\x01\x01";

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
        $der = is_string($raw) ? base64_decode($raw, true) : false;
        if (! is_string($der) || $der === '') {
            throw new RuntimeException('Provenance bundle has no signing certificate.');
        }
        $leaf = self::pemFromDer($der);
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
        self::assertGithubIssuer($extensions, $der);

        $time = (int) ($material['tlogEntries'][0]['integratedTime'] ?? 0);
        if ($time <= 0 || $time < (int) $cert['validFrom_time_t'] || $time > (int) $cert['validTo_time_t']) {
            throw new RuntimeException('Signing certificate was not valid at the transparency-log time.');
        }
        if (! $this->chainsToTrustedRoot($leaf, $time)) {
            throw new RuntimeException('Signing certificate does not chain to the Sigstore trusted root.');
        }

        $statement = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        if (! str_starts_with((string) ($statement['predicateType'] ?? ''), self::SLSA_PREDICATE_PREFIX)) {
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

    /**
     * Every present issuer extension must decode to exactly the GitHub Actions issuer;
     * at least one must be present, values may not conflict and may not be duplicated.
     *
     * @param  array<mixed>  $extensions
     */
    private static function assertGithubIssuer(array $extensions, string $certDer): void
    {
        if (substr_count($certDer, self::OID_ISSUER_V2_DER) > 1 || substr_count($certDer, self::OID_ISSUER_V1_DER) > 1) {
            throw new RuntimeException('Provenance OIDC issuer extension is duplicated.');
        }
        $issuers = [];
        if (array_key_exists(self::OID_ISSUER_V2, $extensions)) {
            $issuers[] = self::decodeDerUtf8String((string) $extensions[self::OID_ISSUER_V2]);
        }
        if (array_key_exists(self::OID_ISSUER_V1, $extensions)) {
            $value = (string) $extensions[self::OID_ISSUER_V1];
            $issuers[] = self::decodeDerUtf8String($value) ?? self::plainText($value);
        }
        if ($issuers === []) {
            throw new RuntimeException('Provenance OIDC issuer extension is missing.');
        }
        if (count(array_unique(array_map('strval', $issuers))) !== 1) {
            throw new RuntimeException('Provenance OIDC issuer extensions conflict.');
        }
        foreach ($issuers as $issuer) {
            if ($issuer === null || ! hash_equals(self::GITHUB_ISSUER, $issuer)) {
                throw new RuntimeException('Provenance OIDC issuer is not GitHub Actions.');
            }
        }
    }

    /** Strict DER UTF8String (tag 0x0C) decoder; returns null for any malformed input. */
    public static function decodeDerUtf8String(string $der): ?string
    {
        $size = strlen($der);
        if ($size < 2 || ord($der[0]) !== 0x0C) {
            return null;
        }
        $first = ord($der[1]);
        if ($first < 0x80) {
            $length = $first;
            $offset = 2;
        } elseif ($first === 0x81 && $size >= 3) {
            $length = ord($der[2]);
            $offset = 3;
            if ($length < 0x80) {
                return null;
            }
        } elseif ($first === 0x82 && $size >= 4) {
            $length = (ord($der[2]) << 8) | ord($der[3]);
            $offset = 4;
            if ($length < 0x100) {
                return null;
            }
        } else {
            return null;
        }
        if ($size !== $offset + $length) {
            return null;
        }

        return self::plainText(substr($der, $offset, $length));
    }

    private static function plainText(string $value): ?string
    {
        if ($value === '' || ! mb_check_encoding($value, 'UTF-8') || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            return null;
        }

        return $value;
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
                $der = base64_decode((string) ($c['rawBytes'] ?? ''), true);
                if (is_string($der) && $der !== '') {
                    $chain[] = self::pemFromDer($der);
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

    private static function pemFromDer(string $der): string
    {
        return "-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($der), 64, "\n")."-----END CERTIFICATE-----\n";
    }
}
