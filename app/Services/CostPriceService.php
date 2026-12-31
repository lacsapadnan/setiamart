<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Cost per eceran of a product at a moment in time: the last purchase before it, net of the invoice's potongan.
 */
class CostPriceService
{
    /** Quantity in eceran, for queries joining sell_details sd and products p. An empty conversion counts as 1, quantities <= 0 as 0. */
    public const ECERAN_SQL = 'CASE WHEN sd.quantity <= 0 THEN 0
        WHEN sd.unit_id = p.unit_dus THEN sd.quantity * CASE WHEN p.dus_to_eceran > 0 THEN p.dus_to_eceran ELSE 1 END
        WHEN sd.unit_id = p.unit_pak THEN sd.quantity * CASE WHEN p.pak_to_eceran > 0 THEN p.pak_to_eceran ELSE 1 END
        ELSE sd.quantity END';

    /** Cost recorded at the sale, or the product's current cost when none was. Also joins warehouses w. */
    public const COST_SQL = 'COALESCE(sd.cost_price, CASE WHEN w.isOutOfTown = 1
        THEN COALESCE(p.lastest_price_eceran_out_of_town, p.lastest_price_eceran, 0)
        ELSE COALESCE(p.lastest_price_eceran, 0) END)';

    /** A larger share of the invoice is more likely a return or settlement than a price cut. */
    private const MAX_DEDUCTION_SHARE = 0.2;

    /**
     * Purchase costs per product, split by out-of-town (1) and in-town (0), oldest first.
     *
     * @param  array<int>|null  $productIds  null for all products
     * @return array<int, array<int, list<array{0: string, 1: float}>>>
     */
    public function history(?array $productIds = null): array
    {
        $rows = DB::table('purchase_details as d')
            ->join('purchases as b', 'b.id', '=', 'd.purchase_id')
            ->join('products as p', 'p.id', '=', 'd.product_id')
            ->join('warehouses as w', 'w.id', '=', 'b.warehouse_id')
            ->when($productIds !== null, fn ($query) => $query->whereIn('d.product_id', $productIds))
            ->where('b.status', '!=', 'draft')
            ->where('d.quantity', '>', 0)
            ->where('d.price_unit', '>', 0) // free goods keep the previous cost
            ->orderBy('b.created_at')
            ->orderBy('d.id')
            ->select('d.product_id', 'd.price_unit', 'b.created_at', 'b.subtotal', 'b.potongan', 'w.isOutOfTown')
            // Like the purchase screens: no cost from an unknown unit or an empty conversion.
            ->selectRaw('CASE d.unit_id WHEN p.unit_dus THEN p.dus_to_eceran WHEN p.unit_pak THEN p.pak_to_eceran WHEN p.unit_eceran THEN 1 END as per_unit')
            ->cursor();

        $history = [];
        foreach ($rows as $row) {
            if ($row->per_unit <= 0) {
                continue;
            }

            $share = $row->subtotal > 0 ? max((float) $row->potongan, 0) / (float) $row->subtotal : 0;
            $cost = (float) $row->price_unit / $row->per_unit * ($share <= self::MAX_DEDUCTION_SHARE ? 1 - $share : 1);
            $history[$row->product_id][(int) $row->isOutOfTown][] = [$row->created_at, $cost];
        }

        return $history;
    }

    /**
     * @param  array<int, list<array{0: string, 1: float}>>  $productHistory  one product's entry from history()
     * @param  string  $moment  Y-m-d H:i:s
     */
    public function costAt(array $productHistory, bool $outOfTown, string $moment): ?float
    {
        foreach ($outOfTown ? [1, 0] : [0] as $zone) {
            $purchases = $productHistory[$zone] ?? [];
            $low = 0;
            $high = count($purchases);
            while ($low < $high) {
                $middle = intdiv($low + $high, 2);
                if ($purchases[$middle][0] <= $moment) {
                    $low = $middle + 1;
                } else {
                    $high = $middle;
                }
            }
            if ($low > 0) {
                return $purchases[$low - 1][1];
            }
        }

        return null;
    }

    /** The product's current cost, for products without an earlier purchase. */
    public function currentCost(object $product, bool $outOfTown): float
    {
        return (float) (($outOfTown ? $product->lastest_price_eceran_out_of_town : 0) ?: $product->lastest_price_eceran);
    }

    /**
     * Costs to store on a sale made now.
     *
     * @param  iterable<object>  $products
     * @return array<int, float>
     */
    public function forSale(iterable $products, bool $outOfTown): array
    {
        $products = collect($products)->keyBy('id');
        $history = $this->history($products->keys()->all());
        $now = now()->toDateTimeString();

        return $products->map(fn ($product) => $this->costAt($history[$product->id] ?? [], $outOfTown, $now)
            ?? $this->currentCost($product, $outOfTown))->all();
    }
}
