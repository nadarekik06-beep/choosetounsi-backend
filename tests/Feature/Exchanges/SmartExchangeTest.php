<?php

namespace Tests\Feature\Exchanges;

use App\Jobs\Intigo\SendExchangeParcel;
use App\Models\Complaint;
use App\Models\ComplaintCost;
use App\Models\ComplaintEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlatformSetting;
use App\Models\Product;
use App\Models\ProductCommissionOverride;
use App\Models\ProductVariant;
use App\Models\SellerAdjustment;
use App\Models\User;
use App\Notifications\Buyer\ComplaintNotification;
use App\Notifications\Exchanges\AdminExchangeNotification;
use App\Notifications\Exchanges\SellerExchangeNotification;
use App\Notifications\Exchanges\SellerExchangeSlipNotification;
use App\Services\Delivery\DeliveryMode;
use App\Services\Exchanges\ExchangeSettings;
use App\Services\Orders\CheckoutGuard;
use App\Services\Orders\GuestOrderAccess;
use App\Support\GuestCheckout;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Intigo\IntigoTestHelpers;
use Tests\Feature\Intigo\ScriptedIntigoClient;
use Tests\TestCase;

/**
 * Smart exchange: suggestions, submission rules, fees, approval, seller
 * preparation, Intigo parcel + webhook, stock and money. Fake Intigo only.
 *
 * Fees used here: client delivery 8.000 on every size unless a test sets them
 * apart; exchange fee 13.000, Intigo exchange cost 9.000.
 */
class SmartExchangeTest extends TestCase
{
    use DatabaseTransactions, IntigoTestHelpers;

