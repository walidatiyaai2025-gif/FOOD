<?php

namespace App\Services\Arkan;

/** Removes credentials, connection strings, tokens and host addresses from diagnostic text (#4454 W03). */
final class ArkanSecretRedactor
{
    public const MASK = '[REDACTED]';

    /** @param  list<string>  $knownSecrets */
    public static function redact(string $text, array $knownSecrets = []): string
    {
        foreach ($knownSecrets as $secret) {
            if (strlen($secret) >= 3) {
                $text = str_replace($secret, self::MASK, $text);
            }
        }

        $patterns = [
            '/\b(pwd|password|passwd|uid|user id|username|server|address|addr|data source)\s*=\s*[^;\s]*/i' => '$1='.self::MASK,
            '/("?(?:password|secret|token|api_key|apikey)"?\s*[:=]\s*)"[^"]*"/i' => '$1"'.self::MASK.'"',
            '/\bbearer\s+[A-Za-z0-9._~+\/-]+=*/i' => 'Bearer '.self::MASK,
            '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => self::MASK,
            '/(sqlsrv|odbc|dblib|mysql|pgsql):[^\s\'"]+/i' => '$1:'.self::MASK,
        ];

        return (string) preg_replace(array_keys($patterns), array_values($patterns), $text);
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public static function redactArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (preg_match('/pass|secret|token|pwd|credential|api_key/i', (string) $key) === 1) {
                $out[$key] = $value === null || $value === '' ? $value : self::MASK;

                continue;
            }

            if (is_array($value)) {
                $out[$key] = self::redactArray($value);

                continue;
            }

            $out[$key] = is_string($value) ? self::redact($value) : $value;
        }

        return $out;
    }
}
