<?php

use App\Support\ParcelSize;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Guarantees the column default of products.parcel_size is S (ParcelSize::DEFAULT).
 * Changes the default only: no row is touched, so no displayed price moves.
 */
class SetProductsParcelSizeDefaultS extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            return;
        }
        DB::statement("ALTER TABLE products ALTER COLUMN parcel_size SET DEFAULT '" . ParcelSize::DEFAULT . "'");
    }

    public function down(): void
    {
        // The default was already S before this migration (2026_10_21_000001): nothing to restore.
    }
}
