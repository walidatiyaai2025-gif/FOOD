<?php

namespace App\Services\Arkan;

/**
 * Stable, secret-free fingerprint of the Arkan connection settings (#4454 W05).
 * Readiness and approvals recorded against a different fingerprint are stale
 * and must be re-evaluated (fail-closed).
 */
final class ArkanReadinessFingerprint
{
    private const FIELDS = ['mode', 'host', 'port', 'database', 'username', 'trust_server_certificate', 'connector_url', 'endpoint'];

    /** @param  array<string,mixed>  $settings */
    public static function of(array $settings): string
    {
        $material = [];
        foreach (self::FIELDS as $field) {
            $value = $settings[$field] ?? null;
            $material[$field] = is_string($value) ? strtolower(trim($value)) : $value;
        }

        // Password rotation must also invalidate readiness without exposing it.
        $credential = (string) ($settings['password'] ?? '').'|'.(string) ($settings['token'] ?? '');
        $material['credential_digest'] = $credential === '|' ? null : hash('sha256', 'arkan-cred:'.$credential);

        return hash('sha256', (string) json_encode($material, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /** @param  array<string,mixed>  $settings */
    public static function isStale(?string $recordedFingerprint, array $settings): bool
    {
        return $recordedFingerprint === null
            || $recordedFingerprint === ''
            || ! hash_equals($recordedFingerprint, self::of($settings));
    }
}
