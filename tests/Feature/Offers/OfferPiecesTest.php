<?php

namespace Tests\Feature\Offers;

use App\Models\Cart;
use App\Models\Complaint;
use App\Models\Product;
use App\Models\QuantityOffer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Offers of 2 to 7 pieces, and the offer shown before anything is chosen.
 * Price 35 with 2 = 65, 3 = 90, 5 = 140, 7 = 182 (the money on every screen
 * for 1 to 8 pieces is in CrossScreenAmountsTest).
 */
class OfferPiecesTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    private const TIERS = [
        ['quantity' => 2, 'value' => '65'], ['quantity' => 3, 'value' => '90'],
        ['quantity' => 5, 'value' => '140'], ['quantity' => 7, 'value' => '182'],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['exchanges.legacy_intake' => true]);
        Notification::fake();
        Storage::fake('public');
        $this->setUpOffers();
    }

    private function sevenOffer(Product $product): QuantityOffer
    {
        return $this->offer($product, QuantityOffer::PRESET_PRICE, ['tiers' => self::TIERS]);
    }

    /** The offer block for the given pieces (variant id, or null = not chosen). */
    private function block(Product $product, array $pieces = [[null, 1]]): ?array
    {
        return $this->postJson("/api/products/{$product->id}/offer", [
            'pieces' => array_map(fn ($p) => ['variant_id' => $p[0], 'quantity' => $p[1]], $pieces),
        ])->assertOk()->json('data');
    }

    public function test_the_offer_shows_with_nothing_chosen_and_only_the_filled_quantities(): void
    {
        // Separate delivery: cards show the products alone (included: one delivery inside)
        $seller  = $this->separateSeller($this->seller('free'));
        $product = $this->product($seller, 35);
        $this->variant($product, '39', null, 5);
        $this->variant($product, '40', null, 5);
        $this->sevenOffer($product);

        $block = $this->block($product);
        $this->assertSame([1, 2, 3, 5, 7], array_column($block['cards'], 'quantity'));
        $this->assertEquals([35, 65, 90, 140, 182], array_column($block['cards'], 'total'));
        // One price for every variant: the amounts are exact, not "from"
        $this->assertSame([false, false, false, false, false], array_column($block['cards'], 'from'));
        $this->assertSame([true, true, true, true, true], array_column($block['cards'], 'available'));
        $this->assertSame(7, collect($block['cards'])->firstWhere('best', true)['quantity']);

        // Quantities between or above the filled ones: the cheapest combination
        foreach ([4 => 125, 6 => 175, 8 => 217] as $n => $total) {
            $this->assertEquals($total, $this->block($product, [[null, $n]])['selection']['total'], "{$n} pieces");
        }
    }

    public function test_variants_with_different_prices_show_from_until_chosen(): void
    {
        $seller  = $this->separateSeller($this->seller('free'));
        $product = $this->product($seller, 40);
        $dear  = $this->variant($product, 'red');
        $cheap = $this->variant($product, 'blue', 30);
        $this->offer($product);   // 2nd -50%

        $block = $this->block($product);
        $cards = collect($block['cards'])->keyBy('quantity');
        $this->assertSame([true, 30], [$cards[1]['from'], (int) $cards[1]['total']]);
        $this->assertSame([true, 45], [$cards[2]['from'], (int) $cards[2]['total']]);

        $one = $this->block($product, [[$dear->id, 1]]);
        $this->assertSame([false, 40], [$one['selection']['from'], (int) $one['selection']['total']]);
        $mixed = $this->block($product, [[$dear->id, 1], [$cheap->id, 1]]);
        $this->assertSame([false, 55], [$mixed['selection']['from'], (int) $mixed['selection']['total']]);
        // One chosen, one still to choose
        $half = $this->block($product, [[$dear->id, 1], [null, 1]]);
        $this->assertSame([true, 55], [$half['selection']['from'], (int) $half['selection']['total']]);
    }

    public function test_the_stock_counts_all_the_pieces_together(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 35);
        $a = $this->variant($product, '10', null, 1);
        $b = $this->variant($product, '11', null, 2);
        $this->sevenOffer($product);

        $cards = collect($this->block($product)['cards'])->keyBy('quantity');
        $this->assertSame([1 => true, 2 => true, 3 => true, 5 => false, 7 => false], $cards->map(fn ($c) => $c['available'])->all());

        // Two of the variant that has one left: refused, nothing ordered
        Cart::create(['user_id' => $this->customer->id, 'product_id' => $product->id, 'variant_id' => $a->id, 'quantity' => 2]);
        $this->as($this->customer)->postJson('/api/checkout', $this->address() + ['payment_method' => 'cod'])->assertStatus(422);
        $this->assertSame(0, DB::table('orders')->where('user_id', $this->customer->id)->count());

        // Mixed, within stock: the offer price
        Cart::where('user_id', $this->customer->id)->delete();
        foreach ([[$a->id, 1], [$b->id, 2]] as [$id, $qty]) {
            Cart::create(['user_id' => $this->customer->id, 'product_id' => $product->id, 'variant_id' => $id, 'quantity' => $qty]);
        }
        $res = $this->checkout();
        $this->assertEquals(98, $res['total']);
    }

    public function test_made_to_order_stays_available_without_stock(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 35, false, 0);
        DB::table('products')->where('id', $product->id)->update(['is_made_to_order' => true, 'preparation_days' => 3]);
        $this->sevenOffer($product->fresh());

        $this->assertNotContains(false, array_column($this->block($product)['cards'], 'available'));
    }

    public function test_the_seller_fills_any_of_two_to_seven(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 35);
        $preview = fn (array $tiers) => $this->as($seller)->postJson('/api/seller/offers/preview', [
            'product_id' => $product->id, 'preset' => 'quantity_price',
            'tiers' => array_map(fn ($q, $v) => ['quantity' => $q, 'value' => (string) $v], array_keys($tiers), $tiers),
        ]);

        $rows = $preview([2 => 65, 3 => 90, 4 => 115, 5 => 140, 6 => 162, 7 => 182])->assertOk()->json('data');
        $this->assertSame([1, 2, 3, 4, 5, 6, 7], array_column($rows, 'quantity'));
        $this->assertNotContains(true, array_column($rows, 'hidden'));
        // 7 alone: never cheaper than the 6 pieces before it at the normal price (210)
        $preview([7 => 220])->assertOk();
        $preview([7 => 182])->assertStatus(422);
        $preview([2 => 65, 3 => 90, 5 => 140])->assertOk();

        // One sentence with the allowed range: never below what a piece less costs,
        // never above the price per piece of the quantity before
        foreach ([[124, false], [125, true], [149.999, true], [150, false]] as [$total, $ok]) {
            $res = $preview([2 => 65, 3 => 90, 5 => $total]);
            $this->assertSame($ok, $res->status() === 200, "5 = {$total}: " . $res->getContent());
            if (!$ok) {
                $text = $res->json('errors')['tiers.5'][0];
                $this->assertStringContainsString('125', $text);
                $this->assertStringContainsString('150', $text);
            }
        }

        $preview([8 => 200])->assertStatus(422);
        $preview([1 => 30])->assertStatus(422);
        $preview([2 => 65, 3 => 90, 4 => 115, 5 => 140, 6 => 162, 7 => 182, 8 => 200])->assertStatus(422);
        $preview([])->assertStatus(422);
    }

    public function test_an_older_third_free_offer_is_unchanged(): void
    {
        $seller  = $this->separateSeller($this->seller('free'));
        $product = $this->product($seller, 40);
        $this->offer($product, QuantityOffer::PRESET_THIRD);

        $block = $this->block($product);
        $this->assertSame([1, 3], array_column($block['cards'], 'quantity'));
        $this->assertEquals([40, 80], array_column($block['cards'], 'total'));
        $this->assertEquals(80, $this->block($product, [[null, 2]])['selection']['total']);
    }

    public function test_a_product_without_an_offer_has_no_block(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 35);
        $this->variant($product, '39');
        $this->assertNull($this->block($product));
    }

    public function test_a_guest_buys_five_mixed_pieces(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 35);
        $a = $this->variant($product, '39');
        $b = $this->variant($product, '40');
        $this->sevenOffer($product);

        config(['guest_checkout.enabled' => true]);
        \App\Models\PlatformSetting::where('key', \App\Support\GuestCheckout::SETTING_KEY)->delete();
        $this->app['auth']->forgetGuards();
        $res = $this->withHeaders([\App\Support\GuestCheckout::CART_HEADER => (string) \Illuminate\Support\Str::uuid()])
            ->postJson('/api/checkout/buy-now', [
                'product_id' => $product->id, 'pieces' => [['variant_id' => $a->id, 'quantity' => 2], ['variant_id' => $b->id, 'quantity' => 3]],
            ] + $this->address() + ['payment_method' => 'cod'])->assertCreated()->json();

        $this->assertEquals(148, $res['total']);
        $so = $this->parcel($res['order_id'], $seller);
        $this->assertSame(self::m('140'), self::m($so->subtotal) - self::m($so->discount_amount));
        $this->assertSame(self::m('21'), self::m($so->commission_amount));
        $this->assertSame(5, (int) $this->items($res['order_id'])->sum('quantity'));
        $this->assertBalanced($so);
    }

    /** 5 pieces paid 140; the 4 kept are worth 125: 15 back, commission on 125. */
    public function test_returning_one_of_five(): void
    {
        foreach ([false, true] as $separate) {
            $seller = $this->seller('free');
            if ($separate) $this->separateSeller($seller);
            $product = $this->product($seller, 35);
            $this->sevenOffer($product);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, 5);
            $res = $this->checkout();
            $this->deliver($this->parcel($res['order_id'], $seller));
            $line = DB::table('order_items')->where('order_id', $res['order_id'])->value('id');
            $items = [['order_item_id' => $line, 'quantity' => 1]];

            $preview = $this->as($this->customer)->postJson('/api/client/complaints/preview', [
                'order_id' => $res['order_id'], 'complaint_type' => 'other', 'items' => $items,
            ])->assertOk()->json('data');
            $this->assertEquals(15, $preview['items_amount']);

            $this->as($this->customer)->post('/api/client/complaints', [
                'order_id' => $res['order_id'], 'complaint_type' => 'other', 'other_reason' => 'changed my mind', 'items' => $items,
                'description' => 'Detailed reason for this return request, long enough.',
                'images' => [UploadedFile::fake()->image('a.jpg', 400, 300), UploadedFile::fake()->image('b.jpg', 400, 300)],
            ], ['Accept' => 'application/json'])->assertCreated();
            $c = Complaint::where('order_id', $res['order_id'])->firstOrFail();
            foreach (['approve', 'schedule-pickup', 'picked-up'] as $step) {
                $this->as($this->admin)->patchJson("/api/admin/complaints/{$c->id}/{$step}", ['carrier' => 'Intigo'])->assertOk();
            }
            DB::transaction(fn () => app(\App\Services\Returns\ReturnService::class)->applyFinance($c->fresh(), $this->admin));

            $so = $this->parcel($res['order_id'], $seller);
            $this->assertSame(self::m('125'), self::m($so->subtotal) - self::m($so->discount_amount));
            $this->assertSame(self::m('18.750'), self::m($so->commission_amount));
            $this->assertSame(self::m('106.250'), self::m($so->seller_net_amount));
        }
    }
}
