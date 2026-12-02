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
        if (! Schema::hasTable('product_variants')) {
            return;
        }

        // En MySQL 8.4 creamos primero el índice no único (business_id, sku) para preservar
        // soporte de FK sobre business_id y consultas indexadas antes de retirar la restricción única.
        Schema::table('product_variants', function (Blueprint $table) {
            if (! Schema::hasIndex('product_variants', 'product_variants_biz_sku_idx')) {
                $table->index(['business_id', 'sku'], 'product_variants_biz_sku_idx');
            }

            if (Schema::hasIndex('product_variants', 'product_variants_biz_sku_unique')) {
                $table->dropUnique('product_variants_biz_sku_unique');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasTable('product_variants')) {
            return;
        }

        $hasDuplicates = DB::table('product_variants')
            ->select('business_id', 'sku')
            ->groupBy('business_id', 'sku')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if (! $hasDuplicates && ! Schema::hasIndex('product_variants', 'product_variants_biz_sku_unique')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->unique(['business_id', 'sku'], 'product_variants_biz_sku_unique');
            });
        }

        if (Schema::hasIndex('product_variants', 'product_variants_biz_sku_idx')) {
            Schema::table('product_variants', function (Blueprint $table) {
                $table->dropIndex('product_variants_biz_sku_idx');
            });
        }
    }
};
