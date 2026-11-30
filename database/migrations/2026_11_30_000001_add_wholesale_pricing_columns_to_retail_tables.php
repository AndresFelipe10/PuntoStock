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
            if (! Schema::hasColumn('products', 'wholesale_price')) {
                $table->decimal('wholesale_price', 12, 2)->nullable()->default(null)->after('sale_price');
            }
            if (! Schema::hasColumn('products', 'wholesale_min_qty')) {
                $table->decimal('wholesale_min_qty', 12, 3)->nullable()->default(null)->after('wholesale_price');
            }
        });

        Schema::table('sale_details', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_details', 'price_type')) {
                $table->string('price_type', 20)->default('retail')->after('unit_price');
            }
        });

        Schema::table('quotation_items', function (Blueprint $table) {
            if (! Schema::hasColumn('quotation_items', 'price_type')) {
                $table->string('price_type', 20)->default('retail')->after('unit_price');
            }
        });

        Schema::table('sale_return_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_return_items', 'price_type')) {
                $table->string('price_type', 20)->default('retail')->after('unit_price');
            }
        });

        Schema::table('sale_return_exchange_items', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_return_exchange_items', 'price_type')) {
                $table->string('price_type', 20)->default('retail')->after('unit_price');
            }
        });

        Schema::table('purchase_items', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_items', 'updated_wholesale_price')) {
                $table->decimal('updated_wholesale_price', 12, 2)->nullable()->default(null)->after('updated_sale_price');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE products ADD CONSTRAINT chk_products_wholesale_price CHECK (wholesale_price IS NULL OR wholesale_price > 0)');
            DB::statement('ALTER TABLE products ADD CONSTRAINT chk_products_wholesale_min_qty CHECK (wholesale_min_qty IS NULL OR wholesale_min_qty >= 2)');
            DB::statement("ALTER TABLE sale_details ADD CONSTRAINT chk_sale_details_price_type CHECK (price_type IN ('retail', 'wholesale'))");
            DB::statement("ALTER TABLE quotation_items ADD CONSTRAINT chk_quotation_items_price_type CHECK (price_type IN ('retail', 'wholesale'))");
            DB::statement("ALTER TABLE sale_return_items ADD CONSTRAINT chk_sale_return_items_price_type CHECK (price_type IN ('retail', 'wholesale'))");
            DB::statement("ALTER TABLE sale_return_exchange_items ADD CONSTRAINT chk_sale_return_exchange_items_price_type CHECK (price_type IN ('retail', 'wholesale'))");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE sale_return_exchange_items DROP CHECK chk_sale_return_exchange_items_price_type');
            DB::statement('ALTER TABLE sale_return_items DROP CHECK chk_sale_return_items_price_type');
            DB::statement('ALTER TABLE quotation_items DROP CHECK chk_quotation_items_price_type');
            DB::statement('ALTER TABLE sale_details DROP CHECK chk_sale_details_price_type');
            DB::statement('ALTER TABLE products DROP CHECK chk_products_wholesale_min_qty');
            DB::statement('ALTER TABLE products DROP CHECK chk_products_wholesale_price');
        }

        Schema::table('purchase_items', function (Blueprint $table) {
            if (Schema::hasColumn('purchase_items', 'updated_wholesale_price')) {
                $table->dropColumn('updated_wholesale_price');
            }
        });

        Schema::table('sale_return_exchange_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_return_exchange_items', 'price_type')) {
                $table->dropColumn('price_type');
            }
        });

        Schema::table('sale_return_items', function (Blueprint $table) {
            if (Schema::hasColumn('sale_return_items', 'price_type')) {
                $table->dropColumn('price_type');
            }
        });

        Schema::table('quotation_items', function (Blueprint $table) {
            if (Schema::hasColumn('quotation_items', 'price_type')) {
                $table->dropColumn('price_type');
            }
        });

        Schema::table('sale_details', function (Blueprint $table) {
            if (Schema::hasColumn('sale_details', 'price_type')) {
                $table->dropColumn('price_type');
            }
        });

        Schema::table('products', function (Blueprint $table) {
            $cols = array_filter(['wholesale_price', 'wholesale_min_qty'], fn ($c) => Schema::hasColumn('products', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
