<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * purchases.tax used to hold a percentage; it now holds the PPN amount in rupiah.
     * grand_total already includes the tax, so only the tax value is rewritten.
     */
    public function up(): void
    {
        DB::table('purchases')->where('tax', '!=', '0')->orderBy('id')->each(function ($purchase) {
            DB::table('purchases')->where('id', $purchase->id)->update([
                'tax' => (string) round((float) $purchase->subtotal * (float) $purchase->tax / 100),
            ]);
        });
    }

    public function down(): void
    {
        DB::table('purchases')->where('tax', '!=', '0')->where('subtotal', '>', 0)->orderBy('id')->each(function ($purchase) {
            DB::table('purchases')->where('id', $purchase->id)->update([
                'tax' => (string) round((float) $purchase->tax * 100 / (float) $purchase->subtotal, 2),
            ]);
        });
    }
};
