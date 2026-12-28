<?php

namespace App\Services;

/** Canonical phone form: E.164-ish "+<country><subscriber>". EG default, KW supported. */
final class PhoneNormalizer
{
    public function normalize(?string $phone, string $defaultCountryCode = '20'): ?string
    {
        $raw = trim((string) $phone);
        if ($raw === '') {
            return null;
        }
        // Arabic-Indic digits -> ASCII, then strip separators.
        $raw = strtr($raw, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $raw = preg_replace('/[\s\-().]+/', '', $raw) ?? '';
        if (! preg_match('/^\+?[0-9]+$/D', $raw)) {
            return null;
        }
        $default = preg_replace('/\D+/', '', $defaultCountryCode) ?: '20';

        if (str_starts_with($raw, '+')) {
            return $this->canonical(substr($raw, 1));
        }
        if (str_starts_with($raw, '00')) {
            return $this->canonical(substr($raw, 2));
        }
        if (str_starts_with($raw, '0')) { // local trunk prefix
            $local = substr($raw, 1);
            // EG local: 01xxxxxxxxx; KW local with trunk: 0xxxxxxxx (8 digits).
            if (preg_match('/^1[0125][0-9]{8}$/D', $local)) {
                return '+20'.$local;
            }
            if (strlen($local) === 8 && $default === '965') {
                return $this->canonical('965'.$local);
            }

            return $this->canonical($default.$local);
        }
        // Bare numbers.
        if (preg_match('/^1[0125][0-9]{8}$/D', $raw)) { // EG mobile without trunk
            return '+20'.$raw;
        }
        if (preg_match('/^[569][0-9]{7}$/D', $raw)) { // KW mobile, no country code
            return '+965'.$raw;
        }

        // Already carries a country code (20..., 965..., other international).
        return $this->canonical($raw);
    }

    public function isPhone(string $identifier): bool
    {
        return ! str_contains($identifier, '@') && $this->normalize($identifier) !== null;
    }

    /** Stored-format variants of a canonical number, for DB lookups. @return list<string> */
    public function variants(string $canonical): array
    {
        $digits = ltrim($canonical, '+');
        $variants = [$canonical, $digits];
        if (str_starts_with($digits, '20') && strlen($digits) === 12) {
            $variants[] = '0'.substr($digits, 2);
            $variants[] = substr($digits, 2);
        }
        if (str_starts_with($digits, '965') && strlen($digits) === 11) {
            $variants[] = substr($digits, 3);
            $variants[] = '0'.substr($digits, 3);
        }

        return array_values(array_unique($variants));
    }

    private function canonical(string $digits): ?string
    {
        if (strlen($digits) < 8 || strlen($digits) > 15 || str_starts_with($digits, '0')) {
            return null;
        }
        if (str_starts_with($digits, '20')) { // EG mobile only
            return preg_match('/^201[0125][0-9]{8}$/D', $digits) ? '+'.$digits : null;
        }
        if (str_starts_with($digits, '965')) { // KW mobile only
            return preg_match('/^965[569][0-9]{7}$/D', $digits) ? '+'.$digits : null;
        }

        return '+'.$digits;
    }
}
