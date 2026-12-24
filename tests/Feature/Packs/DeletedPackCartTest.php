<?php

namespace Tests\Feature\Packs;

use App\Models\Pack;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Discounts\DiscountTestHelpers;
use Tests\TestCase;

/**
 * A pack deleted while it sits in a cart leaves a row with no product and no
 * pack (carts.pack_id is nullOnDelete): the cart must keep working and say so.
 */
class DeletedPackCartTest extends TestCase
{
    use DatabaseTransactions, DiscountTestHelpers;

    private User $shop;
    private Product $kept;
    private Pack $bundle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpDiscounts();
        $this->shop = $this->seller();
        $this->kept = $this->product($this->shop, 25);
        $inPack = $this->product($this->shop, 30);
        $this->bundle = $this->pack($this->shop, 25, [[$inPack, 1]]);
    }

    private function fillCartThenDeletePack(): void
    {
        $this->addPack($this->bundle, 1);
        $this->as($this->customer)->postJson('/api/cart', ['product_id' => $this->kept->id])->assertOk();
        $this->as($this->admin)->deleteJson("/api/admin/packs/{$this->bundle->id}")->assertOk();
    }

    public function test_cart_still_loads_and_says_the_pack_is_gone(): void
    {
        $name = $this->bundle->name;
        $this->fillCartThenDeletePack();

        $data = $this->as($this->customer)->getJson('/api/cart')->assertOk()->json('data');

        $this->assertSame([$this->kept->id], array_column($data['items'], 'product_id'));
        $this->assertSame([$name], $data['removed_packs']);
        $this->assertSame(1, DB::table('carts')->where('user_id', $this->customer->id)->count());
        // Told once only
        $this->assertSame([], $this->as($this->customer)->getJson('/api/cart')->json('data.removed_packs'));
    }

    public function test_checkout_before_reloading_the_cart_is_refused_with_a_clear_message(): void
    {
        $this->fillCartThenDeletePack();

        $this->as($this->customer)->postJson('/api/checkout/quote', [])
            ->assertStatus(422)
            ->assertJsonPath('message', __('messages.checkout.pack_unavailable', ['pack' => $this->bundle->name]));

        $this->as($this->customer)->getJson('/api/cart')->assertOk();
        $this->assertEquals(33.0, $this->quote()['total']); // 25 + one 8 DT delivery
    }
}
