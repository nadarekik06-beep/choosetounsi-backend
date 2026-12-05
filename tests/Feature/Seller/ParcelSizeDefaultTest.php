<?php

namespace Tests\Feature\Seller;

use App\Models\Category;
use App\Models\Product;
use App\Services\Pricing\PricingService;
use App\Services\ProductImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Intigo\IntigoTestHelpers;
use Tests\TestCase;

/**
 * Parcel size: a product saved without one is S (ParcelSize::DEFAULT), its price
 * includes the S fee and Intigo receives S; a saved size survives edits.
 */
class ParcelSizeDefaultTest extends TestCase
{
    use DatabaseTransactions, IntigoTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIntigo();
        Storage::fake('public');
        Cache::flush();
        ProductImages::flush();
        $this->app->instance(\App\Services\ProductTranslator::class, \Mockery::mock(\App\Services\ProductTranslator::class)->shouldIgnoreMissing());
        $this->setSizeFees(['S' => [9, 9, 4, 9], 'L' => [11, 11, 4, 11], 'XL' => [17, 17, 4, 17]]);
    }

    private function createAsSeller($seller, array $extra = []): Product
    {
        $r = Str::random(6);
        $category = Category::create(['name' => "C $r", 'name_ar' => "C $r", 'name_fr' => "C $r", 'slug' => "c-$r", 'is_active' => true]);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        $res = $this->as($seller)->post('/api/seller/products', $extra + [
            'name'              => "Lampe $r",
            'short_description' => 'Lampe de bureau en bois, lumière chaude',
            'price'             => 25,
            'stock'             => 4,
            'category_id'       => $category->id,
            'image_manifest'    => json_encode(['gallery' => [['upload' => 'g1']], 'color_groups' => []]),
            'uploads'           => ['g1' => UploadedFile::fake()->createWithContent('p.png', $png . Str::random(8))],
        ], ['Accept' => 'application/json']);
        $res->assertCreated();
        return Product::findOrFail($res->json('data.id'));
    }

    public function test_product_sent_without_a_size_is_s_in_price_and_at_intigo(): void
    {
        $seller  = $this->sellerWithPickup();
        $product = $this->createAsSeller($seller);

        $this->assertSame('S', $product->parcel_size);
        $this->assertNull($product->parcel_size_confirmed_at);
        $this->assertEquals(34, app(PricingService::class)->display($product->price, $product));

        $product->update(['is_approved' => true, 'is_active' => true]);
        $this->addToCart($product);
        [, $orderId] = $this->placeAndConfirm();
        $so = $this->parcel($orderId, $seller);
        $this->assertSame('S', $so->parcel_size);
        $this->assertEquals(34, (float) $so->cod_amount);

        $this->prepare($so, $seller);
        $this->assertSame(1, $this->sentPayload($so)['package_size']);   // 1 = S
    }

    public function test_an_empty_size_is_saved_as_s(): void
    {
        $product = $this->createAsSeller($this->sellerWithPickup(), ['parcel_size' => '']);
        $this->assertSame('S', $product->parcel_size);
    }

    public function test_a_chosen_size_is_kept_and_an_invalid_one_refused(): void
    {
        $seller  = $this->sellerWithPickup();
        $product = $this->createAsSeller($seller, ['parcel_size' => 'L']);
        $this->assertSame('L', $product->parcel_size);
        $this->assertNotNull($product->parcel_size_confirmed_at);

        $this->as($seller)->postJson("/api/seller/products/{$product->id}", ['parcel_size' => 'M'])->assertStatus(422);
    }

    public function test_editing_an_l_product_keeps_l(): void
    {
        $seller  = $this->sellerWithPickup();
        $product = $this->createAsSeller($seller, ['parcel_size' => 'L']);

        // Without the field, then resent as the edit form does
        $this->as($seller)->postJson("/api/seller/products/{$product->id}", ['name' => 'Renamed lamp'])->assertOk();
        $this->assertSame('L', $product->refresh()->parcel_size);
        $this->as($seller)->postJson("/api/seller/products/{$product->id}", ['parcel_size' => 'L', 'stock' => 7])->assertOk();
        $this->assertSame('L', $product->refresh()->parcel_size);
        $this->assertEquals(36, app(PricingService::class)->display($product->price, $product));
    }

    public function test_the_column_default_is_s(): void
    {
        $column = DB::selectOne("SHOW COLUMNS FROM products LIKE 'parcel_size'");
        $this->assertSame('S', $column->Default);
    }
}
