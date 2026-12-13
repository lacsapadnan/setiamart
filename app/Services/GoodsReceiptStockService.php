<?php

namespace App\Services;

use App\Models\GoodsReceiptDetail;
use App\Models\Inventory;
use App\Models\ProductReport;

/**
 * Single place where goods-receipt lines move stock and write the product ledger.
 */
class GoodsReceiptStockService
{
    public function __construct(private ProductUnitConverter $converter) {}

    /**
     * Move stock for a receipt line by $qtyDelta, expressed in the line's own unit.
     * Receipts carry no price; purchase-side adjustments pass the invoice price for the ledger.
     */
    public function adjust(GoodsReceiptDetail $line, float $qtyDelta, string $type, string $description, float $price = 0): void
    {
        if (round($qtyDelta, 2) == 0) {
            return;
        }

        $line->loadMissing('product', 'unit', 'goodsReceipt');
        $product = $line->product;
        $receipt = $line->goodsReceipt;

        $inventory = Inventory::lockForUpdate()->firstOrCreate(
            ['warehouse_id' => $receipt->warehouse_id, 'product_id' => $product->id],
            ['quantity' => 0]
        );
        $inventory->quantity += $this->converter->convertToEceran($qtyDelta, $line->unit_id, $product);
        $inventory->save();

        ProductReport::create([
            'product_id' => $product->id,
            'warehouse_id' => $receipt->warehouse_id,
            'user_id' => auth()->id(),
            'supplier_id' => $receipt->supplier_id,
            'unit' => $line->unit->name,
            'unit_type' => $this->unitType($line),
            'qty' => $qtyDelta,
            'price' => $price,
            'for' => $qtyDelta > 0 ? 'MASUK' : 'KELUAR',
            'type' => $type,
            'description' => $description,
        ]);
    }

    private function unitType(GoodsReceiptDetail $line): string
    {
        return match ((int) $line->unit_id) {
            (int) $line->product->unit_dus => 'DUS',
            (int) $line->product->unit_pak => 'PAK',
            default => 'ECERAN',
        };
    }
}
