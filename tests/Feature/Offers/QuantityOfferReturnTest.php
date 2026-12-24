<?php

namespace Tests\Feature\Offers;

use App\Models\Complaint;
use App\Models\Order;
use App\Models\QuantityOffer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class QuantityOfferReturnTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        config(['exchanges.legacy_intake' => true]);
        Notification::fake();
        Storage::fake('public');
        $this->setUpOffers();
    }

    /** @return array{0: Order, 1: \App\Models\User} delivered order of $qty units */
    private function delivered(int $qty, string $preset, bool $separate = false): array
    {
        $seller = $this->seller('free');
        if ($separate) $this->separateSeller($seller);
        $product = $this->product($seller, 40);
        $this->offer($product, $preset);
        \App\Models\Cart::where('user_id', $this->customer->id)->delete();
        $this->addToCart($product, $qty);
        $res = $this->checkout();
        $this->deliver($this->parcel($res['order_id'], $seller));
        return [Order::findOrFail($res['order_id']), $seller];
    }

    private function preview(Order $order, int $qty, string $type = 'other'): array
    {
        $line = DB::table('order_items')->where('order_id', $order->id)->value('id');
        return $this->as($this->customer)->postJson('/api/client/complaints/preview', [
            'order_id' => $order->id, 'complaint_type' => $type, 'items' => [['order_item_id' => $line, 'quantity' => $qty]],
        ])->assertOk()->json('data');
    }

    private function fileReturn(Order $order, int $qty, string $type = 'other')
    {
        $line = DB::table('order_items')->where('order_id', $order->id)->value('id');
        return $this->as($this->customer)->post('/api/client/complaints', [
            'order_id' => $order->id, 'complaint_type' => $type, 'other_reason' => 'changed my mind',
            'items' => [['order_item_id' => $line, 'quantity' => $qty]],
            'description' => 'Detailed reason for this return request, long enough.',
            'images' => [UploadedFile::fake()->image('a.jpg', 400, 300), UploadedFile::fake()->image('b.jpg', 400, 300)],
        ], ['Accept' => 'application/json']);
    }

    private function approveAndPickUp(Order $order): Complaint
    {
        $c = Complaint::where('order_id', $order->id)->latest('id')->firstOrFail();
        $this->as($this->admin)->patchJson("/api/admin/complaints/{$c->id}/approve")->assertOk();
        $this->as($this->admin)->patchJson("/api/admin/complaints/{$c->id}/schedule-pickup", ['carrier' => 'Intigo'])->assertOk();
        $this->as($this->admin)->patchJson("/api/admin/complaints/{$c->id}/picked-up")->assertOk();
        return $c->fresh();
    }

    private function applyFinance(Complaint $c): Complaint
    {
        DB::transaction(fn () => app(\App\Services\Returns\ReturnService::class)->applyFinance($c, $this->admin));
        return $c->fresh();
    }

    /** The owner's case: 1 of 2 back, changed mind → refund 20, commission 6, seller 34 (before any return fee). */
    public function test_returning_one_of_two_refunds_twenty(): void
    {
        foreach ([false, true] as $separate) {
            [$order, $seller] = $this->delivered(2, QuantityOffer::PRESET_SECOND, $separate);
            $preview = $this->preview($order, 1);
            $this->assertEquals(20, $preview['items_amount']);

            $this->fileReturn($order, 1)->assertCreated();
            $c = $this->applyFinance($this->approveAndPickUp($order));
            $this->assertEquals(20, $c->items_amount);
            $this->assertEquals($preview['refund_amount'], (float) $c->refund_amount);

            $so = $this->parcel($order->id, $seller);
            $this->assertSame(self::m('40'), self::m($so->subtotal) - self::m($so->discount_amount));
            $this->assertSame(self::m('6'), self::m($so->commission_amount));
            $this->assertSame(self::m('34'), self::m($so->seller_net_amount));
            $line = $this->items($order->id)->first();
            $this->assertSame([1, self::m('40'), self::m('6')], [(int) $line->quantity, self::m($line->total), self::m($line->commission_amount)]);

            // Applied once: a second run changes nothing
            $this->applyFinance($c);
            $this->assertEquals($so, $this->parcel($order->id, $seller));
        }
    }

    public function test_seller_at_fault_refunds_the_amount_of_the_unit(): void
    {
        [$order, $seller] = $this->delivered(2, QuantityOffer::PRESET_SECOND);
        $this->assertEquals(30, $this->preview($order, 1, 'damaged_product')['items_amount']);
    }

    public function test_nothing_to_refund_is_explained_not_filed(): void
    {
        [$order] = $this->delivered(3, QuantityOffer::PRESET_THIRD);
        $preview = $this->preview($order, 1);
        $this->assertEquals(0, $preview['refund_amount']);
        $this->assertNotEmpty($preview['refund_blocked']);
        $this->fileReturn($order, 1)->assertStatus(422);
        $this->assertSame(0, Complaint::where('order_id', $order->id)->count());
    }

    public function test_full_return_reverses_everything_once(): void
    {
        [$order, $seller] = $this->delivered(3, QuantityOffer::PRESET_THIRD);
        $this->fileReturn($order, 3)->assertCreated();
        $c = $this->applyFinance($this->approveAndPickUp($order));
        // Everything back, delivery included (the parcel is emptied)
        $this->assertEquals(88, $c->items_amount);
        $so = $this->parcel($order->id, $seller);
        $this->assertSame([0, 0], [self::m($so->commission_amount), self::m($so->seller_net_amount)]);
        $this->assertSame('refunded', $so->status);
    }
}
