<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoodsReceipt extends Model
{
    protected $fillable = [
        'receipt_number',
        'warehouse_id',
        'supplier_id',
        'user_id',
        'receipt_date',
        'delivery_note',
        'description',
        'status',
    ];

    protected $casts = [
        'receipt_date' => 'date',
    ];

    public function details()
    {
        return $this->hasMany(GoodsReceiptDetail::class);
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function recalculateStatus(): void
    {
        $total = $this->details()->count();
        $consumed = $this->details()->has('purchaseDetail')->count();

        $this->update([
            'status' => match (true) {
                $consumed === 0 => 'pending',
                $consumed < $total => 'partial',
                default => 'done',
            },
        ]);
    }
}
