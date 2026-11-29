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
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('purchase_number', 50);
            $table->string('supplier_invoice_number', 60)->nullable();
            $table->dateTime('purchase_date')->index();
            $table->date('due_date')->nullable()->index();
            $table->boolean('is_credit')->default(false)->index();
            $table->string('cost_update_mode', 20)->default('weighted_average');
            $table->decimal('subtotal', 12, 2)->default(0.00);
            $table->decimal('tax_iva', 12, 2)->default(0.00);
            $table->decimal('total', 12, 2)->default(0.00);
            $table->decimal('paid_amount', 12, 2)->default(0.00);
            $table->decimal('balance', 12, 2)->default(0.00)->index();
            $table->string('payment_status', 20)->default('paid')->index();
            $table->string('status', 20)->default('completed')->index();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'purchase_number'], 'purchases_business_number_unique');
            $table->index(['business_id', 'supplier_id', 'supplier_invoice_number'], 'idx_purchases_supplier_invoice');
            $table->index(['business_id', 'status', 'payment_status', 'due_date'], 'idx_purchases_payables_status');
            $table->index(['business_id', 'purchase_date'], 'idx_purchases_business_date');
        });

        Schema::create('purchase_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('product_name', 255);
            $table->string('product_sku', 50)->nullable();
            $table->string('base_unit', 20)->default('unit');
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 14, 6);
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('base_amount', 12, 2)->default(0.00);
            $table->decimal('tax_amount', 12, 2)->default(0.00);
            $table->decimal('total_amount', 12, 2)->default(0.00);
            $table->decimal('previous_cost_price', 12, 2)->nullable();
            $table->decimal('new_cost_price', 12, 2)->nullable();
            $table->decimal('updated_sale_price', 12, 2)->nullable();
            $table->timestamps();
        });

        Schema::create('purchase_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('purchase_id')->constrained('purchases')->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('receipt_number', 50);
            $table->boolean('is_initial_payment')->default(false);
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->string('reference', 60)->nullable();
            $table->dateTime('payment_date')->index();
            $table->string('status', 20)->default('completed');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'receipt_number'], 'purchase_payments_business_receipt_unique');
            $table->index(['business_id', 'status', 'payment_date'], 'idx_purchase_payments_status_date');
            $table->index(['purchase_id', 'status'], 'idx_purchase_payments_purchase_status');
        });

        Schema::create('purchase_payment_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('purchase_payment_id')->constrained('purchase_payments')->cascadeOnDelete();
            $table->string('method', 20);
            $table->decimal('amount', 12, 2);
            $table->string('reference', 60)->nullable();
            $table->timestamps();

            $table->index(['business_id', 'method'], 'idx_purchase_payment_lines_business_method');
            $table->index('purchase_payment_id', 'idx_purchase_payment_lines_payment_id');
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            if (! Schema::hasColumn('inventory_movements', 'purchase_id')) {
                $table->foreignId('purchase_id')->nullable()->after('sale_id')->constrained('purchases')->nullOnDelete();
                $table->index('purchase_id', 'idx_inventory_movements_purchase_id');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE purchases ADD CONSTRAINT chk_purchases_cost_mode CHECK (cost_update_mode IN ('weighted_average', 'last_cost', 'keep_current'))");
            DB::statement('ALTER TABLE purchases ADD CONSTRAINT chk_purchases_tax_iva CHECK (tax_iva >= 0)');
            DB::statement('ALTER TABLE purchases ADD CONSTRAINT chk_purchases_total CHECK (total > 0)');
            DB::statement('ALTER TABLE purchases ADD CONSTRAINT chk_purchases_paid_amount CHECK (paid_amount >= 0)');
            DB::statement('ALTER TABLE purchases ADD CONSTRAINT chk_purchases_balance CHECK (balance >= 0)');
            DB::statement("ALTER TABLE purchases ADD CONSTRAINT chk_purchases_payment_status CHECK (payment_status IN ('paid', 'partial', 'pending'))");
            DB::statement("ALTER TABLE purchases ADD CONSTRAINT chk_purchases_status CHECK (status IN ('completed', 'cancelled'))");

            DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT chk_purchase_items_quantity CHECK (quantity > 0)');
            DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT chk_purchase_items_unit_cost CHECK (unit_cost >= 0)');
            DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT chk_purchase_items_tax_rate CHECK (tax_rate IN (0, 5, 19))');
            DB::statement('ALTER TABLE purchase_items ADD CONSTRAINT chk_purchase_items_tax_amount CHECK (tax_amount >= 0)');

            DB::statement('ALTER TABLE purchase_payments ADD CONSTRAINT chk_purchase_payments_amount CHECK (amount > 0)');
            DB::statement("ALTER TABLE purchase_payments ADD CONSTRAINT chk_purchase_payments_status CHECK (status IN ('completed', 'cancelled'))");

            DB::statement('ALTER TABLE purchase_payment_lines ADD CONSTRAINT chk_purchase_payment_lines_amount CHECK (amount > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_movements', 'purchase_id')) {
                $table->dropForeign(['purchase_id']);
                $table->dropIndex('idx_inventory_movements_purchase_id');
                $table->dropColumn('purchase_id');
            }
        });

        Schema::dropIfExists('purchase_payment_lines');
        Schema::dropIfExists('purchase_payments');
        Schema::dropIfExists('purchase_items');
        Schema::dropIfExists('purchases');
    }
};
