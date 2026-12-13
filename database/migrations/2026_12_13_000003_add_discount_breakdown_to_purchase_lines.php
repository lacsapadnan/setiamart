<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        foreach (['purchase_carts', 'purchase_details'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                // invoice price before discounts; price_unit keeps the net unit price used by retur & latest-price logic
                $table->decimal('gross_price_unit', 15, 2)->nullable()->after('price_unit');
                // [{type: promo|extra|regular|lainnya, mode: nominal|percent, value}], applied in order
                $table->json('discounts')->nullable()->after('gross_price_unit');
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_carts', 'purchase_details'] as $table) {
            Schema::table($table, function (Blueprint $table) {
                $table->dropColumn(['gross_price_unit', 'discounts']);
            });
        }
    }
};
