<?php

namespace Tests\Feature\Offers;

use App\Models\Pack;
use App\Models\QuantityOffer;
use App\Notifications\Offers\AdminChangedSellerOffer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class QuantityOfferManagementTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
    }

    public function test_the_seller_previews_publishes_and_only_on_their_products(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $body    = ['product_id' => $product->id, 'preset' => QuantityOffer::PRESET_SECOND];

        $rows = $this->as($seller)->postJson('/api/seller/offers/preview', $body)->assertOk()->json('data');
        $this->assertEquals([68, 60, 9, 51], [$rows[1]['total'], $rows[1]['products_total'], $rows[1]['commission'], $rows[1]['you_receive']]);
        $this->assertSame(0, QuantityOffer::where('product_id', $product->id)->count());

        $id = $this->as($seller)->postJson('/api/seller/offers', $body)->assertCreated()->json('data.id');
        $this->as($seller)->postJson('/api/seller/offers', $body)->assertStatus(422);      // one per product
        $other = $this->seller('free');
        $this->as($other)->postJson('/api/seller/offers', $body)->assertStatus(403);
        $this->as($other)->deleteJson("/api/seller/offers/{$id}")->assertNotFound();
        $this->as($seller)->patchJson("/api/seller/offers/{$id}/toggle")->assertOk()->assertJsonPath('data.status', 'paused');
        $this->as($seller)->getJson('/api/seller/offers')->assertOk()->assertJsonPath('data.data.0.units_sold', 0);
        Notification::assertNotSentTo($seller, AdminChangedSellerOffer::class);
    }

    public function test_the_admin_creates_offers_and_packs_for_a_seller_who_is_told(): void
    {
        $seller  = $this->seller('free');
        $a = $this->product($seller, 40);
        $b = $this->product($seller, 25);

        $id = $this->as($this->admin)->postJson('/api/admin/offers', ['seller_id' => $seller->id, 'product_id' => $a->id, 'preset' => QuantityOffer::PRESET_THIRD])
            ->assertCreated()->assertJsonPath('data.created_by', 'admin')->json('data.id');
        $this->as($this->admin)->patchJson("/api/admin/offers/{$id}/disable")->assertOk()->assertJsonPath('data.status', 'disabled');
        $this->assertNull($this->postJson("/api/products/{$a->id}/offer", [])->assertOk()->json('data'));

        $stranger = $this->product($this->seller('free'), 10);
        $items = [['product_id' => $a->id, 'quantity' => 1], ['product_id' => $b->id, 'quantity' => 1]];
        $this->as($this->admin)->postJson("/api/admin/offers/sellers/{$seller->id}/packs", [
            'name' => 'Admin pack', 'pack_price' => '55', 'items' => [['product_id' => $stranger->id, 'quantity' => 1]],
        ])->assertStatus(403);
        $money = $this->as($this->admin)->postJson("/api/admin/offers/sellers/{$seller->id}/packs/preview", ['pack_price' => '55', 'items' => $items])
            ->assertOk()->json('data');
        $this->assertEquals([55, 8.25, 46.75], [$money['products_total'], $money['commission'], $money['you_receive']]);
        $packId = $this->as($this->admin)->postJson("/api/admin/offers/sellers/{$seller->id}/packs", ['name' => 'Admin pack', 'pack_price' => '55', 'items' => $items])
            ->assertCreated()->json('data.id');
        $pack = Pack::find($packId);
        $this->assertSame([$seller->id, true, 'admin'], [$pack->seller_id, (bool) $pack->is_approved, $pack->created_by_role]);
        // The pack details (admin drawer and edit form) used to fail on a missing users.plan column
        $this->as($this->admin)->getJson("/api/admin/packs/{$packId}")->assertOk()->assertJsonCount(2, 'data.items');
        $this->as($this->admin)->postJson("/api/admin/packs/{$packId}", ['pack_price' => '50'])->assertOk();
        Notification::assertSentTo($seller, AdminChangedSellerOffer::class);
    }
}
