<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A deduction (OTP, Kuli, Pickup, ...) is recorded on one purchase and claimed once on a later
     * purchase from the same supplier, where it becomes that purchase's potongan.
     */
    public function up(): void
    {
        Schema::create('purchase_deductions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers');
            $table->string('name', 50);
            $table->decimal('amount', 15, 2);
            $table->foreignId('applied_purchase_id')->nullable()->constrained('purchases')->nullOnDelete();
            $table->timestamps();

            $table->index(['supplier_id', 'applied_purchase_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_deductions');
    }
};
