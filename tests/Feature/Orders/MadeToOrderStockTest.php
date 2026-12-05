<?php

namespace Tests\Feature\Orders;

use App\Models\Cart;
use App\Models\Category;
use App\Models\OrderItem;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\Subcategory;
use App\Models\User;
use App\Services\Orders\CheckoutGuard;
use App\Services\Orders\OrderStock;
use App\Support\GuestCheckout;
use App\Support\MadeToOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Intigo\IntigoTestHelpers;
use Tests\TestCase;

/**
 * "Sur commande" stock rules: listing without stock, buying with stock 0, no
 * stock movement either way, and normal products exactly as before.
 *
 * Run only this file:  php -d extension=gd vendor/bin/phpunit tests/Feature/Orders/MadeToOrderStockTest.php
 */
class MadeToOrderStockTest extends TestCase
{
    use DatabaseTransactions, IntigoTestHelpers;

    private string $cartToken;

    protected function setUp(): void
    {
        parent::setUp();
        $this->assertSame('choosetounsi_test', DB::connection()->getDatabaseName());
        $this->setUpIntigo();
        Notification::fake();
        Storage::fake('public');
        $this->app->instance(\App\Services\ProductTranslator::class, \Mockery::mock(\App\Services\ProductTranslator::class)->shouldIgnoreMissing());
        config(['guest_checkout.enabled' => true]);
        PlatformSetting::where('key', GuestCheckout::SETTING_KEY)->delete();
        PlatformSetting::flushCache();
        Cache::flush();
        $this->cartToken = Str::random(40);
    }

    private function mto(User $seller, int $stock = 0, int $days = 4): Product
    {
        $p = $this->product($seller, 40, false, $stock);
        $p->update(['is_made_to_order' => true, 'preparation_days' => $days]);
        return $p->fresh();
    }

    private function guest()
    {
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();
        return $this->withHeaders([GuestCheckout::CART_HEADER => $this->cartToken]);
    }

