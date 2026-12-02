<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Smart exchanges. The case stays a complaint (same timeline, costs, seller
 * adjustments, webhook routing, guest access); what the client chose and every
 * amount, frozen at request, live in exchange_requests.
 *
 * Additive only: no existing row changes. Exchanges filed before this release
 * keep exchange_flow NULL and finish on the old flow.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('complaints', 'exchange_flow')) {
            Schema::table('complaints', function (Blueprint $table) {
                $table->unsignedTinyInteger('exchange_flow')->nullable()->index();
            });
        }

        if (!Schema::hasTable('exchange_requests')) {
            Schema::create('exchange_requests', function (Blueprint $table) {
                $table->id();
                $table->foreignId('complaint_id')->unique()->constrained('complaints')->cascadeOnDelete();
                $table->unsignedBigInteger('order_id')->index();
                $table->unsignedBigInteger('order_item_id')->index();
                $table->unsignedBigInteger('seller_id')->nullable()->index();
                $table->unsignedBigInteger('seller_order_id')->nullable()->index();
                $table->unsignedInteger('quantity');
                $table->string('reason_type', 12);                      // client | seller_fault

                $table->unsignedBigInteger('old_product_id')->nullable();
                $table->unsignedBigInteger('old_variant_id')->nullable();
                $table->unsignedBigInteger('new_product_id')->index();
                $table->unsignedBigInteger('new_variant_id')->nullable()->index();
                $table->boolean('same_item')->default(false);
                $table->string('old_label', 255);
                $table->string('new_label', 255);
                $table->string('old_image_url', 500)->nullable();
                $table->string('new_image_url', 500)->nullable();
                $table->unsignedSmallInteger('new_preparation_days')->nullable();
                $table->string('parcel_size', 3);

                // What the client sees (same basis for both prices: price_basis)
                $table->string('price_basis', 10);                      // included | separate
                $table->decimal('paid_unit_price', 12, 3);
                $table->decimal('new_unit_price', 12, 3);
                $table->decimal('price_difference', 12, 3);             // for all units

                // Fees, frozen at request (the admin may adjust the client fee before approval)
                $table->decimal('default_fee', 12, 3);
                $table->decimal('client_fee', 12, 3);
                $table->decimal('intigo_cost', 12, 3);
                $table->boolean('fee_waived')->default(false);          // waived because the seller is at fault
                $table->string('fee_note', 500)->nullable();

                // The seller's share of the difference, credited when the exchange is done
                $table->decimal('seller_difference', 12, 3)->default(0);
                $table->decimal('commission_rate', 5, 2)->default(0);
                $table->decimal('commission_amount', 12, 3)->default(0);
                $table->string('commission_source', 30)->nullable();
                $table->unsignedBigInteger('commission_override_id')->nullable();
                $table->decimal('seller_credit', 12, 3)->default(0);

                $table->timestamp('stock_reserved_at')->nullable();
                $table->timestamp('stock_released_at')->nullable();
                $table->timestamp('old_item_restocked_at')->nullable();
                $table->timestamp('prepared_at')->nullable();
                $table->timestamp('credited_at')->nullable()->index();

                $table->timestamp('seller_problem_at')->nullable();
                $table->string('seller_problem_note', 500)->nullable();
                $table->string('slip_path', 255)->nullable();           // private disk
                $table->timestamp('slip_uploaded_at')->nullable();
                $table->timestamp('whatsapp_sent_at')->nullable();
                $table->unsignedSmallInteger('whatsapp_count')->default(0);
                $table->timestamps();
            });
        }

        if (!DB::table('platform_settings')->where('key', 'exchanges.settings')->exists()) {
            $defaults = config('exchanges.defaults');
            // Starts from what Intigo bills today for a size S exchange parcel
            $cost = Schema::hasColumn('delivery_size_rates', 'exchange_fee')
                ? DB::table('delivery_size_rates')->where('size', 'S')->value('exchange_fee')
                : null;
            if ($cost !== null && (float) $cost > 0) {
                $defaults['intigo_cost'] = number_format((float) $cost, 3, '.', '');
            }
            DB::table('platform_settings')->insert([
                'key' => 'exchanges.settings', 'value' => json_encode($defaults),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        DB::table('platform_settings')->where('key', 'exchanges.settings')->delete();
        Schema::dropIfExists('exchange_requests');
        if (Schema::hasColumn('complaints', 'exchange_flow')) {
            Schema::table('complaints', function (Blueprint $table) {
                $table->dropIndex(['exchange_flow']);
                $table->dropColumn('exchange_flow');
            });
        }
    }
};
