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
        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'has_variants')) {
                $table->boolean('has_variants')->default(false)->after('is_active');
                $table->index('has_variants', 'idx_products_has_variants');
            }
        });

        Schema::create('product_variants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('business_id')->constrained('businesses')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('size_label', 30);
            $table->string('sku', 60);
            $table->decimal('stock', 12, 3)->default(0.000);
            $table->decimal('min_stock', 12, 3)->default(0.000);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['business_id', 'sku'], 'product_variants_biz_sku_unique');
            $table->unique(['product_id', 'size_label'], 'product_variants_prod_size_unique');
            $table->index(['business_id', 'product_id', 'is_active'], 'idx_product_variants_biz_prod_active');
            $table->index(['business_id', 'is_active', 'stock', 'min_stock'], 'idx_product_variants_stock_alerts');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE product_variants ADD CONSTRAINT chk_product_variants_stock CHECK (stock >= 0)');
            DB::statement('ALTER TABLE product_variants ADD CONSTRAINT chk_product_variants_min_stock CHECK (min_stock >= 0)');
        }

        Schema::table('sale_details', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_details', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_sale_details_variant_id');
            }
            if (! Schema::hasColumn('sale_details', 'variant_label')) {
                $table->string('variant_label', 50)->nullable()->after('product_variant_id');
            }
            if (! Schema::hasColumn('sale_details', 'product_sku')) {
                $table->string('product_sku', 60)->nullable()->after('variant_label');
            }
        });

        Schema::table('quotation_items', function (Blueprint $table) {
            if (! Schema::hasColumn('quotation_items', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_quotation_items_variant_id');
            }
            if (! Schema::hasColumn('quotation_items', 'variant_label')) {
                $table->string('variant_label', 50)->nullable()->after('product_variant_id');
            }
            if (Schema::hasColumn('quotation_items', 'product_sku')) {
                $table->string('product_sku', 60)->nullable()->change();
            }
        });

        Schema::table('sale_return_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_return_items', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_sale_return_items_variant_id');
            }
            if (! Schema::hasColumn('sale_return_items', 'variant_label')) {
                $table->string('variant_label', 50)->nullable()->after('product_variant_id');
            }
        });

        Schema::table('sale_return_exchange_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_return_exchange_items', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_sale_return_exchange_items_variant_id');
            }
            if (! Schema::hasColumn('sale_return_exchange_items', 'variant_label')) {
                $table->string('variant_label', 50)->nullable()->after('product_variant_id');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_items', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_purchase_items_variant_id');
            }
            if (! Schema::hasColumn('purchase_items', 'variant_label')) {
                $table->string('variant_label', 50)->nullable()->after('product_variant_id');
            }
            if (Schema::hasColumn('purchase_items', 'product_sku')) {
                $table->string('product_sku', 60)->nullable()->change();
            }
        });

        Schema::table('inventory_movements', function (Blueprint $table) {
            if (! Schema::hasColumn('inventory_movements', 'product_variant_id')) {
                $table->foreignId('product_variant_id')
                    ->nullable()
                    ->after('product_id')
                    ->constrained('product_variants')
                    ->nullOnDelete();
                $table->index('product_variant_id', 'idx_inventory_movements_variant_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('inventory_movements', function (Blueprint $table) {
            if (Schema::hasColumn('inventory_movements', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_inventory_movements_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_items', 'variant_label')) {
                $table->dropColumn('variant_label');
            }
            if (Schema::hasColumn('purchase_items', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_purchase_items_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        Schema::table('sale_return_exchange_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_return_exchange_items', 'variant_label')) {
                $table->dropColumn('variant_label');
            }
            if (Schema::hasColumn('sale_return_exchange_items', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_sale_return_exchange_items_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        Schema::table('sale_return_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_return_items', 'variant_label')) {
                $table->dropColumn('variant_label');
            }
            if (Schema::hasColumn('sale_return_items', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_sale_return_items_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        Schema::table('quotation_items', function (Blueprint $table) {
            if (Schema::hasColumn('quotation_items', 'variant_label')) {
                $table->dropColumn('variant_label');
            }
            if (Schema::hasColumn('quotation_items', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_quotation_items_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        Schema::table('sale_details', function (Blueprint $table) {
            if (Schema::hasColumn('sale_details', 'product_sku')) {
                $table->dropColumn('product_sku');
            }
            if (Schema::hasColumn('sale_details', 'variant_label')) {
                $table->dropColumn('variant_label');
            }
            if (Schema::hasColumn('sale_details', 'product_variant_id')) {
                $table->dropForeign(['product_variant_id']);
                $table->dropIndex('idx_sale_details_variant_id');
                $table->dropColumn('product_variant_id');
            }
        });

        if (DB::getDriverName() === 'mysql' && Schema::hasTable('product_variants')) {
            DB::statement('ALTER TABLE product_variants DROP CHECK chk_product_variants_min_stock');
            DB::statement('ALTER TABLE product_variants DROP CHECK chk_product_variants_stock');
        }

        Schema::dropIfExists('product_variants');

        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'has_variants')) {
                $table->dropIndex('idx_products_has_variants');
                $table->dropColumn('has_variants');
            }
        });
    }
};
