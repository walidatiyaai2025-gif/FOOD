<?php

namespace App\Services\Arkan;

/** Removes credentials, connection strings, tokens and host addresses from diagnostic text (#4454 W03). */
final class ArkanSecretRedactor
{
    public const MASK = '[REDACTED]';

    /** @param  list<string>  $knownSecrets */
    public static function redact(string $text, array $knownSecrets = []): string
    {
        $patterns = [
            // Do not parse individual values: a malformed or braced DSN can contain
            // semicolons, escaped braces and newlines. Drop the whole trailing field.
            '/\b(pwd|password|passwd|uid|user id|username|server|address|addr|data source|access_token|client_secret|token|api_key|apikey)\s*=[\s\S]*/i' => '$1='.self::MASK,
            '/("?(?:password|secret|token|api_key|apikey)"?\s*:\s*)"[\s\S]*/i' => '$1'.self::MASK,
            '/\b(login failed for user\s+)[\s\S]*/i' => '$1'.self::MASK,
            '/\b(sqlsrv|odbc|dblib|mysql|pgsql):[\s\S]*/i' => '$1:'.self::MASK,
            '/\bbearer\s+[A-Za-z0-9._~+\/-]+=*/i' => 'Bearer '.self::MASK,
            '/\b(?:\d{1,3}\.){3}\d{1,3}\b/' => self::MASK,
        ];

        $text = preg_replace(array_keys($patterns), array_values($patterns), $text) ?? self::MASK;
        foreach ($knownSecrets as $secret) {
            if ($secret !== '') {
                $text = str_replace($secret, self::MASK, $text);
            }
        }

        return $text;
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    public static function redactArray(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (preg_match('/pass|secret|token|pwd|credential|api[_-]?key|connection[_-]?string|^dsn$/i', (string) $key) === 1) {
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