    private User $shop;
    private ScriptedIntigoClient $intigo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIntigo();
        Notification::fake();
        Storage::fake('public');
        Storage::fake('private');
        config(['guest_checkout.enabled' => true]);
        Cache::flush();
        PlatformSetting::flushCache();
        app(ExchangeSettings::class)->update([
            'enabled' => true, 'client_fee' => 13, 'intigo_cost' => 9, 'waive_fee_seller_fault' => true, 'window_hours' => 48,
        ], $this->admin->id);
        $this->intigo = $this->scripted();
        $this->shop = $this->sellerWithPickup();
    }

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** @return ProductVariant[] */
    private function variants(Product $p, array $stocks, array $overrides = []): array
    {
        $out = [];
        foreach ($stocks as $i => $stock) {
            $out[] = ProductVariant::create([
                'product_id' => $p->id, 'sku' => 'V-' . Str::random(8), 'stock' => $stock, 'is_active' => true,
                'price_override' => $overrides[$i] ?? null,
            ]);
        }
        $p->update(['stock' => array_sum($stocks)]);
        return $out;
    }

    /** A delivered COD order of these lines, each parcel known to Intigo as delivered. */
    private function delivered(array $lines): Order
    {
        foreach ($lines as [$product, $variant, $qty]) {
            $this->addToCart($product, $qty)->update(['variant_id' => $variant?->id]);
        }
        $res = $this->checkout();
        $order = Order::findOrFail($res['order_id']);
        $this->deliver($order);
        return $order->fresh();
    }

    private function deliver(Order $order): void
    {
        foreach (DB::table('seller_orders')->where('order_id', $order->id)->pluck('id') as $id) {
            DB::table('seller_orders')->where('id', $id)->update([
                'status' => 'delivered', 'delivery_confirmed_at' => now(), 'admin_confirmed_at' => now(),
                'intigo_nid' => 'NID-' . $id . '-' . Str::random(4), 'intigo_status_code' => 5000, 'intigo_sync_status' => 'sent',
            ]);
        }
        DB::table('orders')->where('id', $order->id)->update(['status' => 'delivered', 'updated_at' => now()]);
    }

    private function line(Order $order, ?Product $product = null): OrderItem
    {
        return OrderItem::where('order_id', $order->id)->when($product, fn ($q) => $q->where('product_id', $product->id))->firstOrFail();
    }

    private function choice(OrderItem $line, string $reason = 'doesnt_fit', int $qty = 1): array
    {
        return ['order_id' => $line->order_id, 'order_item_id' => $line->id, 'quantity' => $qty, 'complaint_type' => $reason];
    }

    private function suggestions(OrderItem $line, string $reason = 'doesnt_fit', int $qty = 1, array $extra = []): array
    {
        return $this->as($this->customer)->getJson('/api/client/exchanges/suggestions?' . http_build_query($this->choice($line, $reason, $qty) + $extra))
            ->assertOk()->json('data');
    }

    /** product_id => selectable variant ids ('p' for a product without variants) */
    private function offered(array $data): array
    {
        $out = [];
        foreach (array_merge($data['same_product'], $data['others']['data']) as $card) {
            $out[$card['product_id']] = array_values(array_map(
                fn ($o) => $o['variant_id'] ?? 'p',
                array_filter($card['options'], fn ($o) => $o['selectable'])
            ));
        }
        return $out;
    }

    private function submit(OrderItem $line, Product $new, ?ProductVariant $variant, float $total, string $reason = 'doesnt_fit', int $qty = 1, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->customer)->post('/api/client/exchanges', $extra + $this->choice($line, $reason, $qty) + [
            'new_product_id' => $new->id, 'new_variant_id' => $variant?->id, 'expected_total' => $total,
            'description' => 'La taille ne me convient pas, voir la photo jointe.', 'item_unused_confirmed' => 1,
            'images' => [UploadedFile::fake()->image('proof.jpg', 400, 300)],
        ], ['Accept' => 'application/json']);
    }

    private function exchange(\Illuminate\Testing\TestResponse $res): Complaint
    {
        return Complaint::findOrFail($res->assertCreated()->json('data.id'));
    }

    private function admin(Complaint $c, string $action, array $body = []): \Illuminate\Testing\TestResponse
    {
        return $this->as($this->admin)->patchJson("/api/admin/exchanges/{$c->id}/{$action}", $body);
    }

    private function prepared(Complaint $c, ?User $seller = null): \Illuminate\Testing\TestResponse
    {
        return $this->as($seller ?? $this->shop)->postJson("/api/seller/exchanges/{$c->id}/prepared");
    }

    private function stock(ProductVariant|Product $x): int
    {
        return (int) $x->fresh()->stock;
    }

    /** Old item 30.000 (variant a), replacement: product 40.000 → difference 10.000, fee 13.000. */
    private function scenario(string $reason = 'doesnt_fit', int $qty = 1): array
    {
        $old = $this->product($this->shop, 30);
        [$a, $b] = $this->variants($old, [10, 10]);
        $new = $this->product($this->shop, 40, false, 5);
        $order = $this->delivered([[$old, $a, $qty]]);
        $line = $this->line($order);
        $fee = in_array($reason, ['damaged_product', 'wrong_product', 'not_as_described'], true) ? 0 : 13;
        $c = $this->exchange($this->submit($line, $new, null, 10 * $qty + $fee, $reason, $qty));
        return compact('old', 'a', 'b', 'new', 'order', 'line', 'c');
    }

    private function shipped(array $s): Complaint
    {
        $this->admin($s['c'], 'approve')->assertOk();
        $this->prepared($s['c'])->assertOk();
        return $s['c']->fresh();
    }

    // ── Suggestions ───────────────────────────────────────────────────────────

    public function test_suggestions_are_same_seller_in_stock_and_not_cheaper_than_paid_with_the_promotion(): void
    {
        $old = $this->product($this->shop, 40);
        [$a, $b, $empty] = $this->variants($old, [10, 10, 0]);
        $this->promotion($old, 'discount', 25);                 // 40 → 30, +8 delivery: paid 38.000
        $cheaper  = $this->product($this->shop, 29);             // 37.000 < 38
        $equal    = $this->product($this->shop, 30);             // 38.000
        $dearer   = $this->product($this->shop, 45);
        $soldOut  = $this->product($this->shop, 60, false, 0);
        $hidden   = $this->product($this->shop, 60);
        $hidden->update(['is_active' => false]);
        $pending  = $this->product($this->shop, 60);
        $pending->update(['is_approved' => false]);
        $foreign  = $this->product($this->sellerWithPickup(), 60);

        $order = $this->delivered([[$old, $a, 1]]);
        $line = $this->line($order);
        $data = $this->suggestions($line);

        $this->assertEquals(38.0, $data['item']['paid_unit_price']);
        $offered = $this->offered($data);
        $this->assertSame([$b->id], $offered[$old->id], 'same product first: the other variant only (not the same one, not the empty one)');
        $this->assertSame($old->id, $data['same_product'][0]['product_id']);
        $this->assertSame([$equal->id, $dearer->id], array_column($data['others']['data'], 'product_id'), 'smallest difference first');
        foreach ([$cheaper, $soldOut, $hidden, $pending, $foreign] as $p) {
            $this->assertArrayNotHasKey($p->id, $offered);
        }
        $this->assertEquals(0.0, $data['others']['data'][0]['options'][0]['difference']);
        $this->assertEquals(15.0, $data['others']['data'][1]['options'][0]['difference']);
        $this->assertEquals(13.0, $data['exchange_fee']);
    }

    public function test_same_variant_is_offered_only_when_the_seller_is_at_fault_as_an_even_swap(): void
    {
        $old = $this->product($this->shop, 30);
        [$a, $b] = $this->variants($old, [10, 10]);
        $order = $this->delivered([[$old, $a, 1]]);
        $line = $this->line($order);

        $this->assertSame([$b->id], $this->offered($this->suggestions($line, 'doesnt_fit'))[$old->id]);

        $old->update(['price' => 50]);   // dearer since: replacing a defective item still costs nothing
        $data = $this->suggestions($line, 'damaged_product');
        $this->assertSame([$a->id, $b->id], $this->offered($data)[$old->id]);
        $same = collect($data['same_product'][0]['options'])->firstWhere('variant_id', $a->id);
        $this->assertTrue($same['same_item']);
        $this->assertEquals(0.0, $same['difference']);
        $this->assertEquals(0.0, $data['exchange_fee'], 'waived: the seller is at fault');
    }

    public function test_suspended_seller_gives_no_suggestion_and_nothing_eligible_is_explained(): void
    {
        $old = $this->product($this->shop, 30);
        $order = $this->delivered([[$old, null, 1]]);
        $line = $this->line($order);
        $this->assertSame('nothing_eligible', $this->suggestions($line)['empty_reason']);

        $this->product($this->shop, 50);
        $this->assertNull($this->suggestions($line)['empty_reason']);
        DB::table('users')->where('id', $this->shop->id)->update(['is_active' => false]);
        $this->assertSame('seller_unavailable', $this->suggestions($line)['empty_reason']);
    }

    public function test_both_delivery_modes_compare_on_the_same_basis(): void
    {
        $this->setSizeFees(['S' => [8, 7, 4, 6], 'L' => [12, 9, 4, 6], 'XL' => [17, 14, 4, 6]]);

        // Included: paid 30 + 8 = 38. An L at 27 shows 39: offered although its base price is lower
        $old = $this->product($this->shop, 30);
        $big = $this->product($this->shop, 27);
        $big->update(['parcel_size' => 'L']);
        $order = $this->delivered([[$old, null, 1]]);
        $data = $this->suggestions($this->line($order));
        $this->assertEquals(38.0, $data['item']['paid_unit_price']);
        $this->assertEquals(1.0, $data['others']['data'][0]['options'][0]['difference']);
        $c = $this->exchange($this->submit($this->line($order), $big, null, 14));
        $this->assertSame('included', $c->exchange->price_basis);
        $this->assertEquals([38.0, 39.0, 1.0], [(float) $c->exchange->paid_unit_price, (float) $c->exchange->new_unit_price, (float) $c->exchange->price_difference]);
        $this->assertEquals(0.0, (float) $c->exchange->seller_difference, 'the difference is delivery only: nothing for the seller');

        // Separate: base prices on both sides, 27 < 30 is not offered
        $other = $this->sellerWithPickup();
        app(DeliveryMode::class)->set([$other->id], 'separate', $this->admin->id);
        $old2 = $this->product($other, 30);
        $big2 = $this->product($other, 27);
        $big2->update(['parcel_size' => 'L']);
        $up = $this->product($other, 31);
        $order2 = $this->delivered([[$old2, null, 1]]);
        $data = $this->suggestions($this->line($order2));
        $this->assertEquals(30.0, $data['item']['paid_unit_price']);
        $this->assertSame([$up->id], array_column($data['others']['data'], 'product_id'));
        $c = $this->exchange($this->submit($this->line($order2), $up, null, 14));
        $this->assertSame('separate', $c->exchange->price_basis);
        $this->assertEquals(1.0, (float) $c->exchange->seller_difference);
    }

    // ── Submission ────────────────────────────────────────────────────────────

    public function test_submission_is_refused_when_the_rules_do_not_hold(): void
    {
        $old = $this->product($this->shop, 30);
        $new = $this->product($this->shop, 40, false, 1);
        $foreign = $this->product($this->sellerWithPickup(), 60);
        $order = $this->delivered([[$old, null, 1]]);
        $line = $this->line($order);
        $so = DB::table('seller_orders')->where('id', $line->seller_order_id);

        $so->update(['delivery_confirmed_at' => now()->subHours(49)]);
        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'window_closed');
        // The window is a setting
        app(ExchangeSettings::class)->update(['window_hours' => 72], null);
        $so->update(['status' => 'out_for_delivery']);
        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'not_delivered');
        $so->update(['status' => 'delivered']);

        $this->submit($line, $foreign, null, 43)->assertStatus(422)->assertJsonPath('code', 'unavailable');
        $new->update(['stock' => 0]);
        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'out_of_stock');
        $new->update(['stock' => 1, 'price' => 20]);
        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'price_changed');
        $new->update(['price' => 45]);       // still eligible, but not the amount the client saw
        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'price_changed');
        $this->submit($line, $new, null, 28, 'doesnt_fit', 1, ['item_unused_confirmed' => 0])->assertStatus(422);
        $this->assertSame(0, Complaint::where('order_id', $order->id)->count());

        $this->submit($line, $new, null, 28)->assertCreated();
        $this->submit($line, $new, null, 28)->assertStatus(422)->assertJsonPath('code', 'active_request');
        // …and no refund request on that line either
        $this->as($this->customer)->post('/api/client/complaints', [
            'order_id' => $order->id, 'complaint_type' => 'damaged_product', 'description' => 'Article abîmé à la réception, photos.',
            'items' => [['order_item_id' => $line->id, 'quantity' => 1]], 'images' => [UploadedFile::fake()->image('p.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        app(ExchangeSettings::class)->update(['enabled' => false], null);
        $this->submit($line, $new, null, 28)->assertStatus(422)->assertJsonPath('code', 'disabled');
    }

    public function test_a_line_with_a_refund_request_cannot_be_exchanged(): void
    {
        $old = $this->product($this->shop, 30);
        $new = $this->product($this->shop, 40);
        $order = $this->delivered([[$old, null, 2]]);
        $line = $this->line($order);
        $this->as($this->customer)->post('/api/client/complaints', [
            'order_id' => $order->id, 'complaint_type' => 'damaged_product', 'description' => 'Article abîmé à la réception, photos.',
            'items' => [['order_item_id' => $line->id, 'quantity' => 1]], 'images' => [UploadedFile::fake()->image('p.jpg')],
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->submit($line, $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'active_request');
    }

    public function test_the_old_exchange_intake_is_closed_and_another_client_cannot_see_the_order(): void
    {
        $old = $this->product($this->shop, 30);
        $order = $this->delivered([[$old, null, 1]]);
        $line = $this->line($order);
        $this->as($this->customer)->post('/api/client/complaints', [
            'order_id' => $order->id, 'complaint_type' => 'doesnt_fit', 'resolution_type' => 'exchange',
            'description' => 'La taille ne me convient pas du tout.', 'items' => [['order_item_id' => $line->id, 'quantity' => 1]],
            'images' => [UploadedFile::fake()->image('p.jpg')],
        ], ['Accept' => 'application/json'])->assertStatus(422)->assertJsonPath('code', 'use_exchange_flow');

        $this->as($this->makeUser('client'))->getJson('/api/client/exchanges/suggestions?' . http_build_query($this->choice($line)))
            ->assertStatus(422)->assertJsonPath('code', 'item_not_found');
    }

    // ── Fees ──────────────────────────────────────────────────────────────────

    public function test_fees_are_frozen_waived_for_seller_fault_and_adjustable_by_the_admin(): void
    {
        $s = $this->scenario();
        $x = $s['c']->exchange;
        $this->assertEquals([13.0, 13.0, 9.0, 10.0, 23.0], [(float) $x->default_fee, (float) $x->client_fee, (float) $x->intigo_cost, (float) $x->price_difference, $x->cod()]);
        app(ExchangeSettings::class)->update(['client_fee' => 20, 'intigo_cost' => 15], null);
        $this->assertEquals(23.0, $s['c']->fresh()->exchange->cod(), 'a later settings change alters nothing');

        $this->admin($s['c'], 'fee', ['client_fee' => 5])->assertStatus(422);   // the note is mandatory
        $this->admin($s['c'], 'fee', ['client_fee' => 5, 'note' => 'Geste commercial'])->assertOk()->assertJsonPath('data.exchange.cod', 15);
        $view = $this->as($this->customer)->getJson("/api/client/complaints/{$s['c']->id}")->assertOk()->json('data');
        $this->assertEquals(15.0, $view['exchange']['total_to_pay']);
        $this->assertEquals(5.0, $view['exchange']['exchange_fee']);
        $json = json_encode($view);
        foreach (['intigo_cost', 'commission', 'Geste commercial', 'seller_credit'] as $secret) {
            $this->assertStringNotContainsString($secret, $json);
        }
        Notification::assertSentTo($this->customer, ComplaintNotification::class, fn ($n) => $n->event === 'fee_changed');

        $fault = $this->scenario('damaged_product');
        $x = $fault['c']->exchange;
        $this->assertTrue($x->fee_waived);
        $this->assertEquals([0.0, 15.0, 15.0], [(float) $x->client_fee, (float) $x->intigo_cost, $x->sellerCharge()]);

        app(ExchangeSettings::class)->update(['waive_fee_seller_fault' => false], null);
        $paid = $this->product($this->shop, 30);
        $new = $this->product($this->shop, 40);
        $c = $this->exchange($this->submit($this->line($this->delivered([[$paid, null, 1]])), $new, null, 30, 'damaged_product'));
        $this->assertEquals([20.0, 0.0], [(float) $c->exchange->client_fee, $c->exchange->sellerCharge()]);
    }

    // ── The flow ──────────────────────────────────────────────────────────────

    public function test_full_flow_reserves_sends_once_credits_the_seller_with_the_product_override_and_restocks(): void
    {
        $old = $this->product($this->shop, 30);
        [$a] = $this->variants($old, [10, 10]);
        $new = $this->product($this->shop, 130, false, 5);
        ProductCommissionOverride::create([
            'seller_id' => $this->shop->id, 'product_id' => $new->id, 'type' => 'fixed_rate', 'value' => 5,
            'starts_at' => now()->subDay(), 'ends_at' => now()->addDays(10), 'created_by' => $this->admin->id,
        ]);
        $order = $this->delivered([[$old, $a, 1]]);
        $line = $this->line($order);
        $before = $this->parcel($order->id, $this->shop);

        $c = $this->exchange($this->submit($line, $new, null, 113));
        Notification::assertSentTo($this->admin, AdminExchangeNotification::class, fn ($n) => $n->event === 'requested');
        Notification::assertSentTo($this->shop, SellerExchangeNotification::class, fn ($n) => $n->event === 'requested');
        $x = $c->exchange;
        $this->assertEquals([100.0, 5.0, 5.0, 95.0], [(float) $x->seller_difference, (float) $x->commission_rate, (float) $x->commission_amount, (float) $x->seller_credit]);
        $this->assertSame(5, $this->stock($new), 'nothing reserved before the approval');

        $this->prepared($c)->assertStatus(422)->assertJsonPath('code', 'awaiting_admin');
        $this->assertEmpty($this->intigo->calls['exchange'] ?? []);

        $this->admin($c, 'approve')->assertOk();
        $this->assertSame(4, $this->stock($new));
        Notification::assertSentTo($this->shop, SellerExchangeNotification::class, fn ($n) => $n->event === 'approved');

        $this->prepared($c, $this->sellerWithPickup())->assertNotFound();
        $this->prepared($c)->assertOk()->assertJsonPath('data.stage', 'shipped');
        $this->prepared($c)->assertStatus(422);
        $this->assertCount(1, $this->intigo->calls['exchange'], 'one parcel only');
        $payload = $this->intigo->calls['exchange'][0];
        $this->assertEquals(113.0, $payload['exchange_price']);
        $this->assertSame($before->intigo_nid ?? DB::table('seller_orders')->where('id', $line->seller_order_id)->value('intigo_nid'), $payload['old_parcel_nid']);
        $this->assertStringContainsString('ÉCHANGE', $payload['description']);
        $this->assertStringContainsString($c->reference, $payload['note']);

        $nid = $c->fresh()->intigo_exchange_nid;
        $this->assertSame(0, SellerAdjustment::where('complaint_id', $c->id)->count(), 'nothing credited before delivery');
        $this->webhook($nid, 5000)->assertOk();
        $this->webhook($nid, 5000, now()->addSecond()->format('Y-m-d\TH:i:s.u') . '+01:00')->assertOk();
        $c->refresh();
        $this->assertSame(Complaint::STATUS_EXCHANGED, $c->status);
        $adj = SellerAdjustment::where('complaint_id', $c->id)->get();
        $this->assertCount(1, $adj, 'a duplicate webhook credits once');
        $this->assertSame(SellerAdjustment::TYPE_EXCHANGE_DIFFERENCE, $adj[0]->type);
        $this->assertEquals(95.0, (float) $adj[0]->amount);
        $cost = ComplaintCost::where('complaint_id', $c->id)->get();
        $this->assertCount(1, $cost);
        $this->assertEquals([9.0, 13.0, 0.0], [(float) $cost[0]->intigo_cost, (float) $cost[0]->recovered_client, (float) $cost[0]->recovered_seller]);

        // The original sale is untouched
        $after = $this->parcel($order->id, $this->shop);
        $this->assertSame([$before->subtotal, $before->commission_amount, $before->seller_net_amount], [$after->subtotal, $after->commission_amount, $after->seller_net_amount]);

        $this->assertSame(9, $this->stock($a), 'old item not back yet');
        $this->as($this->shop)->postJson("/api/seller/exchanges/{$c->id}/returned")->assertOk();
        $this->assertSame(10, $this->stock($a));
        $this->as($this->shop)->postJson("/api/seller/exchanges/{$c->id}/returned")->assertStatus(422);
        $this->assertSame(10, $this->stock($a), 'restocked once');
        $this->admin($c, 'complete')->assertOk()->assertJsonPath('data.stage', 'completed');

        // Marker on the original line, everywhere
        $mine = $this->as($this->customer)->getJson("/api/client/orders/{$order->id}")->assertOk()->json('data.items.0.exchange');
        $this->assertTrue($mine['exchanged']);
        $this->as($this->admin)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('data.items.0.exchange.reference', $c->reference);
        $this->as($this->shop)->getJson("/api/seller/orders/{$line->seller_order_id}")->assertOk();
        $this->as($this->admin)->get("/api/admin/complaints/{$c->id}/return-slip")->assertOk();
        $this->as($this->shop)->get("/api/seller/exchanges/{$c->id}/slip")->assertOk();
        $overview = $this->as($this->admin)->getJson('/api/admin/finance/overview?period=all')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $overview['kpis']['after_sale']['exchange_difference']['count']);
        $kpis = $this->as($this->shop)->getJson('/api/seller/earnings/overview')->assertOk()->json('data.kpis');
        $this->assertEquals(95.0, (float) $kpis['pending_credits']);
        $this->assertEquals(0.0, (float) $kpis['pending_deductions']);

        $statuses = ComplaintEvent::where('complaint_id', $c->id)->orderBy('id')->pluck('status')->all();
        foreach (['requested', 'admin_approved', 'exchange_preparing', 'exchange_in_transit', 'exchanged', 'exchange_returned', 'exchange_completed'] as $step) {
            $this->assertContains($step, $statuses);
        }
    }

    public function test_seller_fault_charges_the_intigo_cost_and_a_defective_item_is_not_restocked(): void
    {
        $s = $this->scenario('damaged_product');
        $c = $this->shipped($s);
        $this->assertEquals(10.0, $this->intigo->calls['exchange'][0]['exchange_price'], 'difference only: the fee is waived');
        $this->webhook($c->intigo_exchange_nid, 5000)->assertOk();

        $charge = SellerAdjustment::where('complaint_id', $c->id)->where('type', SellerAdjustment::TYPE_EXCHANGE_SHIPPING)->firstOrFail();
        $this->assertEquals(-9.0, (float) $charge->amount);
        $cost = ComplaintCost::where('complaint_id', $c->id)->firstOrFail();
        $this->assertEquals([9.0, 0.0, 9.0], [(float) $cost->intigo_cost, (float) $cost->recovered_client, (float) $cost->recovered_seller]);

        $this->admin($c, 'returned')->assertOk();
        $this->assertSame(9, $this->stock($s['a']), 'defective: not back on the shelf');
    }

    public function test_stock_is_given_back_on_rejection_cancellation_and_failure(): void
    {
        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        $this->assertSame(4, $this->stock($s['new']));
        $this->admin($s['c'], 'reject', ['reason' => 'Article utilisé'])->assertOk();
        $this->assertSame(5, $this->stock($s['new']));

        $s = $this->scenario();
        $this->as($this->customer)->patchJson("/api/client/complaints/{$s['c']->id}/cancel")->assertOk();
        $this->assertSame(5, $this->stock($s['new']));

        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        $this->as($this->customer)->patchJson("/api/client/complaints/{$s['c']->id}/cancel")->assertStatus(422);
        $this->admin($s['c'], 'cancel', ['reason' => 'Client injoignable'])->assertOk();
        $this->assertSame(5, $this->stock($s['new']));

        $s = $this->scenario();
        $c = $this->shipped($s);
        $nid = $c->intigo_exchange_nid;
        $this->webhook($nid, 6000)->assertOk();
        $this->webhook($nid, 6900)->assertOk();
        $this->webhook($nid, 6900, now()->addSecond()->format('Y-m-d\TH:i:s.u') . '+01:00')->assertOk();
        $this->assertSame(Complaint::STATUS_EXCHANGE_FAILED, $c->fresh()->status);
        $this->assertSame(5, $this->stock($s['new']), 'given back once');
        $this->assertSame(9, $this->stock($s['a']), 'the client kept the old item');
        $this->assertSame(0, SellerAdjustment::where('complaint_id', $c->id)->count(), 'nothing credited');
        $this->assertSame(1, ComplaintCost::where('complaint_id', $c->id)->count());

        // Retry: held again, a new parcel
        $this->admin($c, 'retry-failed')->assertOk();
        $this->assertSame(4, $this->stock($s['new']));
        $this->prepared($c)->assertOk()->assertJsonPath('data.stage', 'shipped');
    }

    public function test_approval_is_blocked_when_the_stock_is_gone_and_the_replacement_can_be_changed(): void
    {
        $s = $this->scenario();
        $s['new']->update(['stock' => 0]);
        $this->admin($s['c'], 'approve')->assertStatus(422)->assertJsonPath('code', 'out_of_stock');
        $this->assertSame(Complaint::STATUS_REQUESTED, $s['c']->fresh()->status);

        $other = $this->product($this->shop, 50, false, 2);
        $list = $this->as($this->admin)->getJson("/api/admin/exchanges/{$s['c']->id}/suggestions")->assertOk()->json('data.others.data');
        $this->assertContains($other->id, array_column($list, 'product_id'));
        $this->admin($s['c'], 'replacement', ['new_product_id' => $this->product($this->shop, 10)->id])->assertStatus(422);
        $this->admin($s['c'], 'replacement', ['new_product_id' => $other->id])->assertOk()->assertJsonPath('data.exchange.cod', 33);
        $this->admin($s['c'], 'approve')->assertOk();
        $this->assertSame(1, $this->stock($other));
    }

    public function test_send_failures_keep_the_exchange_and_alert_the_admin_then_retry_works(): void
    {
        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        $this->intigo->onExchange = [ScriptedIntigoClient::fails(400, ['detail' => 'old parcel not found'])];
        $this->prepared($s['c'])->assertOk()->assertJsonPath('data.stage', 'preparing');
        $c = $s['c']->fresh();
        $this->assertSame(Complaint::EXCHANGE_SEND_FAILED, $c->exchange_sync_status);
        Notification::assertSentTo($this->admin, AdminExchangeNotification::class, fn ($n) => $n->event === 'send_failed');

        $this->admin($c, 'retry')->assertOk()->assertJsonPath('data.stage', 'shipped');

        // No clear answer: never re-sent by itself, the admin pastes the number
        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        $this->intigo->onExchange = [fn () => throw \App\Services\Intigo\IntigoException::connection('timeout')];
        $this->prepared($s['c'])->assertOk();
        $c = $s['c']->fresh();
        $this->assertSame(Complaint::EXCHANGE_NEEDS_CHECK, $c->exchange_sync_status);
        $count = count($this->intigo->calls['exchange']);
        SendExchangeParcel::dispatch($c->id);
        $this->assertCount($count, $this->intigo->calls['exchange']);
        $this->admin($c, 'nid', ['nid' => 'HAND-' . Str::random(6)])->assertOk()->assertJsonPath('data.stage', 'shipped');
    }

    public function test_preparing_queues_the_send_instead_of_calling_in_the_request(): void
    {
        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        Queue::fake();
        $this->prepared($s['c'])->assertOk()->assertJsonPath('data.stage', 'preparing');
        Queue::assertPushed(SendExchangeParcel::class, 1);
    }

    public function test_a_rate_limit_is_retried_by_the_job_and_creates_one_parcel(): void
    {
        $s = $this->scenario();
        $this->admin($s['c'], 'approve')->assertOk();
        $this->intigo->onExchange = [ScriptedIntigoClient::fails(429, ['detail' => 'slow down'])];
        $this->prepared($s['c'])->assertOk()->assertJsonPath('data.stage', 'preparing');
        $this->assertNull($s['c']->fresh()->exchange_sync_status, 'nothing created: free to try again');
        $this->assertSame(1, count($this->intigo->calls['exchange']));

        SendExchangeParcel::dispatch($s['c']->id);   // the released job runs again
        $this->assertSame(Complaint::STATUS_EXCHANGE_IN_TRANSIT, $s['c']->fresh()->status);
        $this->assertSame(2, count($this->intigo->calls['exchange']));
    }

    public function test_made_to_order_counts_as_available_and_never_moves_stock(): void
    {
        $old = $this->product($this->shop, 30, false, 0);
        $old->update(['is_made_to_order' => true, 'preparation_days' => 3]);
        $new = $this->product($this->shop, 40, false, 0);
        $new->update(['is_made_to_order' => true, 'preparation_days' => 5]);

        $order = $this->delivered([[$old, null, 1]]);
        $line = $this->line($order);
        $this->assertSame(3, $line->preparation_days);
        $this->assertSame(['p'], $this->offered($this->suggestions($line))[$new->id], 'offered with stock 0');

        $c = $this->exchange($this->submit($line, $new, null, 23));
        $this->admin($c, 'approve')->assertOk();
        $this->assertNull(DB::table('exchange_requests')->where('complaint_id', $c->id)->value('stock_reserved_at'));
        $this->assertSame(0, $this->stock($new));
        $this->prepared($c)->assertOk();                    // nothing later needs a held unit
        $this->assertSame(0, $this->stock($new));
        $this->assertSame(0, $this->stock($old));
    }

    public function test_quantity_can_be_partial(): void
    {
        $old = $this->product($this->shop, 30);
        [$a] = $this->variants($old, [10, 10]);
        $new = $this->product($this->shop, 40, false, 5);
        $line = $this->line($this->delivered([[$old, $a, 3]]));

        $this->as($this->customer)->getJson('/api/client/exchanges/suggestions?' . http_build_query($this->choice($line, 'doesnt_fit', 4)))
            ->assertStatus(422)->assertJsonPath('code', 'quantity');
        $c = $this->exchange($this->submit($line, $new, null, 33, 'doesnt_fit', 2));
        $this->assertEquals(20.0, (float) $c->exchange->price_difference);
        $this->admin($c, 'approve')->assertOk();
        $this->assertSame(3, $this->stock($new));
        $this->prepared($c)->assertOk();
        $this->webhook($c->fresh()->intigo_exchange_nid, 5000)->assertOk();
        $this->admin($c, 'returned')->assertOk();
        $this->assertSame(9, $this->stock($a), '10 − 3 bought + 2 back');
        $this->admin($c, 'complete')->assertOk();

        $items = $this->as($this->customer)->getJson("/api/client/exchanges/items?order_id={$line->order_id}")->assertOk()->json('data.items.0');
        $this->assertSame(1, $items['max_quantity'], 'one unit was never exchanged');
    }

    public function test_an_exchange_on_one_seller_leaves_the_other_seller_alone(): void
    {
        $other = $this->sellerWithPickup();
        $a = $this->product($this->shop, 30);
        $b = $this->product($other, 60);
        $new = $this->product($this->shop, 40);
        $order = $this->delivered([[$a, null, 1], [$b, null, 1]]);
        $otherParcel = (array) $this->parcel($order->id, $other);

        $c = $this->exchange($this->submit($this->line($order, $a), $new, null, 23));
        $this->admin($c, 'approve')->assertOk();
        $this->prepared($c, $other)->assertNotFound();
        $this->as($other)->getJson("/api/seller/exchanges/{$c->id}")->assertNotFound();
        $this->assertSame(0, $this->as($other)->getJson('/api/seller/exchanges')->assertOk()->json('counts.total'));
        $this->prepared($c)->assertOk();
        $this->webhook($c->fresh()->intigo_exchange_nid, 5000)->assertOk();

        $this->assertSame(0, SellerAdjustment::where('seller_id', $other->id)->count());
        $this->assertEquals($otherParcel, (array) $this->parcel($order->id, $other));
        $items = $this->as($this->customer)->getJson("/api/client/exchanges/items?order_id={$order->id}")->json('data.items');
        $this->assertTrue(collect($items)->firstWhere('order_item_id', $this->line($order, $b)->id)['eligible']);
    }

    // ── Guest ─────────────────────────────────────────────────────────────────

    public function test_guest_full_flow_with_the_order_token(): void
    {
        PlatformSetting::where('key', GuestCheckout::SETTING_KEY)->delete();
        PlatformSetting::flushCache();
        $old = $this->product($this->shop, 30);
        $new = $this->product($this->shop, 40);
        $cart = Str::random(40);
        $anon = function (array $headers) {
            $this->flushHeaders();
            $this->app['auth']->forgetGuards();
            return $this->withHeaders($headers + ['Accept' => 'application/json']);
        };
        $anon([GuestCheckout::CART_HEADER => $cart])->postJson('/api/cart', ['product_id' => $old->id, 'quantity' => 1])->assertOk();
        $this->travel(CheckoutGuard::RECENT_SECONDS + 1)->seconds();
        $quote = $anon([GuestCheckout::CART_HEADER => $cart])->postJson('/api/checkout/quote', ['phone' => '57252576'])->assertOk()->json('data');
        $res = $anon([GuestCheckout::CART_HEADER => $cart])->postJson('/api/checkout', $this->address() + [
            'payment_method' => 'cod', 'expected_total' => $quote['total'],
        ])->assertCreated()->json();
        $order = Order::findOrFail($res['order_id']);
        $this->deliver($order);
        $line = $this->line($order);
        $token = [GuestOrderAccess::HEADER => $res['tracking_token']];

        $anon($token)->getJson("/api/guest/exchanges/items?order_id={$order->id}")->assertOk()->assertJsonPath('data.items.0.eligible', true);
        $anon($token)->getJson('/api/guest/exchanges/suggestions?' . http_build_query($this->choice($line)))->assertOk()
            ->assertJsonPath('data.others.data.0.product_id', $new->id);
        $anon($token)->postJson('/api/guest/exchanges/quote', $this->choice($line) + ['new_product_id' => $new->id])
            ->assertOk()->assertJsonPath('data.total_to_pay', 23);
        $id = $anon($token)->post('/api/guest/exchanges', $this->choice($line) + [
            'new_product_id' => $new->id, 'expected_total' => 23, 'item_unused_confirmed' => 1,
            'description' => 'La taille ne me convient pas, voir la photo jointe.', 'images' => [UploadedFile::fake()->image('p.jpg')],
        ])->assertCreated()->json('data.id');
        $this->assertNull(Complaint::findOrFail($id)->user_id);
        $anon($token)->getJson("/api/guest/complaints/{$id}")->assertOk()->assertJsonPath('data.exchange.stage', 'requested');
        $anon($token)->patchJson("/api/guest/complaints/{$id}/cancel")->assertOk()->assertJsonPath('data.exchange.stage', 'cancelled');
        // Without the token: nothing
        $anon([])->getJson("/api/guest/exchanges/items?order_id={$order->id}")->assertStatus(404);
    }

    // ── Admin screens ─────────────────────────────────────────────────────────

    public function test_admin_list_settings_slip_upload_and_whatsapp(): void
    {
        $s = $this->scenario();
        $c = $s['c'];
        $list = $this->as($this->admin)->getJson('/api/admin/exchanges?stage=requested&q=' . $s['order']->order_number)->assertOk()->json('data.data');
        $this->assertSame([$c->id], array_column($list, 'id'));
        $this->as($this->admin)->getJson('/api/admin/exchanges/stats')->assertOk();
        $this->assertNotContains($c->id, array_column($this->as($this->admin)->getJson('/api/admin/complaints')->json('data.data'), 'id'));
        $this->as($this->shop)->getJson('/api/admin/exchanges')->assertForbidden();

        $this->as($this->shop)->postJson("/api/seller/exchanges/{$c->id}/problem", ['note' => 'Article introuvable en stock'])->assertOk();
        Notification::assertSentTo($this->admin, AdminExchangeNotification::class, fn ($n) => $n->event === 'seller_problem');

        $this->admin($c, 'approve')->assertOk();
        $show = $this->as($this->admin)->getJson("/api/admin/exchanges/{$c->id}")->assertOk()->json('data');
        $this->assertStringContainsString($c->reference, $show['whatsapp']['text']);
        $this->assertStringContainsString('wa.me', $show['whatsapp']['url']);
        $this->as($this->admin)->postJson("/api/admin/exchanges/{$c->id}/whatsapp-sent")->assertOk()->assertJsonPath('data.whatsapp.count', 1);
        $this->as($this->admin)->post("/api/admin/exchanges/{$c->id}/slip", ['file' => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $this->as($this->shop)->get("/api/seller/exchanges/{$c->id}/slip")->assertOk();

        $this->as($this->admin)->putJson('/api/admin/exchange-settings', ['client_fee' => 15.5, 'enabled' => false])->assertOk()
            ->assertJsonPath('data.client_fee', 15.5)->assertJsonPath('data.enabled', false);
        $this->as($this->shop)->putJson('/api/admin/exchange-settings', ['client_fee' => 1])->assertForbidden();
    }

    public function test_the_seller_never_sees_the_clients_contact_details(): void
    {
        $s = $this->scenario();
        $c = $s['c'];
        $this->admin($c, 'approve')->assertOk();
        $secrets = [$s['order']->recipient_name, $s['order']->phone, '1 rue Test', 'Bab Bhar', $this->customer->email];
        $assertClean = function (string $text, string $where) use ($secrets) {
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString((string) $secret, $text, "{$where} shows {$secret}");
            }
        };

        $assertClean($this->as($this->shop)->getJson('/api/seller/exchanges')->assertOk()->getContent(), 'list');
        $detail = $this->as($this->shop)->getJson("/api/seller/exchanges/{$c->id}")->assertOk();
        $assertClean($detail->getContent(), 'detail');
        $this->assertArrayNotHasKey('client_name', $detail->json('data'));
        $this->assertArrayNotHasKey('wilaya', $detail->json('data'));
        // The old complaint endpoints, which carry the buyer's contact, do not open a smart exchange
        $this->as($this->shop)->getJson("/api/seller/complaints/{$c->id}")->assertNotFound();
        $this->as($this->shop)->patchJson("/api/seller/complaints/{$c->id}/note", ['seller_note' => 'une note assez longue'])->assertNotFound();

        $documents = app(\App\Services\Orders\DeliveryDocumentService::class);
        $slip = view('pdf.exchange-slip', ['slip' => $documents->sellerExchangeSlip($c->fresh()), 'logo' => ''])->render();
        $assertClean($slip, 'seller slip');
        $this->assertStringContainsString($c->reference, $slip);
        $this->assertStringContainsString('22 123 456', view('pdf.exchange-slip', ['slip' => $documents->returnSlip($c->fresh()), 'logo' => ''])->render(), 'the admin slip keeps it');

        foreach (['requested', 'approved'] as $event) {
            $n = new SellerExchangeNotification($c->fresh(), $event);
            $assertClean(json_encode($n->toDatabase($this->shop), JSON_UNESCAPED_UNICODE), "bell {$event}");
            $assertClean((string) $n->toMail($this->shop)->render(), "e-mail {$event}");
        }

        // A hand-attached courier label is shared like a normal bordereau, unless the admin unticks it
        $upload = fn (array $extra) => $this->as($this->admin)->post("/api/admin/exchanges/{$c->id}/slip",
            $extra + ['file' => UploadedFile::fake()->create('label.pdf', 12, 'application/pdf')], ['Accept' => 'application/json'])->assertOk();
        $upload(['share_with_seller' => 0])->assertJsonPath('data.exchange.slip_shared', false);
        Notification::assertNotSentTo($this->shop, SellerExchangeSlipNotification::class);
        $generated = $this->as($this->shop)->get("/api/seller/exchanges/{$c->id}/slip")->assertOk();
        $this->assertStringContainsString('exchange-slip.pdf', (string) $generated->headers->get('content-disposition'));
        $upload([])->assertJsonPath('data.exchange.slip_shared', true);
        Notification::assertSentTo($this->shop, SellerExchangeSlipNotification::class, function ($n) use ($assertClean) {
            $assertClean(json_encode($n->toDatabase($this->shop), JSON_UNESCAPED_UNICODE), 'slip bell');
            $mail = $n->toMail($this->shop);
            $html = (string) $mail->render();
            $assertClean($html, 'slip e-mail');
            $this->assertStringContainsString('/seller/exchanges?id=', $html);
            return !$n->updated && $n->via($this->shop) === ['database', 'mail'] && $n->shouldSend($this->shop, 'mail')
                && $n->toDatabase($this->shop)['icon'] === 'printer';
        });
        $upload([])->assertJsonPath('data.exchange.slip_shared', true);
        Notification::assertSentTo($this->shop, SellerExchangeSlipNotification::class, fn ($n) => $n->updated);
        $shared = $this->as($this->shop)->get("/api/seller/exchanges/{$c->id}/slip")->assertOk();
        $this->assertStringNotContainsString('exchange-slip.pdf', (string) $shared->headers->get('content-disposition'));
    }

    public function test_the_general_form_and_the_item_button_follow_the_exchange_window(): void
    {
        $old = $this->product($this->shop, 30);
        $new = $this->product($this->shop, 40);
        $order = $this->delivered([[$old, null, 1]]);
        $line = $this->line($order);
        DB::table('seller_orders')->where('id', $line->seller_order_id)->update(['delivery_confirmed_at' => now()->subHours(60), 'updated_at' => now()->subHours(60)]);
        DB::table('orders')->where('id', $order->id)->update(['updated_at' => now()->subHours(60)]);
        $form = fn () => $this->as($this->customer)->getJson('/api/client/complaints/eligible-orders')->assertOk()->json();
        $button = fn () => $this->as($this->customer)->getJson("/api/client/orders/{$order->id}")->assertOk()->json('data.items.0.exchange_open');

        $this->assertSame([], $form()['exchange']['orders']);
        $this->assertFalse($button());

        app(ExchangeSettings::class)->update(['window_hours' => 72], null);
        $res = $form();
        $this->assertNotContains($order->id, array_column($res['data'], 'id'), 'the refund window is unchanged');
        $this->assertSame(48, $res['window_hours']);
        $this->assertSame(72, $res['exchange']['window_hours']);
        $this->assertSame([$order->id], array_column($res['exchange']['orders'], 'id'));
        $this->assertTrue($button());
        $this->getJson('/api/exchange-info')->assertOk()->assertJsonPath('data.window_hours', 72)->assertJsonPath('data.exchange_fee', 13);
        $this->assertArrayNotHasKey('intigo_cost', $this->getJson('/api/exchange-info')->json('data'));
        $this->submit($line, $new, null, 23)->assertCreated();
        $this->assertSame([], $form()['exchange']['orders']);

        // A shorter window than the refund one: refund still offered, exchange not
        app(ExchangeSettings::class)->update(['window_hours' => 12], null);
        $this->travel(CheckoutGuard::RECENT_SECONDS + 1)->seconds();
        $old = $this->product($this->shop, 30);
        $other = $this->delivered([[$old, null, 1]]);
        DB::table('seller_orders')->where('order_id', $other->id)->update(['delivery_confirmed_at' => now()->subHours(20)]);
        $res = $form();
        $this->assertContains($other->id, array_column($res['data'], 'id'));
        $this->assertNotContains($other->id, array_column($res['exchange']['orders'], 'id'));
        $this->submit($this->line($other), $new, null, 23)->assertStatus(422)->assertJsonPath('code', 'window_closed');
    }

    public function test_lang_files_of_the_exchange_match_in_the_three_languages(): void
    {
        $keys = fn (string $l) => array_keys(\Illuminate\Support\Arr::dot(require resource_path("lang/{$l}/exchange.php")));
        $this->assertSame($keys('en'), $keys('fr'));
        $this->assertSame($keys('en'), $keys('ar'));
    }
}
