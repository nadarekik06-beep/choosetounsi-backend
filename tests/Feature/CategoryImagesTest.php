<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Subcategory;
use App\Services\Catalog\CategoryImages;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use App\Models\User;
use Tests\TestCase;

/**
 * Automatic category / subcategory photos: best-selling → most viewed → newest product,
 * visible products with an existing main image only, admin custom image first.
 *
 * Run only this file:  php vendor/bin/phpunit tests/Feature/CategoryImagesTest.php
 */
class CategoryImagesTest extends TestCase
{
    use DatabaseTransactions;

    private Category $cat;
    private Subcategory $sub;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');

        $this->cat = Category::create(['name' => 'Img Cat ' . Str::random(5), 'name_ar' => 'x', 'slug' => 'img-cat-' . Str::random(6), 'is_active' => true]);
        $this->sub = Subcategory::create(['category_id' => $this->cat->id, 'name' => 'Img Sub', 'slug' => 'img-sub-' . Str::random(6), 'is_active' => true]);
    }

    private function product(string $img, array $over = []): int
    {
        $id = DB::table('products')->insertGetId(array_merge([
            'name' => 'P ' . Str::random(6), 'slug' => 'p-' . Str::random(10), 'price' => 10,
            'category_id' => $this->cat->id, 'subcategory_id' => $this->sub->id,
            'is_active' => true, 'is_approved' => true, 'views' => 0, 'stock' => 5,
            'created_at' => now(), 'updated_at' => now(),
        ], $over));
        if ($img !== '') {
            Storage::disk('public')->put($img, 'x');
            DB::table('product_images')->insert(['product_id' => $id, 'image_path' => $img, 'is_primary' => true, 'order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        } else {
            DB::table('product_images')->insert(['product_id' => $id, 'image_path' => 'products/missing-' . Str::random(5) . '.jpg', 'is_primary' => true, 'order' => 0, 'created_at' => now(), 'updated_at' => now()]);
        }
        return $id;
    }

    private function sell(int $productId, int $qty, string $status = 'delivered', int $returned = 0): void
    {
        $orderId = DB::table('orders')->insertGetId(['order_number' => 'T' . Str::random(8), 'total_amount' => 10, 'created_at' => now(), 'updated_at' => now()]);
        $soId    = DB::table('seller_orders')->insertGetId(['order_id' => $orderId, 'status' => $status, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('order_items')->insert([
            'order_id' => $orderId, 'seller_order_id' => $soId, 'product_id' => $productId,
            'quantity' => $qty, 'returned_quantity' => $returned, 'price' => 10, 'total' => 10 * $qty,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function catPath(): ?string
    {
        return app(CategoryImages::class)->refresh()['categories'][$this->cat->id]['path'] ?? null;
    }

    public function test_best_seller_wins_over_views_and_newest(): void
    {
        $this->product('products/newest.jpg');
        $this->product('products/viewed.jpg', ['views' => 500]);
        $best = $this->product('products/best.jpg');
        $this->sell($best, 3);

        $this->assertSame('products/best.jpg', $this->catPath());
    }

    public function test_returned_units_and_undelivered_orders_do_not_count(): void
    {
        $a = $this->product('products/a.jpg', ['views' => 1]);
        $b = $this->product('products/b.jpg');
        $this->sell($a, 2, 'delivered', 2);   // all returned → 0 sold
        $this->sell($b, 9, 'pending');        // not delivered
        $this->assertSame('products/a.jpg', $this->catPath()); // falls to most viewed
    }

    public function test_most_viewed_then_newest(): void
    {
        $this->product('products/old.jpg');
        $this->product('products/popular.jpg', ['views' => 40]);
        $this->assertSame('products/popular.jpg', $this->catPath());

        // equal sales and views: the newest product wins
        DB::table('products')->where('category_id', $this->cat->id)->update(['views' => 0]);
        $this->product('products/latest.jpg');
        $this->assertSame('products/latest.jpg', $this->catPath());
    }

    public function test_sold_out_best_seller_is_skipped_for_an_available_product(): void
    {
        $soldOut = $this->product('products/soldout.jpg', ['stock' => 0, 'views' => 900]);
        $this->sell($soldOut, 40);
        $this->product('products/available.jpg');

        $this->assertSame('products/available.jpg', $this->catPath());
    }

    public function test_made_to_order_with_zero_stock_counts_as_available(): void
    {
        $this->sell($this->product('products/soldout.jpg', ['stock' => 0]), 40);
        $mto = $this->product('products/mto.jpg', ['stock' => 0, 'is_made_to_order' => true]);
        $this->sell($mto, 1);

        $this->assertSame('products/mto.jpg', $this->catPath());
    }

    public function test_falls_back_to_sold_out_when_nothing_is_available(): void
    {
        $this->product('products/so-new.jpg', ['stock' => 0]);
        $best = $this->product('products/so-best.jpg', ['stock' => 0]);
        $this->sell($best, 5);

        $this->assertSame('products/so-best.jpg', $this->catPath());          // category tile
        $data = app(CategoryImages::class)->refresh();
        $this->assertSame('products/so-best.jpg', $data['subcategories'][$this->sub->id]['path']);
    }

    public function test_hidden_products_and_missing_files_are_skipped(): void
    {
        $good = $this->product('products/good.jpg');
        $this->sell($this->product('products/inactive.jpg', ['is_active' => false]), 50);
        $this->sell($this->product('products/pending.jpg', ['is_approved' => false]), 50);
        $this->sell($this->product('products/deleted.jpg', ['deleted_at' => now()]), 50);
        $this->sell($this->product(''), 50);   // best seller, but its file does not exist

        $this->assertSame('products/good.jpg', $this->catPath());
        $this->assertGreaterThan(0, $good);
    }

    public function test_admin_image_overrides_and_missing_override_is_ignored(): void
    {
        $this->product('products/auto.jpg');
        Storage::disk('public')->put('category-images/custom.jpg', 'x');
        $this->cat->update(['image' => 'category-images/custom.jpg']);

        $this->assertSame('category-images/custom.jpg', $this->catPath());
        $this->assertSame('admin', app(CategoryImages::class)->refresh()['categories'][$this->cat->id]['source']);
        $this->assertSame('products/auto.jpg', app(CategoryImages::class)->refresh()['categories'][$this->cat->id]['auto']);

        $this->cat->update(['image' => 'category-images/gone.jpg']);
        $this->assertSame('products/auto.jpg', $this->catPath());
    }

    public function test_empty_category_has_no_image_and_subcategory_is_resolved(): void
    {
        $this->assertNull($this->catPath());

        $this->product('products/s.jpg');
        $data = app(CategoryImages::class)->refresh();
        $this->assertSame('products/s.jpg', $data['subcategories'][$this->sub->id]['path']);
        $this->assertSame('product', $data['subcategories'][$this->sub->id]['source']);
    }

    public function test_api_exposes_image_url_and_tree(): void
    {
        $this->product('products/api.jpg');
        app(CategoryImages::class)->refresh();

        $row = collect($this->getJson('/api/categories')->assertOk()->json('data'))->firstWhere('id', $this->cat->id);
        $this->assertStringContainsString('products/api.jpg', $row['image_url']);
        $this->assertSame('product', $row['image_source']);

        $tree = collect($this->getJson('/api/categories/tree')->assertOk()->json('data'))->firstWhere('id', $this->cat->id);
        $this->assertSame(1, $tree['product_count']);
        $this->assertSame($this->sub->id, $tree['subcategories'][0]['id']);
        $this->assertStringContainsString('products/api.jpg', $tree['subcategories'][0]['image_url']);
    }

    public function test_admin_can_upload_and_remove_a_custom_image(): void
    {
        $this->product('products/auto.jpg');
        Sanctum::actingAs(User::create([
            'name' => 'Img Admin', 'email' => 'img_' . Str::random(8) . '@test.local',
            'password' => bcrypt('secret-password'), 'role' => 'admin', 'is_active' => true,
        ]));

        $res = $this->postJson("/api/admin/categories/{$this->cat->id}/image", ['image' => UploadedFile::fake()->image('c.jpg', 200, 200)])
            ->assertOk();
        $this->assertNotNull($res->json('data.custom_image_url'));
        $this->assertNotNull($res->json('data.auto_image_url'));
        $this->assertStringContainsString('category-images/', app(CategoryImages::class)->all()['categories'][$this->cat->id]['path']);

        $this->deleteJson("/api/admin/categories/{$this->cat->id}/image")->assertOk()->assertJsonPath('data.custom_image_url', null);
        $this->assertSame('products/auto.jpg', app(CategoryImages::class)->all()['categories'][$this->cat->id]['path']);

        $this->postJson("/api/admin/subcategories/{$this->sub->id}/image", ['image' => UploadedFile::fake()->create('x.pdf', 10)])
            ->assertStatus(422);

        $this->postJson("/api/admin/subcategories/{$this->sub->id}/image", ['image' => UploadedFile::fake()->image('s.png', 100, 100)])->assertOk();
        $this->assertSame('admin', app(CategoryImages::class)->all()['subcategories'][$this->sub->id]['source']);
    }
}
