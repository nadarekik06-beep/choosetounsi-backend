<?php

namespace Tests\Feature\Offers;

use App\Models\Cart;
use App\Models\Order;
use App\Models\QuantityOffer;
use App\Models\SellerOrder;
use App\Models\User;
use App\Services\Orders\DeliveryDocumentService;
use App\Services\ProductCommissionOverrideService;
use App\Services\Returns\Settlements;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * One order, the same amounts everywhere: checkout answer, buyer order, seller
 * order, admin order, order slip and summary PDF, faked Intigo body, seller
 * finance, settlement, admin finance.
 *
 * Set OFFER_TABLE=<file> to also write the case table.
 */
class CrossScreenAmountsTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
    }

    /** @return array<string, array{0:string,1:string,2:string,3:string,4:string}> case, products, commission, payout, client total */
    public function cases(): array
    {
        $rows = [
            // case                                  products   commission payout    COD
            ['one, no offer',                        '40.000',  '6.000',   '34.000', '48.000'],
            ['2nd -50%',                             '60.000',  '9.000',   '51.000', '68.000'],
            ['3rd free',                             '80.000',  '12.000',  '68.000', '88.000'],
            ['separate: one, no offer',              '40.000',  '6.000',   '34.000', '48.000'],
            ['separate: 2nd -50%',                   '60.000',  '9.000',   '51.000', '68.000'],
            ['separate: 3rd free',                   '80.000',  '12.000',  '68.000', '88.000'],
            // S fee 8, tier size L: fee 10 and Intigo cost 10 — the buyer pays the L fee
            ['2nd -50%, tier size L',                '60.000',  '9.000',   '51.000', '70.000'],
            ['separate: 2nd -50%, tier size L',      '60.000',  '9.000',   '51.000', '70.000'],
            ['price by quantity (2 = 70)',           '70.000',  '10.500',  '59.500', '78.000'],
            ['3rd free, 4 pieces',                   '120.000', '18.000',  '102.000', '128.000'],
            ['3rd free, 5 pieces',                   '160.000', '24.000',  '136.000', '168.000'],
            ['3rd free, 6 pieces',                   '160.000', '24.000',  '136.000', '168.000'],
            ['3rd free, 7 pieces',                   '200.000', '30.000',  '170.000', '208.000'],
            ['mixed variants (40 + 30)',             '55.000',  '8.250',   '46.750', '63.000'],
            // The new form: price 35, totals typed for 2 and 3 pieces
            ['typed: 2 = 65',                        '65.000',  '9.750',   '55.250', '73.000'],
            ['typed: 3 = 90',                        '90.000',  '13.500',  '76.500', '98.000'],
            ['separate: typed: 2 = 65',              '65.000',  '9.750',   '55.250', '73.000'],
            ['separate: typed: 3 = 90',              '90.000',  '13.500',  '76.500', '98.000'],
            // Price 35, offer 2 = 65, 3 = 90, 5 = 140, 7 = 182: one to eight pieces, both delivery modes
            ['seven: 1 pieces',  '35.000', '5.250', '29.750', '43.000'],
            ['seven: 2 pieces',  '65.000', '9.750', '55.250', '73.000'],
            ['seven: 3 pieces',  '90.000', '13.500', '76.500', '98.000'],
            ['seven: 4 pieces',  '125.000', '18.750', '106.250', '133.000'],
            ['seven: 5 pieces',  '140.000', '21.000', '119.000', '148.000'],
            ['seven: 6 pieces',  '175.000', '26.250', '148.750', '183.000'],
            ['seven: 7 pieces',  '182.000', '27.300', '154.700', '190.000'],
            ['seven: 8 pieces',  '217.000', '32.550', '184.450', '225.000'],
            ['separate: seven: 1 pieces', '35.000', '5.250', '29.750', '43.000'],
            ['separate: seven: 2 pieces', '65.000', '9.750', '55.250', '73.000'],
            ['separate: seven: 3 pieces', '90.000', '13.500', '76.500', '98.000'],
            ['separate: seven: 4 pieces', '125.000', '18.750', '106.250', '133.000'],
            ['separate: seven: 5 pieces', '140.000', '21.000', '119.000', '148.000'],
            ['separate: seven: 6 pieces', '175.000', '26.250', '148.750', '183.000'],
            ['separate: seven: 7 pieces', '182.000', '27.300', '154.700', '190.000'],
            ['separate: seven: 8 pieces', '217.000', '32.550', '184.450', '225.000'],
            ['pack',                                 '55.000',  '8.250',   '46.750', '63.000'],
            ['coupon beside the offer (3 pieces)',   '96.000',  '14.400',  '81.600', '104.000'],
            ['promotion 10% loses to the offer',     '60.000',  '9.000',   '51.000', '68.000'],
            ['promotion 40% beats the offer',        '48.000',  '7.200',   '40.800', '56.000'],
            ['flash sale pauses the offer',          '72.000',  '10.800',  '61.200', '80.000'],
            ['commission override 5%',               '60.000',  '3.000',   '57.000', '68.000'],
            ['offer ended before checkout',          '80.000',  '12.000',  '68.000', '88.000'],
            ['guest, 2nd -50%',                      '60.000',  '9.000',   '51.000', '68.000'],
            ['multi-seller, shop A',                 '60.000',  '9.000',   '51.000', '68.000'],
            ['multi-seller, shop B',                 '80.000',  '12.000',  '68.000', '88.000'],
        ];
        return array_combine(array_column($rows, 0), $rows);
    }

    /** @dataProvider cases */
    public function test_every_screen_shows_the_same_amounts(string $case, string $items, string $commission, string $payout, string $cod): void
    {
        [$res, $seller] = $this->place($case);
        $so = $this->parcel($res['order_id'], $seller);
        $this->assertBalanced($so);

        $expected = ['items' => self::m($items), 'commission' => self::m($commission), 'payout' => self::m($payout), 'cod' => self::m($cod)];
        // A multi-seller order: order-wide screens add both shops
        $orderTotal = str_starts_with($case, 'multi-seller') ? self::m('156') : $expected['cod'];
        $seen = [];
        $check = function (string $screen, array $amounts, array $wanted) use (&$seen, $case) {
            foreach ($wanted as $key => $value) {
                $this->assertSame($value, self::m($amounts[$key]), "{$case} / {$screen}: {$key} = {$amounts[$key]}");
            }
            $seen[] = $screen;
        };
        $pick = fn (array $keys) => array_intersect_key($expected, array_flip($keys));

        $check('checkout', ['total' => $res['total']], ['total' => $orderTotal]);
        if ($res['guest']) {
            $check('buyer order', ['total' => Order::find($res['order_id'])->moneySummary()['total']], ['total' => $orderTotal]);
        } else {
            $client = $this->as($this->customer)->getJson("/api/client/orders/{$res['order_id']}")->assertOk()->json('data');
            $check('buyer order', ['total' => $client['total_amount']], ['total' => $orderTotal]);
            // An offer line says so; other lines keep their old shape
            foreach ($client['items'] as $line) {
                $stored = DB::table('order_items')->where('id', $line['id'])->value('offer_discount_amount');
                $this->assertSame((float) $stored > 0, isset($line['offer_discount']), "{$case}: offer shown on the buyer line");
            }
        }

        $view = $this->as($seller)->getJson("/api/seller/orders/{$so->id}")->assertOk()->json('data');
        $check('seller order', ['items' => $view['commission']['total_net'], 'commission' => $view['commission']['total_commission_amount'], 'payout' => $view['commission']['total_seller_net']],
            $pick(['items', 'commission', 'payout']));

        $stored = (float) DB::table('order_items')->where('seller_order_id', $so->id)->sum('offer_discount_amount');
        $this->assertSame(self::m($stored), self::m(collect($view['items'])->sum('offer_discount')), "{$case}: offer on the seller's lines");

        $admin = $this->as($this->admin)->getJson("/api/admin/orders/{$res['order_id']}")->assertOk()->json('data');
        $parcel = collect($admin['seller_orders'])->firstWhere('id', $so->id);
        $check('admin order', ['cod' => $parcel['cod_amount'], 'commission' => $parcel['commission_amount'], 'payout' => $parcel['seller_net_amount']],
            $pick(['cod', 'commission', 'payout']));
        $check('Intigo body (fake)', ['cod' => $parcel['intigo']['payload']['price']], $pick(['cod']));
        if (str_ends_with($case, 'tier size L')) {
            $row = $this->fresh($so);
            $this->assertSame('L', $row->parcel_size);
            $this->assertSame(\App\Support\ParcelSize::packageSize('L'), $parcel['intigo']['payload']['package_size'], 'size sent to Intigo');
            $this->assertSame(self::m('10'), self::m($row->shipping_cost), 'Intigo cost of the L parcel');
        }

        $order = Order::find($res['order_id']);
        $slip = app(DeliveryDocumentService::class)->money($order, SellerOrder::find($so->id));
        $check('order slip PDF', ['cod' => $slip['cod']], $pick(['cod']));
        $check('summary PDF', ['total' => $order->moneySummary()['total']], ['total' => $orderTotal]);

        $this->deliver($so);
        $finance = $this->as($seller)->getJson("/api/seller/earnings/orders/{$so->id}/details")->assertOk()->json('data.earnings');
        $check('seller finance', ['commission' => $finance['commission_amount'], 'payout' => $finance['net']], $pick(['commission', 'payout']));

        $batch = DB::table('settlement_batches')->insertGetId([
            'batch_reference' => 'OFF-' . uniqid(), 'seller_id' => $seller->id, 'batch_date' => now()->toDateString(), 'status' => 'draft',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('seller_orders')->where('id', $so->id)->update(['settlement_batch_id' => $batch]);
        Settlements::recomputeDraft($batch);
        $totals = (array) DB::table('settlement_batches')->find($batch);
        $check('settlement', ['commission' => $totals['total_commission'], 'payout' => $totals['total_seller_payout']], $pick(['commission', 'payout']));

        $back = $this->as($this->admin)->getJson("/api/admin/finance/orders/{$so->id}/details")->assertOk()->json('data.financials');
        $check('admin finance', ['commission' => $back['commission_amount'], 'payout' => $back['seller_net_amount'], 'cod' => $back['cod_amount']],
            $pick(['commission', 'payout', 'cod']));

        if ($file = getenv('OFFER_TABLE')) {
            file_put_contents($file, "| {$case} | {$items} / {$commission} / {$payout} / {$cod} | {$res['total']} | {$parcel['intigo']['payload']['price']} | {$finance['commission_amount']} / {$finance['net']} | {$back['commission_amount']} / {$back['seller_net_amount']} | OK |\n", FILE_APPEND);
        }
    }

    public function test_a_cancelled_or_refused_offer_order_earns_nothing_and_gives_the_stock_back(): void
    {
        foreach (['cancelled', 'refused'] as $end) {
            $seller  = $this->seller('free');
            $product = $this->product($seller, 40, false, 10);
            $this->offer($product);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, 2);
            $res = $this->checkout();
            $so = $this->parcel($res['order_id'], $seller);
            $this->assertSame(8, (int) $product->fresh()->stock);

            if ($end === 'cancelled') $this->moveTo($so, 'cancelled');
            else {
                $this->refuse($so)->assertOk();
                // Existing rule: the stock comes back when the refused parcel is back at the seller
                $this->moveTo($so, 'returned_to_seller');
            }

            $this->assertSame(10, (int) $product->fresh()->stock, "{$end}: stock");
            $view = $this->as($seller)->getJson('/api/seller/earnings/orders')->assertOk();
            $this->assertNotSame('delivered', $this->fresh($so)->status);
            $this->assertNotSame('paid', $this->fresh($so)->payout_status, "{$end}: no payout");
            $this->assertNull($this->fresh($so)->settlement_batch_id);
            $this->assertNotNull($view);
        }
    }

    public function test_an_offer_never_sells_more_than_the_stock(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40, false, 2);
        $this->offer($product, QuantityOffer::PRESET_THIRD);
        $cards = collect($this->as($this->customer)->postJson("/api/products/{$product->id}/offer")->assertOk()->json('data.cards'))->keyBy('quantity');
        $this->assertFalse($cards[3]['available']);

        $this->addToCart($product, 3);
        $this->as($this->customer)->postJson('/api/checkout', $this->address() + ['payment_method' => 'cod'])->assertStatus(422);
        $this->assertSame(2, (int) $product->fresh()->stock);
        $this->assertSame(0, DB::table('orders')->where('user_id', $this->customer->id)->count());
    }

    public function test_the_same_checkout_twice_never_makes_two_orders(): void
    {
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product);
        $this->addToCart($product, 2);
        $body = $this->address() + ['payment_method' => 'cod', 'expected_total' => '68'];
        $this->as($this->customer)->postJson('/api/checkout', $body)->assertCreated();
        $second = $this->as($this->customer)->postJson('/api/checkout', $body);
        $this->assertContains($second->status(), [200, 201, 409, 422]);
        $this->assertSame(1, DB::table('orders')->where('user_id', $this->customer->id)->count());
    }

    public function test_a_tier_that_is_no_longer_a_saving_is_hidden(): void
    {
        foreach ([false, true] as $separate) {
            // [L fee, tier shown]: 2 pieces cost 88 without the offer, 60 + L fee with it
            foreach ([['10', true], ['27.999', true], ['28', false], ['40', false]] as [$fee, $shown]) {
                $this->setSizeFees(['S' => [8, 8, 4, 6], 'L' => [$fee, $fee, 4, 6], 'XL' => [50, 50, 4, 6]]);
                $seller = $this->seller('free');
                if ($separate) $this->separateSeller($seller);
                $product = $this->product($seller, 40);
                $this->offer($product, QuantityOffer::PRESET_SECOND, ['tiers' => [['quantity' => 2, 'parcel_size' => 'L']]]);
                $cards = collect($this->as($this->customer)->postJson("/api/products/{$product->id}/offer")->assertOk()->json('data.cards') ?? [])->keyBy('quantity');
                $this->assertSame($shown, ($cards[2]['savings'] ?? 0) > 0, "L fee {$fee}, " . ($separate ? 'separate' : 'included') . ': ' . json_encode($cards->all()));
            }
        }
    }

    public function test_the_admin_upsize_warning_shows_the_loss_on_an_offer_order(): void
    {
        $this->setSizeFees(['S' => [8, 8, 4, 6], 'L' => [10, 10, 4, 6], 'XL' => [15, 15, 4, 6]]);
        $seller  = $this->seller('free');
        $product = $this->product($seller, 40);
        $this->offer($product);
        $this->addToCart($product, 2);
        $so = $this->parcel($this->checkout()['order_id'], $seller);
        $url = "/api/admin/seller-orders/{$so->id}/parcel-size";

        $this->as($this->admin)->putJson($url, ['size' => 'L', 'confirm_loss' => false])->assertStatus(409)->assertJsonPath('amount_lost', 2);
        $this->assertSame('S', $this->fresh($so)->parcel_size);
        $this->as($this->admin)->putJson($url, ['size' => 'L', 'confirm_loss' => true])->assertOk();
        $this->assertSame(self::m('68'), self::m($this->fresh($so)->cod_amount));
    }

    /** @return array{0: array{order_id:int, total:mixed, guest:bool}, 1: User} */
    private function place(string $case): array
    {
        $seller = $this->seller('free');
        if (str_starts_with($case, 'separate')) $this->separateSeller($seller);
        $typed = str_contains($case, 'typed:');
        $seven = str_contains($case, 'seven:');
        $product = $this->product($seller, $typed || $seven ? 35 : 40, false, 20);
        if (str_ends_with($case, 'tier size L')) {
            $this->setSizeFees(['S' => [8, 8, 4, 6], 'L' => [10, 10, 4, 6], 'XL' => [15, 15, 4, 6]]);
        }
        $done = fn (array $res, bool $guest = false) => [['order_id' => $res['order_id'] ?? $res['id'], 'total' => $res['total'], 'guest' => $guest], $seller];

        if ($case === 'pack') {
            $other = $this->product($seller, 30);
            $this->addPack($this->pack($seller, 55, [[$product, 1], [$other, 1]]));
            return $done($this->checkout());
        }
        if ($case === 'mixed variants (40 + 30)') {
            $red = $this->variant($product, 'red');
            $blue = $this->variant($product, 'blue', 30);
            $this->offer($product);
            foreach ([$red, $blue] as $v) {
                Cart::create(['user_id' => $this->customer->id, 'product_id' => $product->id, 'variant_id' => $v->id, 'quantity' => 1]);
            }
            return $done($this->checkout());
        }
        if (str_starts_with($case, 'guest')) {
            $this->offer($product);
            $body = ['product_id' => $product->id, 'quantity' => 2];
            config(['guest_checkout.enabled' => true]);
            \App\Models\PlatformSetting::where('key', \App\Support\GuestCheckout::SETTING_KEY)->delete();
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            $guest = $this->withHeaders([\App\Support\GuestCheckout::CART_HEADER => (string) \Illuminate\Support\Str::uuid()])
                ->postJson('/api/checkout/buy-now', $body + $this->address() + ['payment_method' => 'cod']);
            $guest->assertCreated();
            return $done($guest->json(), true);
        }

        if ($seven) {
            $this->offer($product, QuantityOffer::PRESET_PRICE, ['tiers' => [
                ['quantity' => 2, 'value' => '65'], ['quantity' => 3, 'value' => '90'], ['quantity' => 5, 'value' => '140'], ['quantity' => 7, 'value' => '182'],
            ]]);
            preg_match('/(\d+) pieces/', $case, $m);
            $this->addToCart($product, (int) $m[1]);
            return $done($this->checkout());
        }
        if ($typed) {
            $this->offer($product, QuantityOffer::PRESET_PRICE, ['tiers' => [['quantity' => 2, 'value' => '65'], ['quantity' => 3, 'value' => '90']]]);
            $this->addToCart($product, str_contains($case, '3 = 90') ? 3 : 2);
            return $done($this->checkout());
        }

        $third = str_contains($case, '3rd free') || str_contains($case, 'pieces)') && !str_contains($case, 'coupon') || $case === 'offer ended before checkout';
        $offer = null;
        if (!str_contains($case, 'no offer')) {
            $offer = $case === 'price by quantity (2 = 70)'
                ? $this->offer($product, QuantityOffer::PRESET_PRICE, ['tiers' => [['quantity' => 2, 'value' => '70']]])
                : $this->offer($product, $third ? QuantityOffer::PRESET_THIRD : QuantityOffer::PRESET_SECOND,
                    str_ends_with($case, 'tier size L') ? ['tiers' => [['quantity' => 2, 'parcel_size' => 'L']]] : []);
        }
        $qty = preg_match('/(\d+) pieces/', $case, $m) ? (int) $m[1]
            : (str_contains($case, 'no offer') ? 1 : ($third ? 3 : 2));
        $extra = [];
        if (str_starts_with($case, 'coupon')) {
            $coupon = \App\Models\Coupon::create(['seller_id' => $seller->id, 'code' => 'X' . $product->id, 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true]);
            $coupon->products()->attach($product->id);
            $extra = ['coupon_codes' => [$coupon->code]];
        }
        if (preg_match('/^promotion (\d+)%/', $case, $m)) $this->promotion($product, 'discount', (int) $m[1]);
        if (str_starts_with($case, 'flash')) $this->promotion($product, 'flash_sale', 10);
        if (str_starts_with($case, 'commission override')) {
            app(ProductCommissionOverrideService::class)->create(['product_id' => $product->id, 'type' => 'fixed_rate', 'value' => 5], $this->admin);
        }
        if ($case === 'offer ended before checkout') {
            // 3 pieces: 3rd free would be 88; ended, they pay full price
            $offer->update(['ends_at' => now()->subMinute()]);
            $this->addToCart($product, 2);
            return $done($this->checkout());
        }
        $this->addToCart($product, $qty);
        if (str_starts_with($case, 'multi-seller')) {
            $sellerB = $this->seller('free');
            $b = $this->product($sellerB, 40);
            $this->offer($b, QuantityOffer::PRESET_THIRD);
            $this->addToCart($b, 3);
            $res = $this->checkout();
            return [['order_id' => $res['order_id'], 'total' => $res['total'], 'guest' => false], str_ends_with($case, 'B') ? $sellerB : $seller];
        }
        return $done($this->checkout($extra));
    }
}
