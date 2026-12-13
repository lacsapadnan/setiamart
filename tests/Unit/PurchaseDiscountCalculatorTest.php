<?php

namespace Tests\Unit;

use App\Services\PurchaseDiscountCalculator;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PurchaseDiscountCalculatorTest extends TestCase
{
    public function test_discounts_apply_in_order_with_nominal_per_line(): void
    {
        $calc = new PurchaseDiscountCalculator;

        // 10 x 10.000 = 100.000 -> promo 10% = 90.000 -> extra Rp2.000 = 88.000 -> regular 5% = 83.600
        $totals = $calc->lineTotals(10000, 10, [
            ['type' => 'promo', 'mode' => 'percent', 'value' => 10],
            ['type' => 'extra', 'mode' => 'nominal', 'value' => 2000],
            ['type' => 'regular', 'mode' => 'percent', 'value' => 5],
        ]);

        $this->assertSame(83600, $totals['total']);
        $this->assertSame(8360.0, (float) $totals['price_unit']);
        $this->assertSame(16400.0, (float) $totals['discount_total']);
        $this->assertSame(100000, $calc->lineTotals(10000, 10, [])['total']);
    }

    public function test_normalize_drops_empty_rows_and_rejects_bad_input(): void
    {
        $calc = new PurchaseDiscountCalculator;

        $this->assertSame(
            [['type' => 'lainnya', 'mode' => 'nominal', 'value' => 500.0]],
            $calc->normalize([['type' => 'promo', 'mode' => 'percent', 'value' => ''], ['type' => 'lainnya', 'mode' => 'nominal', 'value' => '500']])
        );
        $this->assertSame('Promo 12,5%', $calc->label(['type' => 'promo', 'mode' => 'percent', 'value' => 12.5]));
        $this->assertSame(52500.0, PurchaseDiscountCalculator::parseRupiah('Rp 52.500'));
        $this->assertSame(12.5, PurchaseDiscountCalculator::parsePercent('12,5'));
        $this->assertSame(
            [['type' => 'extra', 'mode' => 'nominal', 'value' => 2000.0], ['type' => 'promo', 'mode' => 'percent', 'value' => 2.5]],
            $calc->normalize([['type' => 'extra', 'mode' => 'nominal', 'value' => '2.000'], ['type' => 'promo', 'mode' => 'percent', 'value' => '2,5']])
        );

        $this->expectException(ValidationException::class);
        $calc->normalize([['type' => 'promo', 'mode' => 'percent', 'value' => 150]]);
    }
}
