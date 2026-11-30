<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Stock taken for an order (and given back when it is cancelled) is linked to that order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->after('stock_item_id')->constrained()->nullOnDelete();
            $table->decimal('shortfall', 10, 2)->default(0)->after('quantity_after');
        });

        Schema::table('orders', function (Blueprint $table) {
            // Set while the order's materials are out of stock; cleared when they are given back.
            $table->timestamp('stock_taken_at')->nullable()->after('delivered_at');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('stock_taken_at');
        });
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_id');
            $table->dropColumn('shortfall');
        });
    }
};
