<?php

namespace App\Services\Arkan;

/**
 * Validates UTF-8 integrity for Arkan-sourced Arabic/English text and detects
 * lossy character-set conversion (e.g., ISO-8859-1 '?' replacement or U+FFFD)
 * while preserving legitimate single question marks.
 */
final class ArkanUnicodeIntegrityService
{
    /**
     * @return array{valid:bool,reason:?string}
     */
    public function validateText(mixed $value): array
    {
        if ($value === null) {
            return ['valid' => true, 'reason' => null];
        }

        $text = trim((string) $value);
        if ($text === '') {
            return ['valid' => true, 'reason' => null];
        }

        if (! mb_check_encoding($text, 'UTF-8')) {
            return ['valid' => false, 'reason' => 'invalid_utf8'];
        }

        if (str_contains($text, "\u{FFFD}")) {
            return ['valid' => false, 'reason' => 'unicode_replacement_char'];
        }

        // Two or more consecutive question marks (e.g. "????" or "???? ????") indicates
        // lossy charset conversion (e.g. FreeTDS ISO-8859-1 replacing Arabic codepoints).
        if (preg_match('/\?{2,}/', $text) === 1) {
            return ['valid' => false, 'reason' => 'lossy_question_mark_sequence'];
        }

        // High proportion of '?' across non-whitespace characters (e.g. "? ? ?")
        // when at least 3 '?' appear in a short label.
        $qCount = substr_count($text, '?');
        if ($qCount >= 3) {
            $nonSpaceLen = mb_strlen(preg_replace('/\s+/u', '', $text) ?? $text, 'UTF-8');
            if ($nonSpaceLen > 0 && ($qCount / $nonSpaceLen) >= 0.30) {
                return ['valid' => false, 'reason' => 'lossy_question_mark_ratio'];
            }
        }

        return ['valid' => true, 'reason' => null];
    }

    /**
     * @param  array<string,mixed>  $row
     * @param  list<string>  $fields
     * @return array{valid:bool,corrupted_fields:array<string,string>}
     */
    public function auditRow(array $row, array $fields): array
    {
        $corrupted = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $row)) {
                continue;
            }
            $check = $this->validateText($row[$field]);
            if (! $check['valid'] && $check['reason'] !== null) {
                $corrupted[$field] = $check['reason'];
            }
        }

        return [
            'valid' => $corrupted === [],
            'corrupted_fields' => $corrupted,
        ];
    }
}
