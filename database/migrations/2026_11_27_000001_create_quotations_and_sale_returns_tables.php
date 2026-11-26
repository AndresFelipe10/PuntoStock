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
        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->string('customer_name', 150);
            $table->string('customer_document', 30)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->string('quotation_number', 50);
            $table->dateTime('quotation_date');
            $table->date('valid_until')->index();
            $table->string('status', 20)->default('pending')->index();
            $table->foreignId('converted_sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->decimal('subtotal', 12, 2)->default(0.00);
            $table->decimal('discount', 12, 2)->default(0.00);
            $table->decimal('discount_percentage', 5, 2)->nullable();
            $table->decimal('tax_base', 12, 2)->default(0.00);
            $table->decimal('tax_iva', 12, 2)->default(0.00);
            $table->boolean('tax_included')->default(true);
            $table->decimal('total', 12, 2)->default(0.00);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'quotation_number'], 'quotations_business_number_unique');
            $table->index(['business_id', 'status', 'valid_until'], 'idx_quotations_business_status_valid');
        });

        Schema::create('quotation_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quotation_id')->constrained('quotations')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('product_name', 255);
            $table->string('product_sku', 50)->nullable();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('base_amount', 12, 2)->default(0.00);
            $table->decimal('tax_amount', 12, 2)->default(0.00);
            $table->timestamps();

            $table->index('quotation_id');
            $table->index('product_id');
        });

        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->restrictOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('return_number', 50);
            $table->string('type', 20)->default('return');
            $table->dateTime('return_date')->index();
            $table->string('reason', 255);
            $table->text('notes')->nullable();

            $table->decimal('returned_base', 12, 2)->default(0.00);
            $table->decimal('returned_tax_iva', 12, 2)->default(0.00);
            $table->decimal('returned_total', 12, 2)->default(0.00);

            $table->decimal('exchange_base', 12, 2)->default(0.00);
            $table->decimal('exchange_tax_iva', 12, 2)->default(0.00);
            $table->decimal('exchange_total', 12, 2)->default(0.00);

            $table->decimal('credit_offset_amount', 12, 2)->default(0.00);
            $table->decimal('refund_amount', 12, 2)->default(0.00);
            $table->string('refund_method', 20)->nullable();
            $table->decimal('additional_payment_amount', 12, 2)->default(0.00);
            $table->string('additional_payment_method', 20)->nullable();
            $table->decimal('additional_cash_received', 12, 2)->nullable();
            $table->decimal('additional_change_given', 12, 2)->nullable();

            $table->string('status', 20)->default('completed');
            $table->timestamps();

            $table->unique(['business_id', 'return_number'], 'sale_returns_business_number_unique');
            $table->index(['business_id', 'return_date'], 'idx_sale_returns_business_date');
            $table->index(['sale_id', 'status'], 'idx_sale_returns_sale_status');
        });

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
            $table->foreignId('sale_detail_id')->constrained('sale_details')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('base_amount', 12, 2)->default(0.00);
            $table->decimal('tax_amount', 12, 2)->default(0.00);
            $table->decimal('total_amount', 12, 2)->default(0.00);
            $table->boolean('restock_inventory')->default(true);
            $table->timestamps();

            $table->index('sale_return_id');
            $table->index('sale_detail_id');
            $table->index('product_id');
        });

        Schema::create('sale_return_exchange_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained('sale_returns')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->decimal('subtotal', 12, 2);
            $table->decimal('tax_rate', 5, 2)->default(0.00);
            $table->decimal('base_amount', 12, 2)->default(0.00);
            $table->decimal('tax_amount', 12, 2)->default(0.00);
            $table->decimal('total_amount', 12, 2)->default(0.00);
            $table->timestamps();

            $table->index('sale_return_id');
            $table->index('product_id');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE quotations ADD CONSTRAINT chk_quotations_status CHECK (status IN ('pending', 'converted', 'cancelled'))");
            DB::statement('ALTER TABLE quotations ADD CONSTRAINT chk_quotations_discount_pct CHECK (discount_percentage IS NULL OR (discount_percentage >= 0 AND discount_percentage <= 100))');
            DB::statement('ALTER TABLE quotations ADD CONSTRAINT chk_quotations_tax_iva CHECK (tax_iva >= 0)');

            DB::statement('ALTER TABLE quotation_items ADD CONSTRAINT chk_quotation_items_quantity CHECK (quantity > 0)');
            DB::statement('ALTER TABLE quotation_items ADD CONSTRAINT chk_quotation_items_tax_amount CHECK (tax_amount >= 0)');

            DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_type CHECK (type IN ('return', 'exchange'))");
            DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_returned_tax CHECK (returned_tax_iva >= 0)');
            DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_returned_total CHECK (returned_total > 0)');
            DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_credit_offset CHECK (credit_offset_amount >= 0)');
            DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_refund_amount CHECK (refund_amount >= 0)');
            DB::statement('ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_additional_amount CHECK (additional_payment_amount >= 0)');
            DB::statement("ALTER TABLE sale_returns ADD CONSTRAINT chk_sale_returns_status CHECK (status IN ('completed'))");

            DB::statement('ALTER TABLE sale_return_items ADD CONSTRAINT chk_sale_return_items_quantity CHECK (quantity > 0)');
            DB::statement('ALTER TABLE sale_return_exchange_items ADD CONSTRAINT chk_sale_return_exchange_items_quantity CHECK (quantity > 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sale_return_exchange_items DROP CHECK chk_sale_return_exchange_items_quantity');
            DB::statement('ALTER TABLE sale_return_items DROP CHECK chk_sale_return_items_quantity');

            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_type');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_returned_tax');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_returned_total');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_credit_offset');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_refund_amount');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_additional_amount');
            DB::statement('ALTER TABLE sale_returns DROP CHECK chk_sale_returns_status');

            DB::statement('ALTER TABLE quotation_items DROP CHECK chk_quotation_items_quantity');
            DB::statement('ALTER TABLE quotation_items DROP CHECK chk_quotation_items_tax_amount');

            DB::statement('ALTER TABLE quotations DROP CHECK chk_quotations_status');
            DB::statement('ALTER TABLE quotations DROP CHECK chk_quotations_discount_pct');
            DB::statement('ALTER TABLE quotations DROP CHECK chk_quotations_tax_iva');
        }

        Schema::dropIfExists('sale_return_exchange_items');
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
        Schema::dropIfExists('quotation_items');
        Schema::dropIfExists('quotations');
    }
};
