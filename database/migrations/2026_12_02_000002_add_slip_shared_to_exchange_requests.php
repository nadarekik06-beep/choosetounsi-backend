<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A slip attached by the admin reaches the seller only when the admin shares it (client privacy). */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('exchange_requests', 'slip_shared')) {
            Schema::table('exchange_requests', function (Blueprint $table) {
                $table->boolean('slip_shared')->default(false)->after('slip_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('exchange_requests', 'slip_shared')) {
            Schema::table('exchange_requests', fn (Blueprint $table) => $table->dropColumn('slip_shared'));
        }
    }
};
