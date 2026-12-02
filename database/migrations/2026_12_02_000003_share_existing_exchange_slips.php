<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The seller ships an exchange parcel with its bordereau, like a normal order:
 * slips already attached become shared. (New attachments are shared unless the
 * admin unticks the box.)
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('exchange_requests', 'slip_shared')) {
            DB::table('exchange_requests')->whereNotNull('slip_path')->update(['slip_shared' => true]);
        }
    }

    public function down(): void
    {
        // Which ones were private before is not known: nothing to undo
    }
};
