<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class Warehouse extends Model
{
    use HasFactory;
    protected $fillable = ['name', 'address', 'phone', 'isOutOfTown'];

    public function getIsOutOfTownAttribute($value)
    {
        return (bool) $value;
    }

    public function products()
    {
        return $this->belongsToMany(Product::class, 'inventories')
            ->withPivot('quantity')
            ->withTimestamps();
    }

    public function users()
    {
        return $this->hasMany(User::class);
    }

    /**
     * Whether any table still has data of this branch. The columns are read from the database because
     * foreign keys differ per server: some cascade the delete, others leave rows without a branch.
     */
    public function isInUse(): bool
    {
        $columns = DB::table('information_schema.columns')
            ->whereRaw('table_schema = database()')
            ->whereIn('column_name', ['warehouse_id', 'from_warehouse', 'to_warehouse'])
            ->selectRaw('table_name as tbl, column_name as col')
            ->get();

        foreach ($columns as $column) {
            $rows = DB::table($column->tbl)->where($column->col, $this->id);

            // Every branch gets a zero stock row per product, so only real stock counts. It can be negative.
            if ($column->tbl === 'inventories') {
                $rows->where('quantity', '!=', 0);
            }

            if ($rows->exists()) {
                return true;
            }
        }

        return false;
    }
}