    private function sellerCreate(User $seller, array $override)
    {
        $s = Str::random(6);
        $category = Category::create(['name' => "Bags $s", 'name_ar' => "Bags $s", 'name_fr' => "Sacs $s", 'slug' => "bags-$s", 'is_active' => true]);
        $sub = Subcategory::create(['category_id' => $category->id, 'name' => "Handbags $s", 'name_ar' => "H $s", 'name_fr' => "Sacs $s", 'slug' => "handbags-$s", 'is_active' => true]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $body = array_filter($override + [
            'name' => 'Sac en perles nacrées ' . $s, 'short_description' => 'Sac à main en perles fait main, anse chaîne dorée',
            'price' => 45, 'category_id' => $category->id, 'subcategory_id' => $sub->id, 'parcel_size' => 'S',
            'image_manifest' => json_encode(['gallery' => [['upload' => 'g1']], 'color_groups' => []]),
            'uploads' => ['g1' => UploadedFile::fake()->createWithContent('p.png', $png . Str::random(8))],
        ], fn ($v) => $v !== null);
        Sanctum::actingAs($seller);
        return $this->post('/api/seller/products', $body, ['Accept' => 'application/json']);
    }

    public function test_seller_lists_a_made_to_order_product_without_stock(): void
    {
        $seller = $this->seller();
        $res = $this->sellerCreate($seller, ['is_made_to_order' => 1, 'preparation_days' => 3])->assertCreated();
        $p = Product::findOrFail($res->json('data.id'));
        $this->assertSame(0, (int) $p->stock);
        $this->assertTrue($p->isMadeToOrder());

        // The preparation time stays mandatory
        $this->sellerCreate($seller, ['is_made_to_order' => 1])->assertStatus(422)->assertJsonValidationErrors('preparation_days');
    }

    public function test_normal_product_still_needs_stock(): void
    {
        $seller = $this->seller();
        $this->sellerCreate($seller, [])->assertStatus(422)->assertJsonValidationErrors('stock');
        $this->sellerCreate($seller, ['stock' => 0])->assertStatus(422)->assertJsonValidationErrors('stock');

        $soldOut = $this->product($seller, 40, false, 0);
        $this->assertFalse($soldOut->isPurchasable(1));
        $this->guest()->postJson('/api/cart', ['product_id' => $soldOut->id, 'quantity' => 1])->assertStatus(422);
        $this->assertNotContains($soldOut->id, Product::inStock()->pluck('id')->all());
    }

    public function test_guest_orders_a_made_to_order_variant_with_stock_zero_and_cancel_gives_nothing_back(): void
    {
        $seller = $this->seller();
        $product = $this->mto($seller, 0, 4);
        $variant = ProductVariant::create(['product_id' => $product->id, 'sku' => 'V-' . Str::random(8), 'stock' => 0, 'is_active' => true]);

        $this->guest()->postJson('/api/cart', ['product_id' => $product->id, 'variant_id' => $variant->id, 'quantity' => 3])->assertOk();
        $line = $this->guest()->getJson('/api/cart')->assertOk()->json('data.items.0');
        $this->assertTrue($line['is_made_to_order']);
        $this->assertSame(4, $line['preparation_days']);

        $this->travel(CheckoutGuard::RECENT_SECONDS + 1)->seconds();
        $address = ['recipient_name' => 'Amel Guest', 'wilaya' => 'Tunis', 'delegation' => 'Bab Bhar',
            'address' => '5 rue de la Kasbah', 'postal_code' => '1000', 'phone' => '22333444'];
        $quote = $this->guest()->postJson('/api/checkout/quote', ['phone' => '22333444'])->assertOk()->json('data');
        $this->assertTrue($quote['parcels'][0]['lines'][0]['is_made_to_order']);
        $res = $this->guest()->postJson('/api/checkout', $address + ['payment_method' => 'cod', 'expected_total' => $quote['total']])
            ->assertCreated()->json();

        $item = OrderItem::where('order_id', $res['order_id'])->firstOrFail();
        $this->assertSame(4, $item->preparation_days);
        $this->assertSame(OrderStock::MADE_TO_ORDER, $item->stock_restored_reason);
        $this->assertSame([0, 0], [(int) $variant->fresh()->stock, (int) $product->fresh()->stock]);

        $track = $this->guest()->getJson('/api/orders/track/' . $res['tracking_token'])->assertOk();
        $this->assertTrue($track->json('data.parcels.0.items.0.is_made_to_order'));

        $this->as($this->admin)->patchJson("/api/admin/orders/{$res['order_id']}/confirm-order", ['action' => 'cancelled', 'admin_note' => 'test'])->assertOk();
        $this->assertSame([0, 0], [(int) $variant->fresh()->stock, (int) $product->fresh()->stock]);
    }

    public function test_made_to_order_quantity_is_capped_per_line_not_by_stock(): void
    {
        $product = $this->mto($this->seller());
        $this->guest()->postJson('/api/cart', ['product_id' => $product->id, 'quantity' => MadeToOrder::MAX_PER_LINE])->assertOk();
        $this->guest()->postJson('/api/cart', ['product_id' => $product->id, 'quantity' => 1])->assertStatus(422);
        $id = Cart::where('guest_token', $this->cartToken)->value('id');
        $this->guest()->putJson("/api/cart/{$id}", ['quantity' => 2])->assertOk();
        $this->assertSame(2, (int) Cart::find($id)->quantity);
    }

    public function test_listings_and_alerts_ignore_the_stock_of_a_made_to_order_product(): void
    {
        $seller = $this->seller();
        $product = $this->mto($seller);

        $this->assertContains($product->id, Product::inStock()->pluck('id')->all());
        $card = $this->postJson('/api/products/by-ids', ['ids' => [$product->id]])->assertOk()->json('products.0');
        $this->assertSame([true, 4], [$card['is_made_to_order'], $card['preparation_days']]);
        $this->assertFalse($product->isOutOfStock());
        $this->assertNull($product->fresh()->last_out_of_stock_notified_at);
        Sanctum::actingAs($seller);
        $this->assertSame(0, $this->getJson('/api/seller/products/stats')->assertOk()->json('data.out_of_stock'));
    }
}
