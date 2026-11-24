<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('restaurant_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('restaurant_order_items', 'stock_deducted')) {
                $table->boolean('stock_deducted')->default(false)->after('printed_to_kitchen');
            }
            if (! Schema::hasColumn('restaurant_order_items', 'deducted_stock_payload')) {
                $table->json('deducted_stock_payload')->nullable()->after('stock_deducted');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('restaurant_order_items', function (Blueprint $table) {
            if (Schema::hasColumn('restaurant_order_items', 'deducted_stock_payload')) {
                $table->dropColumn('deducted_stock_payload');
            }
            if (Schema::hasColumn('restaurant_order_items', 'stock_deducted')) {
                $table->dropColumn('stock_deducted');
            }
        });
    }
};
