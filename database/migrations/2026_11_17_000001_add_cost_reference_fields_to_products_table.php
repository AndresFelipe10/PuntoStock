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
            $table->decimal('cost_per_unit', 14, 6)->nullable()->after('cost_price');
            $table->decimal('cost_reference_qty', 12, 3)->default(1)->after('cost_per_unit');
            $table->string('cost_reference_label', 50)->nullable()->after('cost_reference_qty');
        });

        // Backfill seguro para registros existentes
        DB::statement("
            UPDATE products 
            SET cost_reference_qty = CASE 
                WHEN product_type = 'raw_material' AND base_unit IN ('gram', 'milliliter') AND COALESCE(initial_stock, stock, 0) > 0 
                    THEN COALESCE(initial_stock, stock)
                ELSE 1 
            END,
            cost_per_unit = CASE 
                WHEN product_type = 'raw_material' AND base_unit IN ('gram', 'milliliter') AND COALESCE(initial_stock, stock, 0) > 0 
                    THEN ROUND(cost_price / COALESCE(initial_stock, stock), 6)
                ELSE cost_price 
            END,
            cost_reference_label = CASE 
                WHEN product_type = 'raw_material' AND base_unit = 'gram' AND COALESCE(initial_stock, stock, 0) = 500 THEN '500 g (1 Libra)'
                WHEN product_type = 'raw_material' AND base_unit = 'gram' AND COALESCE(initial_stock, stock, 0) = 1000 THEN '1.000 g (1 Kilo)'
                WHEN product_type = 'raw_material' AND base_unit = 'milliliter' AND COALESCE(initial_stock, stock, 0) = 1000 THEN '1.000 ml (1 Litro)'
                WHEN product_type = 'raw_material' AND base_unit = 'milliliter' AND COALESCE(initial_stock, stock, 0) = 500 THEN '500 ml (1/2 Litro)'
                WHEN product_type = 'raw_material' AND base_unit = 'unit' THEN '1 und'
                ELSE NULL 
            END
            WHERE cost_per_unit IS NULL
        ");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['cost_per_unit', 'cost_reference_qty', 'cost_reference_label']);
        });
    }
};
