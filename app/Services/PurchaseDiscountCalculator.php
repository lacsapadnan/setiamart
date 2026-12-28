<?php

namespace App\Services;

use Illuminate\Validation\ValidationException;

/**
 * Stacked per-line purchase discounts: applied in order, percent on the running total,
 * nominal as a fixed amount for the whole line.
 */
class PurchaseDiscountCalculator
{
    public const TYPES = [
        'promo' => 'Promo',
        'extra' => 'Extra',
        'regular' => 'Regular',
        'lainnya' => 'Lainnya',
    ];

    public const MODES = ['nominal', 'percent'];

    /**
     * Validate raw form input and return a clean list. Rows with an empty value are dropped.
     */
    public function normalize(?array $raw, string $label = 'barang'): array
    {
        $discounts = [];

        foreach (array_values($raw ?? []) as $row) {
            $type = $row['type'] ?? null;
            $mode = $row['mode'] ?? null;
            $value = $mode === 'nominal' ? self::parseRupiah($row['value'] ?? null) : self::parsePercent($row['value'] ?? null);
            if ($value === null || $value == 0) {
                continue;
            }

            if (! isset(self::TYPES[$type]) || ! in_array($mode, self::MODES, true) || ! is_numeric($value) || (float) $value <= 0) {
                throw ValidationException::withMessages(['error' => "Diskon untuk {$label} tidak valid."]);
            }
            if ($mode === 'percent' && (float) $value > 100) {
                throw ValidationException::withMessages(['error' => "Diskon persen untuk {$label} maksimal 100%."]);
            }

            $discounts[] = ['type' => $type, 'mode' => $mode, 'value' => (float) $value];
        }

        return $discounts;
    }

    /**
     * "52.500" / "Rp 52.500" -> 52500. Inputs are shown with id-ID thousand separators.
     */
    public static function parseRupiah(mixed $value): ?float
    {
        $digits = preg_replace('/\D/', '', (string) $value);

        return $digits === '' ? null : (float) $digits;
    }

    /**
     * "12,5" or "12.5" -> 12.5
     */
    public static function parsePercent(mixed $value): ?float
    {
        $value = str_replace(',', '.', trim((string) $value));

        return $value === '' ? null : (is_numeric($value) ? (float) $value : -1);
    }

    /**
     * @return array{total: int, price_unit: float, discount_total: float}
     */
    public function lineTotals(float $grossUnitPrice, float $quantity, array $discounts): array
    {
        $gross = $grossUnitPrice * $quantity;
        $net = $gross;

        foreach ($discounts as $discount) {
            $net -= $discount['mode'] === 'percent'
                ? $net * $discount['value'] / 100
                : $discount['value'];
        }

        $total = (int) round(max($net, 0));

        return [
            'total' => $total,
            'price_unit' => $quantity > 0 ? $total / $quantity : 0,
            'discount_total' => $gross - $total,
        ];
    }

    public function label(array $discount): string
    {
        $value = $discount['mode'] === 'percent'
            ? rtrim(rtrim(number_format($discount['value'], 2, ',', '.'), '0'), ',').'%'
            : 'Rp'.number_format($discount['value'], 0, ',', '.');

        return (self::TYPES[$discount['type']] ?? $discount['type']).' '.$value;
    }
}
