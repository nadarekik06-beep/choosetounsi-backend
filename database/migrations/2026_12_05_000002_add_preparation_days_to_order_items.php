<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Sur commande" frozen on the order line at checkout: the preparation time the
 * buyer was shown. NULL = a normal line (and every order placed before this column).
 * Additive: nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedTinyInteger('preparation_days')->nullable()->after('stock_restored_reason');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('preparation_days');
        });
    }
};
