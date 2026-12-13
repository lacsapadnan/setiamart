<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class PurchaseCart extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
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

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
