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
        Schema::create('credit_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('credit_payment_id')->constrained('credit_payments')->cascadeOnDelete();
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->string('reference', 60)->nullable();
            $table->decimal('cash_received', 12, 2)->nullable();
            $table->decimal('change_given', 12, 2)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'method'], 'idx_credit_payment_lines_business_method');
            $table->index('credit_payment_id', 'idx_credit_payment_lines_payment_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE credit_payment_lines ADD CONSTRAINT chk_credit_payment_lines_amount CHECK (amount > 0)');
            DB::statement('ALTER TABLE credit_payment_lines ADD CONSTRAINT chk_credit_payment_lines_cash_received CHECK (cash_received IS NULL OR cash_received >= amount)');

            DB::statement('ALTER TABLE credit_payments DROP CHECK chk_credit_payments_cash_received');
            DB::statement("ALTER TABLE credit_payments ADD CONSTRAINT chk_credit_payments_cash_received CHECK (cash_received IS NULL OR (cash_received >= 0 AND (method = 'mixed' OR cash_received >= amount)))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE credit_payments DROP CHECK chk_credit_payments_cash_received');
            DB::statement('ALTER TABLE credit_payments ADD CONSTRAINT chk_credit_payments_cash_received CHECK (cash_received IS NULL OR cash_received >= amount)');
        }

        Schema::dropIfExists('credit_payment_lines');
    }
};
