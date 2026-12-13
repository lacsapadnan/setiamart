<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class GoodsReceiptDetail extends Model
{
    protected $fillable = [
        'goods_receipt_id',
        'product_id',
        'unit_id',
        'quantity',
    ];

    public function goodsReceipt()
    {
        return $this->belongsTo(GoodsReceipt::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function unit()
    {
        return $this->belongsTo(Unit::class);
    }

    public function purchaseDetail()
    {
        return $this->hasOne(PurchaseDetail::class);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->doesntHave('purchaseDetail');
    }
}
