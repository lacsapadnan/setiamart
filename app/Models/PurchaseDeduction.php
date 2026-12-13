<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseDeduction extends Model
{
    protected $fillable = ['purchase_id', 'supplier_id', 'name', 'amount', 'applied_purchase_id'];

    public function purchase()
    {
        return $this->belongsTo(Purchase::class);
    }

    public function appliedPurchase()
    {
        return $this->belongsTo(Purchase::class, 'applied_purchase_id');
    }

    public function scopeAvailable($query)
    {
        return $query->whereNull('applied_purchase_id');
    }

    /** e.g. "INV-001 - OTP - 50.000" */
    public function label(): string
    {
        return ($this->purchase?->invoice ?: $this->purchase?->order_number).' - '.$this->name.' - '.number_format((float) $this->amount, 0, ',', '.');
    }
}
