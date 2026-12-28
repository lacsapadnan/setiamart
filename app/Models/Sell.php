<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Sell extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'cashier_id',
        'customer_id',
        'warehouse_id',
        'order_number',
        'subtotal',
        'grand_total',
        'pay',
        'change',
        'transaction_date',
        'payment_method',
        'status',
        'cash',
        'transfer',
        'keterangan',
    ];

    public static function orderNumberPrefix(?int $warehouseId, int $cashierId): string
    {
        return 'PJ-'.now()->format('ymd').'-'.$warehouseId.$cashierId.'-';
    }

    /**
     * Next order number for this cashier today, from the highest existing
     * sequence: a completed draft can carry any number, so "latest sale + 1" repeats.
     *
     * Only a preview unless called inside withOrderNumberLock().
     */
    public static function generateOrderNumber(?int $warehouseId, int $cashierId): string
    {
        $prefix = static::orderNumberPrefix($warehouseId, $cashierId);

        $maxSequence = (int) static::query()
            ->where('order_number', 'like', $prefix.'%')
            ->selectRaw('MAX(CAST(SUBSTRING(order_number, ?) AS UNSIGNED)) as max_seq', [strlen($prefix) + 1])
            ->value('max_seq');

        return $prefix.str_pad((string) ($maxSequence + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * Hold the cashier's numbering while $callback generates a number and commits it,
     * so two tabs cannot take the same one.
     */
    public static function withOrderNumberLock(?int $warehouseId, int $cashierId, callable $callback): mixed
    {
        return Cache::lock('sell-order-number:'.static::orderNumberPrefix($warehouseId, $cashierId), 30)
            ->block(5, $callback);
    }

    public function details()
    {
        return $this->hasMany(SellDetail::class);
    }

    /**
     * Line items for sales still in draft status (editable cart).
     */
    public function cartDrafts()
    {
        return $this->hasMany(SellCartDraft::class);
    }

    public function cashier()
    {
        return $this->belongsTo(User::class, 'cashier_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class);
    }

    public function sellReturs()
    {
        return $this->hasMany(SellRetur::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('sales_transactions')
            ->setDescriptionForEvent(fn (string $eventName) => "Sale {$this->order_number} has been {$eventName}");
    }
}
