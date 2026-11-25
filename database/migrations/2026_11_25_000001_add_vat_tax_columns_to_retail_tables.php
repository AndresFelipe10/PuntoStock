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
        Schema::table('businesses', function (Blueprint $table) {
            if (! Schema::hasColumn('businesses', 'tax_enabled')) {
                $table->boolean('tax_enabled')->default(false)->after('business_type');
            }
            if (! Schema::hasColumn('businesses', 'default_tax_rate')) {
                $table->decimal('default_tax_rate', 5, 2)->default(19.00)->after('tax_enabled');
            }
            if (! Schema::hasColumn('businesses', 'tax_included')) {
                $table->boolean('tax_included')->default(true)->after('default_tax_rate');
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (! Schema::hasColumn('products', 'tax_rate')) {
                $table->decimal('tax_rate', 5, 2)->nullable()->default(null)->after('sale_price');
            }
        });

        Schema::table('sales', function (Blueprint $table) {
            if (! Schema::hasColumn('sales', 'tax_base')) {
                $table->decimal('tax_base', 12, 2)->default(0.00)->after('tax_inc');
            }
            if (! Schema::hasColumn('sales', 'tax_iva')) {
                $table->decimal('tax_iva', 12, 2)->default(0.00)->after('tax_base');
            }
            if (! Schema::hasColumn('sales', 'tax_included')) {
                $table->boolean('tax_included')->default(true)->after('tax_iva');
            }
        });

        Schema::table('sale_details', function (Blueprint $table) {
            if (! Schema::hasColumn('sale_details', 'tax_rate')) {
                $table->decimal('tax_rate', 5, 2)->default(0.00)->after('subtotal');
            }
            if (! Schema::hasColumn('sale_details', 'base_amount')) {
                $table->decimal('base_amount', 12, 2)->default(0.00)->after('tax_rate');
            }
            if (! Schema::hasColumn('sale_details', 'tax_amount')) {
                $table->decimal('tax_amount', 12, 2)->default(0.00)->after('base_amount');
            }
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE businesses ADD CONSTRAINT chk_businesses_default_tax_rate CHECK (default_tax_rate IN (0, 5, 19))');
            DB::statement('ALTER TABLE products ADD CONSTRAINT chk_products_tax_rate CHECK (tax_rate IS NULL OR tax_rate IN (0, 5, 19))');
            DB::statement('ALTER TABLE sales ADD CONSTRAINT chk_sales_tax_iva CHECK (tax_iva >= 0)');
            DB::statement('ALTER TABLE sale_details ADD CONSTRAINT chk_sale_details_tax_amount CHECK (tax_amount >= 0)');
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE businesses DROP CHECK chk_businesses_default_tax_rate');
            DB::statement('ALTER TABLE products DROP CHECK chk_products_tax_rate');
            DB::statement('ALTER TABLE sales DROP CHECK chk_sales_tax_iva');
            DB::statement('ALTER TABLE sale_details DROP CHECK chk_sale_details_tax_amount');
        }

        Schema::table('sale_details', function (Blueprint $table) {
            $cols = array_filter(['tax_rate', 'base_amount', 'tax_amount'], fn ($c) => Schema::hasColumn('sale_details', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('sales', function (Blueprint $table) {
            $cols = array_filter(['tax_base', 'tax_iva', 'tax_included'], fn ($c) => Schema::hasColumn('sales', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });

        Schema::table('products', function (Blueprint $table) {
            if (Schema::hasColumn('products', 'tax_rate')) {
                $table->dropColumn('tax_rate');
            }
        });

        Schema::table('businesses', function (Blueprint $table) {
            $cols = array_filter(['tax_enabled', 'default_tax_rate', 'tax_included'], fn ($c) => Schema::hasColumn('businesses', $c));
            if ($cols) {
                $table->dropColumn($cols);
            }
        });
    }
};
