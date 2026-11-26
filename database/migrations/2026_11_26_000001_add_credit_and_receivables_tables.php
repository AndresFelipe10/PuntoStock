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
        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN payment_method ENUM('cash', 'transfer', 'card', 'other', 'mixed', 'credit') NOT NULL DEFAULT 'cash'");
        }

        Schema::table('sales', function (Blueprint $table) {
            if (! Schema::hasColumn('sales', 'is_credit')) {
                $table->boolean('is_credit')->default(false)->after('payment_method');
                $table->index('is_credit');
            }
            if (! Schema::hasColumn('sales', 'payment_status')) {
                $table->string('payment_status', 20)->default('paid')->after('is_credit');
                $table->index('payment_status');
            }
            if (! Schema::hasColumn('sales', 'due_date')) {
                $table->date('due_date')->nullable()->after('payment_status');
                $table->index('due_date');
            }
            if (! Schema::hasColumn('sales', 'paid_amount')) {
                $table->decimal('paid_amount', 12, 2)->default(0.00)->after('due_date');
            }
            if (! Schema::hasColumn('sales', 'balance')) {
                $table->decimal('balance', 12, 2)->default(0.00)->after('paid_amount');
                $table->index('balance');
            }

            $table->index(['business_id', 'is_credit', 'status', 'balance'], 'idx_sales_credit_portfolio');
        });

        // Backfill seguro para ventas históricas existentes
        DB::table('sales')
            ->where('status', 'completed')
            ->update([
                'paid_amount' => DB::raw('total'),
                'balance' => 0.00,
                'payment_status' => 'paid',
                'is_credit' => false,
            ]);

        DB::table('sales')
            ->where('status', 'cancelled')
            ->update([
                'paid_amount' => 0.00,
                'balance' => 0.00,
                'payment_status' => 'pending',
                'is_credit' => false,
            ]);

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales ADD CONSTRAINT chk_sales_payment_status CHECK (payment_status IN ('paid', 'partial', 'pending'))");
            DB::statement('ALTER TABLE sales ADD CONSTRAINT chk_sales_paid_amount CHECK (paid_amount >= 0)');
            DB::statement('ALTER TABLE sales ADD CONSTRAINT chk_sales_balance CHECK (balance >= 0)');
        }

        Schema::table('customers', function (Blueprint $table) {
            if (! Schema::hasColumn('customers', 'credit_limit')) {
                $table->decimal('credit_limit', 12, 2)->nullable()->default(null)->after('is_active');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE customers ADD CONSTRAINT chk_customers_credit_limit CHECK (credit_limit IS NULL OR credit_limit >= 0)');
        }

        Schema::create('credit_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('receipt_number', 50);
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->decimal('cash_received', 12, 2)->nullable();
            $table->decimal('change_given', 12, 2)->nullable();
            $table->string('reference', 60)->nullable();
            $table->dateTime('payment_date');
            $table->string('status', 20)->default('completed');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'receipt_number'], 'credit_payments_business_receipt_unique');
            $table->index(['business_id', 'payment_date'], 'idx_credit_payments_business_date');
            $table->index(['business_id', 'customer_id', 'status'], 'idx_credit_payments_customer_status');
            $table->index(['sale_id', 'status'], 'idx_credit_payments_sale_status');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE credit_payments ADD CONSTRAINT chk_credit_payments_amount CHECK (amount > 0)');
            DB::statement('ALTER TABLE credit_payments ADD CONSTRAINT chk_credit_payments_cash_received CHECK (cash_received IS NULL OR cash_received >= amount)');
            DB::statement("ALTER TABLE credit_payments ADD CONSTRAINT chk_credit_payments_status CHECK (status IN ('completed', 'cancelled'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('credit_payments');

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE customers DROP CHECK chk_customers_credit_limit');
            DB::statement('ALTER TABLE sales DROP CHECK chk_sales_payment_status');
            DB::statement('ALTER TABLE sales DROP CHECK chk_sales_paid_amount');
            DB::statement('ALTER TABLE sales DROP CHECK chk_sales_balance');
        }

        Schema::table('customers', function (Blueprint $table) {
            if (Schema::hasColumn('customers', 'credit_limit')) {
                $table->dropColumn('credit_limit');
            }
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex('idx_sales_credit_portfolio');
            foreach (['is_credit', 'payment_status', 'due_date', 'balance'] as $idxCol) {
                if (Schema::hasColumn('sales', $idxCol)) {
                    $table->dropIndex([$idxCol]);
                }
            }
            $cols = array_filter(['is_credit', 'payment_status', 'due_date', 'paid_amount', 'balance'], fn ($c) => Schema::hasColumn('sales', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE sales MODIFY COLUMN payment_method ENUM('cash', 'transfer', 'card', 'other', 'mixed') NOT NULL DEFAULT 'cash'");
        }
    }
};
