<?php

namespace Tests\Feature\Offers;

use App\Models\Cart;
use App\Models\Coupon;
use App\Models\QuantityOffer;
use App\Models\QuantityOfferTier;
use App\Services\Offers\OfferCalculator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/** php vendor/phpunit/phpunit/phpunit tests/Feature/Offers */
class QuantityOfferPricingTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
    }

    /** @return array<string, array{0:string, 1:?string, 2:int, 3:string, 4:string, 5:string, 6:string}> */
    public function cases(): array
    {
        $out = [];
        foreach (['included', 'separate'] as $mode) {
            //                              mode   preset                       qty  items      commission  payout     COD
            $out["{$mode}: 1, no offer"] = [$mode, null,                          1, '40.000', '6.000',  '34.000', '48.000'];
            $out["{$mode}: 2nd -50%"]    = [$mode, QuantityOffer::PRESET_SECOND,  2, '60.000', '9.000',  '51.000', '68.000'];
            $out["{$mode}: 3rd free"]    = [$mode, QuantityOffer::PRESET_THIRD,   3, '80.000', '12.000', '68.000', '88.000'];
        }
        return $out;
    }

    /** @dataProvider cases */
    public function test_the_owners_cases($mode, $preset, $qty, $items, $commission, $payout, $cod): void
    {
        $seller  = $this->seller('free');
        if ($mode === 'separate') $this->separateSeller($seller);
        $product = $this->product($seller, 40);
        if ($preset) $this->offer($product, $preset);
        $this->addToCart($product, $qty);

        $res = $this->checkout();
        $this->assertOrderMoney($res, $seller, $items, $commission, $payout, $cod);

        $so = $this->parcel($res['order_id'], $seller);
        $payload = app(\App\Services\Intigo\ParcelPayload::class);
        $this->assertNotNull($payload);
        $this->assertSame(self::m($cod), self::m($so->cod_amount));
    }

    public function test_the_shown_lines_add_up_to_the_total(): void
    {
        foreach ([false, true] as $separate) {
            $seller = $this->seller('free');
            if ($separate) $this->separateSeller($seller);
            $product = $this->product($seller, 40);
            $this->offer($product);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, 2);

            $q = $this->quote();
            $this->assertSame(self::m('20'), self::m($q['offer_discount']));
            $this->assertSame(self::m($q['total']), self::m($q['subtotal']) - self::m($q['multi_item_discount']) - self::m($q['offer_discount'])
                - self::m($q['discount_amount']) + self::m($q['delivery_fee'] ?? 0));
        }
    }

    public function test_variants_of_one_product_count_together_and_the_cheapest_is_discounted(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $red     = $this->variant($product, 'red');
        $blue    = $this->variant($product, 'blue', 30);
        $this->offer($product);
        Cart::create(['user_id' => $this->customer->id, 'product_id' => $product->id, 'variant_id' => $red->id, 'quantity' => 1]);
        Cart::create(['user_id' => $this->customer->id, 'product_id' => $product->id, 'variant_id' => $blue->id, 'quantity' => 1]);

        $res = $this->checkout();
        // 40 + 30 - 15 (half of the cheaper one)
        $this->assertOrderMoney($res, $seller, '55.000', '8.250', '46.750', '63.000');
        $lines = $this->items($res['order_id']);
        // The 15.000 discount is spread over both units of the offer (40 : 30); lines stay exact
        $this->assertSame([31429, 23571], $lines->map(fn ($l) => self::m($l->total))->all());
        $this->assertSame([8571, 6429], $lines->map(fn ($l) => self::m($l->offer_discount_amount))->all());
    }

    public function test_quantities_one_to_seven_never_lower_the_total(): void
    {
        $unit = 40000;
        $sets = [
            'second' => [['quantity' => 2, 'type' => QuantityOfferTier::PERCENT, 'value' => 50.0, 'parcel_size' => null]],
            'third'  => [['quantity' => 3, 'type' => QuantityOfferTier::PERCENT, 'value' => 100.0, 'parcel_size' => null]],
            'price'  => [
                ['quantity' => 2, 'type' => QuantityOfferTier::TOTAL, 'value' => 70000, 'parcel_size' => null],
                ['quantity' => 3, 'type' => QuantityOfferTier::TOTAL, 'value' => 90000, 'parcel_size' => null],
            ],
        ];
        $expected = [
            'second' => [40000, 60000, 100000, 120000, 160000, 180000, 220000],
            'third'  => [40000, 80000, 80000, 120000, 160000, 160000, 200000],
            'price'  => [40000, 70000, 90000, 130000, 160000, 180000, 220000],
        ];
        foreach ($sets as $name => $rules) {
            $totals = [];
            for ($n = 1; $n <= 7; $n++) {
                $totals[] = OfferCalculator::price(array_fill(0, $n, $unit), $rules)['total_m'];
            }
            $this->assertSame($expected[$name], $totals, $name);
            $this->assertTrue(OfferCalculator::neverGoesDown($unit, $rules));
        }
    }

    public function test_bad_tiers_are_refused(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $price   = fn (array $tiers) => ['tiers' => array_map(fn ($q, $v) => ['quantity' => $q, 'value' => $v], array_keys($tiers), $tiers)];
        foreach ([
            'not cheaper'        => $price([2 => '80']),
            'per piece not lower' => $price([2 => '70', 3 => '105']),
            'total goes down'    => $price([3 => '100', 4 => '90']),
            'zero'               => $price([2 => '0']),
        ] as $name => $data) {
            try {
                $this->offer($product, QuantityOffer::PRESET_PRICE, $data);
                $this->fail("accepted: {$name}");
            } catch (ValidationException $e) {
                $this->assertNotEmpty($e->errors(), $name);
            }
        }
        $this->offer($product);
        $this->expectException(ValidationException::class);   // one offer per product
        $this->offer($product, QuantityOffer::PRESET_THIRD);
    }

    public function test_a_promotion_and_an_offer_never_add_up(): void
    {
        // [promotion %, client pays for 2 units, offer used]
        foreach ([[10, '68.000', true], [40, '56.000', false]] as [$percent, $cod, $used]) {
            $seller  = $this->seller('free');
            $product = $this->product($seller, 40);
            $this->offer($product);
            $this->promotion($product, 'discount', $percent);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, 2);

            $res = $this->checkout();
            $this->assertSame(self::m($cod), self::m($res['total']), "promo {$percent}%");
            $line = $this->items($res['order_id'])->first();
            $this->assertSame($used ? 'qty_offer' : 'promotion', $line->discount_type);
        }
    }

    public function test_a_flash_sale_pauses_the_offer(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product);
        $this->promotion($product, 'flash_sale', 10);
        $this->addToCart($product, 2);

        $res = $this->checkout();
        $this->assertSame(self::m('80'), self::m($res['total']));   // 2 × 36 + 8
        $this->assertNull($this->items($res['order_id'])->first()->quantity_offer_id);
    }

    public function test_a_coupon_skips_the_units_the_offer_covers(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product);
        $coupon = Coupon::create(['seller_id' => $seller->id, 'code' => 'OFF10' . $product->id, 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
        $coupon->products()->attach($product->id);
        $this->addToCart($product, 3);

        // 2 units in the offer (60) + 1 free unit with the coupon (36)
        $res = $this->checkout(['coupon_codes' => [$coupon->code]]);
        $this->assertOrderMoney($res, $seller, '96.000', '14.400', '81.600', '104.000');
    }

    public function test_an_offer_that_expires_in_the_cart_asks_for_confirmation(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $offer   = $this->offer($product);
        $this->addToCart($product, 2);
        $quote = $this->quote();
        $this->assertSame(self::m('68'), self::m($quote['total']));

        $offer->update(['ends_at' => now()->subMinute()]);
        $this->as($this->customer)->postJson('/api/checkout', $this->address() + ['payment_method' => 'cod', 'expected_total' => $quote['total']])
            ->assertStatus(409);
        $this->assertSame(0, DB::table('orders')->where('user_id', $this->customer->id)->count());
    }

    public function test_editing_or_deleting_the_offer_keeps_the_order(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $offer   = $this->offer($product);
        $this->addToCart($product, 2);
        $res    = $this->checkout();
        $before = $this->items($res['order_id'])->first();

        $offer->tiers()->update(['value' => 90]);
        $offer->delete();

        $this->assertEquals($before, $this->items($res['order_id'])->first());
        $this->assertSame(self::m('50'), 0 + self::m(json_decode($before->offer_snapshot, true)['rules'][0]['value']));
    }

    public function test_guest_and_buy_now_with_two_colors(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $red     = $this->variant($product, 'red');
        $blue    = $this->variant($product, 'blue');
        $this->offer($product);
        $body = ['product_id' => $product->id, 'pieces' => [['variant_id' => $red->id, 'quantity' => 1], ['variant_id' => $blue->id, 'quantity' => 1]]];

        $quote = $this->as($this->customer)->postJson('/api/checkout/quote', $body + ['buy_now' => true])->assertOk()->json('data');
        $res = $this->as($this->customer)->postJson('/api/checkout/buy-now', $body + $this->address() + ['payment_method' => 'cod', 'expected_total' => $quote['total']])
            ->assertCreated()->json();
        $this->assertOrderMoney($res, $seller, '60.000', '9.000', '51.000', '68.000');
    }

    public function test_upsizing_a_parcel_asks_first_with_the_amount_lost(): void
    {
        $this->setSizeFees(['S' => [8, 8, 4, 6], 'L' => [11, 11, 4, 6], 'XL' => [15, 15, 4, 6]]);
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product);
        $this->addToCart($product, 2);
        $res = $this->checkout();
        $so  = $this->parcel($res['order_id'], $seller);
        $url = "/api/admin/seller-orders/{$so->id}/parcel-size";

        $this->as($this->admin)->putJson($url, ['size' => 'L', 'confirm_loss' => false])
            ->assertStatus(409)->assertJsonPath('amount_lost', 3);
        $this->assertSame('S', $this->fresh($so)->parcel_size);
        $this->as($this->admin)->putJson($url, ['size' => 'L', 'confirm_loss' => true])->assertOk();
        $this->assertSame(self::m($so->cod_amount), self::m($this->fresh($so)->cod_amount));
    }

    public function test_the_finance_check_passes_on_offer_orders(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product, QuantityOffer::PRESET_THIRD);
        $this->addToCart($product, 3);
        $this->checkout();
        $this->artisan('finance:check', ['--offers' => true])->assertExitCode(0);
    }

    public function test_a_bigger_parcel_on_a_tier_is_paid_by_the_buyer_or_the_tier_is_hidden(): void
    {
        $this->setSizeFees(['S' => [8, 8, 4, 6], 'L' => [11, 11, 4, 6], 'XL' => [40, 40, 4, 6]]);
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product, QuantityOffer::PRESET_SECOND, ['tiers' => [['quantity' => 2, 'parcel_size' => 'L']]]);
        $this->addToCart($product, 2);
        $res = $this->checkout();
        $this->assertOrderMoney($res, $seller, '60.000', '9.000', '51.000', '71.000');

        // XL costs 32.000 more than S: no longer a saving (60 + 40 ≥ 80 + 8)
        $this->offer($product, QuantityOffer::PRESET_SECOND, ['tiers' => [['quantity' => 2, 'parcel_size' => 'XL']], 'is_active' => false]);
        \App\Models\QuantityOffer::where('product_id', $product->id)->update(['is_active' => false]);
        \App\Models\QuantityOffer::where('product_id', $product->id)->latest('id')->first()->update(['is_active' => true]);
        \App\Models\Cart::where('user_id', $this->customer->id)->delete();
        $this->addToCart($product, 2);
        $this->assertEquals(88, $this->quote()['total']);
    }
}
