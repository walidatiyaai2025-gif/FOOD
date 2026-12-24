<?php

namespace App\Services\Arkan;

/** Groups matching opening-balance facts without treating unknown amounts as zero. */
final class ArkanOpeningBalanceDeduplicator
{
    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{kept: list<array<string, mixed>>, duplicates: list<array<string, mixed>>, unavailable: list<array<string, mixed>>, totals: array<int|string, string>}
     */
    public static function deduplicate(array $rows): array
    {
        $kept = [];
        $duplicates = [];
        $unavailable = [];
        $seen = [];
        $amounts = [];

        foreach ($rows as $row) {
            $amount = ArkanDecimal::normalize($row['amount'] ?? null);
            $customer = self::sourceKey($row['customer_id'] ?? null);
            $account = self::sourceKey($row['gl_account_id'] ?? null);
            $date = substr(self::sourceKey($row['date'] ?? null), 0, 10);
            if ($amount === null || $customer === '' || $account === '' || $date === '') {
                $unavailable[] = $row;

                continue;
            }

            $key = serialize([$customer, $account, $date, $amount]);
            if (isset($seen[$key])) {
                $duplicates[] = $row;

                continue;
            }

            $seen[$key] = true;
            $row['normalized_amount'] = $amount;
            $kept[] = $row;
            $amounts[$customer][] = $amount;
        }

        $totals = [];
        foreach ($amounts as $customer => $customerAmounts) {
            $total = ArkanDecimal::sum($customerAmounts);
            if ($total !== null) {
                $totals[$customer] = $total;
            }
        }

        return [
            'kept' => $kept,
            'duplicates' => $duplicates,
            'unavailable' => $unavailable,
            'totals' => $totals,
        ];
    }

    private static function sourceKey(mixed $value): string
    {
        return is_int($value) || is_string($value) ? trim((string) $value) : '';
    }
}
