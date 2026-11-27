<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('sale_return_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->string('reference', 60)->nullable();
            $table->decimal('cash_received', 12, 2)->nullable();
            $table->decimal('change_given', 12, 2)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'method'], 'idx_sale_return_payments_business_method');
            $table->index('sale_return_id', 'idx_sale_return_payments_return_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sale_return_payments ADD CONSTRAINT chk_sale_return_payments_amount CHECK (amount > 0)');
            DB::statement('ALTER TABLE sale_return_payments ADD CONSTRAINT chk_sale_return_payments_cash_received CHECK (cash_received IS NULL OR cash_received >= amount)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sale_return_payments DROP CHECK chk_sale_return_payments_amount');
            DB::statement('ALTER TABLE sale_return_payments DROP CHECK chk_sale_return_payments_cash_received');
        }

        Schema::dropIfExists('sale_return_payments');
    }
};
