<?php

namespace App\Services\Arkan;

/**
 * Removes duplicated opening-balance postings per customer (#4454 W04).
 * A duplicate is the same customer, account, fiscal date and amount observed
 * from more than one source row (e.g. customer card + GL opening entry).
 * Unavailable amounts are kept separately and never treated as zero.
 */
final class ArkanOpeningBalanceDeduplicator
{
    /**
     * @param  list<array<string,mixed>>  $rows  each: customer_id, gl_account_id, date, amount, source
     * @return array{kept:list<array<string,mixed>>,duplicates:list<array<string,mixed>>,unavailable:list<array<string,mixed>>,totals:array<string,string>}
     */
    public static function deduplicate(array $rows): array
    {
        $kept = [];
        $duplicates = [];
        $unavailable = [];
        $seen = [];
        $totals = [];

        foreach ($rows as $row) {
            $amount = ArkanDecimal::normalize($row['amount'] ?? null);
            $customer = (string) ($row['customer_id'] ?? '');
            if ($amount === null || $customer === '') {
                $unavailable[] = $row;

                continue;
            }

            $key = implode('|', [
                $customer,
                (string) ($row['gl_account_id'] ?? ''),
                substr((string) ($row['date'] ?? ''), 0, 10),
                $amount,
            ]);

            if (isset($seen[$key])) {
                $duplicates[] = $row;

                continue;
            }

            $seen[$key] = true;
            $kept[] = $row + ['normalized_amount' => $amount];
            $totals[$customer] = (string) ArkanDecimal::add($totals[$customer] ?? '0', $amount);
        }

        return [
            'kept' => $kept,
            'duplicates' => $duplicates,
            'unavailable' => $unavailable,
            'totals' => $totals,
        ];
    }
}
