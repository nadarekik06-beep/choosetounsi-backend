<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional admin photo for a subcategory ("Custom image — leave empty for automatic").
 * categories.image already exists. Both stay NULL by default: storefront tiles then use the
 * automatic product photo (App\Services\Catalog\CategoryImages). Nothing is backfilled.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('subcategories', 'image')) {
            Schema::table('subcategories', function (Blueprint $table) {
                $table->string('image', 500)->nullable()->after('icon');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('subcategories', 'image')) {
            Schema::table('subcategories', function (Blueprint $table) {
                $table->dropColumn('image');
            });
        }
    }
};
