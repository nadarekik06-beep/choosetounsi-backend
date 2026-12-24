<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Offre quantité": a better price for several units of the SAME product.
 * Additive only: two new tables and nullable columns. Existing orders and
 * packs are not touched.
 *
 *   quantity_offers       one live offer per product (checked under a product lock)
 *   quantity_offer_tiers  percent_unit: `value` % off ONE unit (the cheapest) of each
 *                         group of `quantity` (100 = free); total_price: `value` DT for
 *                         `quantity` units. parcel_size: the group's parcel when it is
 *                         bigger than the product's (null = the product's size).
 *   order_items           what the buyer got, frozen at checkout
 *   packs                 who created it (null = the seller, before this column)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quantity_offers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('seller_id')->constrained('users')->cascadeOnDelete();
            $table->string('preset', 20);                      // second_discount | third_free | quantity_price
            $table->boolean('is_active')->default(true);       // the seller's on/off switch
            $table->dateTime('starts_at')->nullable();         // UTC
            $table->dateTime('ends_at')->nullable();
            $table->dateTime('disabled_by_admin_at')->nullable();
            $table->string('created_by_role', 10)->default('seller');
            $table->unsignedBigInteger('created_by_id')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['product_id', 'is_active']);
            $table->index(['seller_id', 'deleted_at']);
        });

        Schema::create('quantity_offer_tiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('quantity_offer_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('quantity');
            $table->string('type', 12);                        // percent_unit | total_price
            $table->decimal('value', 10, 3);
            $table->string('parcel_size', 4)->nullable();
            $table->unique(['quantity_offer_id', 'quantity']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('quantity_offer_id')->nullable()->index();   // no FK: history outlives the offer
            $table->decimal('offer_discount_amount', 10, 3)->nullable();
            $table->json('offer_snapshot')->nullable();
        });

        Schema::table('packs', function (Blueprint $table) {
            $table->string('created_by_role', 10)->nullable();
            $table->unsignedBigInteger('created_by_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('packs', fn (Blueprint $table) => $table->dropColumn(['created_by_role', 'created_by_id']));
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex(['quantity_offer_id']);
            $table->dropColumn(['quantity_offer_id', 'offer_discount_amount', 'offer_snapshot']);
        });
        Schema::dropIfExists('quantity_offer_tiers');
        Schema::dropIfExists('quantity_offers');
    }
};
