<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PurchaseDetail extends Model
{
    use HasFactory;

    protected $fillable = [
        'purchase_id',
        'product_id',
        'goods_receipt_detail_id',
        'unit_id',
        'quantity',
        'discount_fix',
        'discount_percent',
        'price_unit',
        'gross_price_unit',
        'discounts',
        'total_price',
    ];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    protected $casts = [
        'discounts' => 'array',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function goodsReceiptDetail()
    {
        return $this->belongsTo(GoodsReceiptDetail::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function getSubtotalAttribute()
    {
        return $this->quantity * $this->price;
    }
}
