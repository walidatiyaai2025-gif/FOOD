<?php

namespace Tests\Unit;

use App\Services\Arkan\ArkanDecimal;
use App\Services\Arkan\ArkanOpeningBalanceDeduplicator;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ArkanFinancialSafeguardsTest extends TestCase
{
    public function test_unavailable_source_values_are_never_zero(): void
    {
        $this->assertNull(ArkanDecimal::normalize(null));
        $this->assertNull(ArkanDecimal::normalize(''));
        $this->assertNull(ArkanDecimal::normalize('N/A'));
        $this->assertNull(ArkanDecimal::add(null, '10.000'));
        $this->assertNull(ArkanDecimal::sum(['1.000', null, '2.000']));
        $this->assertSame('0.000', ArkanDecimal::normalize('0'));
    }

    public function test_unavailable_is_distinguished_from_mismatch(): void
    {
        $this->assertSame(ArkanDecimal::UNAVAILABLE, ArkanDecimal::compare(null, '0.000'));
        $this->assertSame(ArkanDecimal::MISMATCH, ArkanDecimal::compare('0.000', '0.001'));
        $this->assertSame(ArkanDecimal::MATCHED, ArkanDecimal::compare('12.5', '12.500'));
    }

    public function test_decimal_arithmetic_is_exact(): void
    {
        $this->assertSame('0.300', ArkanDecimal::add('0.1', '0.2'));
        $this->assertSame('0.300', ArkanDecimal::add(0.1, 0.2));
        $this->assertSame('-1.001', ArkanDecimal::normalize('-1.0005'));
        $this->assertSame('1234567.891', ArkanDecimal::normalize('1,234,567.8905'));
        $this->assertSame('-0.250', ArkanDecimal::sub('1.000', '1.250'));
        $this->assertSame('6.000', ArkanDecimal::sum([1, '2', 3.0]));
    }

    public function test_decimal_sum_rejects_overflow(): void
    {
        $this->expectException(InvalidArgumentException::class);

        ArkanDecimal::sum(array_fill(0, 10, '999999999999999.999'));
    }

    public function test_duplicate_opening_balances_are_removed_once(): void
    {
        $result = ArkanOpeningBalanceDeduplicator::deduplicate([
            ['customer_id' => 7, 'gl_account_id' => 120, 'date' => '2026-01-01', 'amount' => '150.500', 'source' => 'customer_card'],
            ['customer_id' => 7, 'gl_account_id' => 120, 'date' => '2026-01-01 00:00:00', 'amount' => 150.5, 'source' => 'gl_opening'],
            ['customer_id' => 7, 'gl_account_id' => 120, 'date' => '2026-01-01', 'amount' => '20', 'source' => 'gl_opening'],
            ['customer_id' => 9, 'gl_account_id' => 121, 'date' => '2026-01-01', 'amount' => null, 'source' => 'gl_opening'],
        ]);

        $this->assertCount(2, $result['kept']);
        $this->assertCount(1, $result['duplicates']);
        $this->assertCount(1, $result['unavailable']);
        $this->assertSame([7 => '170.500'], $result['totals']);
        $this->assertArrayNotHasKey(9, $result['totals']);
    }

    public function test_incomplete_opening_balance_identity_is_unavailable(): void
    {
        $row = ['customer_id' => 7, 'date' => '2026-01-01', 'amount' => '30.000'];
        $result = ArkanOpeningBalanceDeduplicator::deduplicate([$row]);

        $this->assertSame([$row], $result['unavailable']);
        $this->assertSame([], $result['kept']);
        $this->assertSame([], $result['duplicates']);
        $this->assertSame([], $result['totals']);
    }
}
