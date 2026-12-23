<?php

namespace App\Services\Arkan;

/** Binds recorded readiness to the exact configuration without persisting credentials. */
final class ArkanReadinessFingerprint
{
    private const FIELDS = [
        'mode', 'host', 'port', 'database', 'username', 'password', 'trust_server_certificate',
        'encrypt', 'driver', 'connector_url', 'endpoint', 'token',
    ];

    /** @param  array<string, mixed>  $settings */
    public static function of(array $settings, string $applicationKey): ?string
    {
        if ($applicationKey === '') {
            return null;
        }

        $material = [];
        foreach (self::FIELDS as $field) {
            $value = $settings[$field] ?? null;
            if ($value !== null && ! is_scalar($value)) {
                return null;
            }

            $material[$field] = $value;
        }

        return hash_hmac('sha256', 'foodex:arkan:readiness:v1:'.serialize($material), $applicationKey);
    }

    /** @param  array<string, mixed>  $settings */
    public static function isStale(?string $recordedFingerprint, array $settings, string $applicationKey): bool
    {
        $current = self::of($settings, $applicationKey);

        return $recordedFingerprint === null || $current === null || ! hash_equals($recordedFingerprint, $current);
    }
}
