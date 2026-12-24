<?php

namespace Tests\Feature\Offers;

use App\Models\Cart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\QuantityOffer;
use App\Services\Exchanges\ExchangeSettings;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuantityOfferExchangeTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        Storage::fake('public');
        $this->setUpOffers();
        app(ExchangeSettings::class)->update([
            'enabled' => true, 'client_fee' => 13, 'intigo_cost' => 9, 'waive_fee_seller_fault' => true, 'window_hours' => 48,
        ], $this->admin->id);
    }

    public function test_same_product_at_the_same_normal_price_costs_no_difference(): void
    {
        foreach ([QuantityOffer::PRESET_SECOND => 2, QuantityOffer::PRESET_THIRD => 3] as $preset => $qty) {
            $seller  = $this->seller('free');
            $product = $this->product($seller, 40);
            $red     = $this->variant($product, 'red');
            $blue    = $this->variant($product, 'blue');
            $this->offer($product, $preset);
            Cart::where('user_id', $this->customer->id)->delete();
            $this->addToCart($product, $qty)->update(['variant_id' => $red->id]);
            $res = $this->checkout();
            $so = $this->parcel($res['order_id'], $seller);
            DB::table('seller_orders')->where('id', $so->id)->update(['status' => 'delivered', 'delivery_confirmed_at' => now()]);
            DB::table('orders')->where('id', $res['order_id'])->update(['status' => 'delivered']);
            $line = OrderItem::where('order_id', $res['order_id'])->firstOrFail();

            $data = $this->as($this->customer)->getJson('/api/client/exchanges/suggestions?' . http_build_query([
                'order_id' => $line->order_id, 'order_item_id' => $line->id, 'quantity' => 1, 'complaint_type' => 'doesnt_fit',
            ]))->assertOk()->json('data');
            $option = collect($data['same_product'][0]['options'])->firstWhere('variant_id', $blue->id);

            $this->assertTrue($option['selectable'], $preset);
            $this->assertEquals(0, $option['difference'], $preset);
        }
    }
}
