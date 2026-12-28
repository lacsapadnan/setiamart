<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->string('receipt_number')->nullable()->unique();
            $table->foreignId('warehouse_id')->constrained('warehouses');
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->foreignId('user_id')->constrained('users');
            $table->date('receipt_date');
            $table->string('delivery_note')->nullable();
            $table->text('description')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->index(['warehouse_id', 'status']);
        });

        Schema::create('goods_receipt_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products');
            $table->foreignId('unit_id')->constrained('units');
            $table->decimal('quantity', 12, 2);
            $table->timestamps();
        });

        Schema::table('purchase_carts', function (Blueprint $table) {
            $table->foreignId('goods_receipt_detail_id')->nullable()->after('product_id')
                ->constrained('goods_receipt_details')->cascadeOnDelete();
        });

        Schema::table('purchase_details', function (Blueprint $table) {
            // unique: one receipt line can belong to at most one purchase line
            $table->foreignId('goods_receipt_detail_id')->nullable()->unique()->after('product_id')
                ->constrained('goods_receipt_details')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('purchase_details', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goods_receipt_detail_id');
        });

        Schema::table('purchase_carts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('goods_receipt_detail_id');
        });

        Schema::dropIfExists('goods_receipt_details');
        Schema::dropIfExists('goods_receipts');
    }
};
