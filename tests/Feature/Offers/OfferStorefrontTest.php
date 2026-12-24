<?php

namespace Tests\Feature\Offers;

use App\Models\Cart;
use App\Models\QuantityOffer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** What the storefront is given: cards, cart drawer, checkout blocks, badge, packs. */
class OfferStorefrontTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
    }

    public function test_cards_show_the_owners_amounts(): void
    {
        foreach ([false, true] as $separate) {
            $seller = $this->seller('free');
            if ($separate) $this->separateSeller($seller);
            $product = $this->product($seller, 40);
            $this->offer($product);

            $block = $this->postJson("/api/products/{$product->id}/offer", [])->assertOk()->json('data');
            [$one, $two] = $block['cards'];
            // Included: displayed prices carry one delivery. Separate: the fee is apart.
            $this->assertEquals($separate ? 40 : 48, $one['total']);
            $this->assertEquals($separate ? 60 : 68, $two['total']);
            $this->assertEquals($separate ? 80 : 88, $two['normal_total']);
            $this->assertEquals(20, $two['savings']);
            $this->assertTrue($two['best']);
            $this->assertEquals(20, $block['next']['add_amount']);
        }
    }

    public function test_no_block_when_flash_or_a_better_promotion(): void
    {
        foreach ([['flash_sale', 10], ['discount', 40]] as [$type, $percent]) {
            $product = $this->product($this->seller('free'), 40);
            $this->offer($product);
            $this->promotion($product, $type, $percent);
            $this->assertNull($this->postJson("/api/products/{$product->id}/offer", [])->assertOk()->json('data'), $type);
        }
    }

    public function test_the_cart_drawer_adds_up_like_the_checkout(): void
    {
        foreach ([false, true] as $separate) {
            $seller = $this->seller('free');
            if ($separate) $this->separateSeller($seller);
            $product = $this->product($seller, 40);
            $this->offer($product);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, 2);

            $cart = $this->as($this->customer)->getJson('/api/cart')->assertOk()->json('data');
            $this->assertEquals(20, $cart['summary']['offer_discount']);
            $this->assertEquals(68, $cart['summary']['total']);
            $this->assertSame($product->id, $cart['offers'][0]['product_id']);

            $quote = $this->quote();
            $this->assertEquals(68, $quote['total']);
            $this->assertEquals(2, $quote['offers'][0]['quantity']);
        }
    }

    public function test_badge_and_packs_on_the_product(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $other   = $this->product($seller, 25);
        $this->offer($product, QuantityOffer::PRESET_THIRD);
        $this->pack($seller, 55, [[$product, 1], [$other, 1]]);

        $data = $this->getJson("/api/products/{$product->slug}")->assertOk()->json();
        $data = $data['data'] ?? $data['product'] ?? $data;
        $this->assertNotEmpty($data['offer_badge']);
        $this->assertCount(1, $data['in_packs']);
        $this->assertEquals(65 + 8 - (55 + 8), $data['in_packs'][0]['savings']);
    }
}
