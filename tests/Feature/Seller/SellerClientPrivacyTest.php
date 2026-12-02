<?php

namespace Tests\Feature\Seller;

use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Notifications\ComplaintCreatedNotification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Intigo\IntigoTestHelpers;
use Tests\TestCase;

/**
 * A seller sees a client as on a normal order: name and governorate. Never an
 * e-mail, a phone number or a street address: returns, old-flow exchanges,
 * the bell, the dashboard, analytics and the order screens.
 */
class SellerClientPrivacyTest extends TestCase
{
    use DatabaseTransactions, IntigoTestHelpers;

    private const PHONE = '29876543';
    private const STREET = '77 impasse Confidentielle';

    private User $shop;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpIntigo();
        Storage::fake('public');
        Cache::flush();
        // Old-flow exchanges still exist and are followed on the Returns page
        config(['exchanges.legacy_intake' => true]);
        $this->shop = $this->sellerWithPickup(3, 'black');
        $this->customer->forceFill(['email' => 'secret.client.' . Str::random(6) . '@private.test', 'phone' => self::PHONE])->save();
    }

    private function assertNoContact(string $body, string $where): void
    {
        $body = str_replace(['\\/', ' '], ['/', ''], $body);
        foreach ([$this->customer->email, self::PHONE, str_replace(' ', '', self::STREET)] as $secret) {
            $this->assertStringNotContainsString($secret, $body, "{$where} shows {$secret}");
        }
        $this->assertDoesNotMatchRegularExpression('/"(email|phone|phone_secondary|guest_phone|guest_email|address|client_email)":"[^"]/', $this->withoutOwn($body), "{$where} has a contact field");
    }

    /** The seller's own contact is theirs to see. */
    private function withoutOwn(string $body): string
    {
        return str_replace([$this->shop->email, (string) $this->shop->phone], '', preg_replace('/"(email|phone)":"(' . preg_quote($this->shop->email, '/') . '|' . preg_quote((string) $this->shop->phone, '/') . ')"/', '', $body));
    }

    private function get200(string $url): string
    {
        return $this->as($this->shop)->getJson($url)->assertOk()->getContent();
    }

    private function deliveredOrder(): Order
    {
        $product = $this->product($this->shop, 30);
        $this->addToCart($product, 1);
        $quote = $this->quote();
        $id = $this->as($this->customer)->postJson('/api/checkout', [
            'recipient_name' => 'Amel Privee', 'wilaya' => 'Tunis', 'delegation' => 'Bab Bhar', 'address' => self::STREET,
            'postal_code' => '1000', 'phone' => self::PHONE, 'payment_method' => 'cod', 'expected_total' => $quote['total'],
        ])->assertCreated()->json('order_id');
        DB::table('seller_orders')->where('order_id', $id)->update(['status' => 'delivered', 'delivery_confirmed_at' => now(), 'updated_at' => now()]);
        DB::table('orders')->where('id', $id)->update(['status' => 'delivered', 'updated_at' => now()]);
        return Order::findOrFail($id);
    }

    private function complaint(Order $order, string $resolution): Complaint
    {
        $line = OrderItem::where('order_id', $order->id)->firstOrFail();
        $id = $this->as($this->customer)->post('/api/client/complaints', [
            'order_id' => $order->id, 'complaint_type' => 'damaged_product', 'resolution_type' => $resolution,
            'description' => 'Article abîmé à la réception, voir la photo.', 'items' => [['order_item_id' => $line->id, 'quantity' => 1]],
            'images' => [UploadedFile::fake()->image('p.jpg')],
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        return Complaint::findOrFail($id);
    }

    public function test_returns_and_old_exchanges_show_name_and_governorate_only(): void
    {
        foreach (['return_refund', 'exchange'] as $resolution) {
            $c = $this->complaint($this->deliveredOrder(), $resolution);

            $this->assertNoContact($this->get200('/api/seller/complaints'), "{$resolution} list");
            $detail = $this->get200("/api/seller/complaints/{$c->id}");
            $this->assertNoContact($detail, "{$resolution} detail");
            $data = json_decode($detail, true)['data'];
            $this->assertSame($this->customer->name, $data['buyer']['name']);
            $this->assertSame('Tunis', $data['buyer']['wilaya']);
            $this->assertSame(['id', 'name'], array_keys($data['user']));

            // Every answer to a seller action, not only the reads
            $note = $this->as($this->shop)->patchJson("/api/seller/complaints/{$c->id}/note", ['seller_note' => 'Nous regardons votre demande.'])->assertOk();
            $this->assertNoContact($note->getContent(), "{$resolution} note");
            $approve = $this->as($this->shop)->patchJson("/api/seller/complaints/{$c->id}/approve", ['seller_note' => 'ok'])->assertOk();
            $this->assertNoContact($approve->getContent(), "{$resolution} approve");
        }

        $c = $this->complaint($this->deliveredOrder(), 'return_refund');
        $reject = $this->as($this->shop)->patchJson("/api/seller/complaints/{$c->id}/reject", ['rejection_reason' => 'Article utilisé, désolé.'])->assertOk();
        $this->assertNoContact($reject->getContent(), 'reject');
    }

    public function test_the_bell_never_carries_the_clients_e_mail_even_for_older_rows(): void
    {
        $c = $this->complaint($this->deliveredOrder(), 'return_refund');
        $n = new ComplaintCreatedNotification($c, $this->customer);
        $this->assertNull($n->toDatabase($this->shop)['client_email']);
        $this->assertSame($this->customer->email, $n->toDatabase($this->admin)['client_email'], 'the admin keeps it');
        $this->assertNoContact((string) json_encode($n->toMail($this->shop)->toArray()), 'e-mail');

        // A row saved by the previous version
        DB::table('notifications')->insert([
            'id' => (string) Str::uuid(), 'type' => ComplaintCreatedNotification::class, 'notifiable_type' => User::class,
            'notifiable_id' => $this->shop->id, 'audience' => 'seller', 'category' => 'complaints',
            'data' => json_encode(['type' => 'complaint_created', 'title' => 'x', 'body' => 'y', 'client_email' => $this->customer->email]),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertNoContact($this->get200('/api/notifications?audience=seller&per_page=100'), 'bell');
    }

    public function test_order_actions_answer_without_the_clients_contact(): void
    {
        $order = $this->deliveredOrder();
        $so = DB::table('seller_orders')->where('order_id', $order->id)->value('id');

        $paid = $this->as($this->shop)->patchJson("/api/seller/orders/{$so}/payment", ['payment_status' => 'refunded'])->assertOk();
        $this->assertNoContact($paid->getContent(), 'payment');

        DB::table('seller_orders')->where('id', $so)->update(['status' => 'confirmed', 'admin_confirmed_at' => now(), 'prepared_at' => null, 'payment_status' => 'unpaid']);
        $prepared = $this->as($this->shop)->postJson("/api/seller/orders/{$so}/prepared")->assertOk();
        $this->assertNoContact($prepared->getContent(), 'prepared');
        $same = $this->as($this->shop)->patchJson("/api/seller/orders/{$so}/status", ['status' => 'cancelled']);
        $this->assertNoContact($same->getContent(), 'status');
    }

    public function test_dashboard_analytics_and_order_screens_carry_no_contact(): void
    {
        $order = $this->deliveredOrder();
        $so = DB::table('seller_orders')->where('order_id', $order->id)->value('id');

        $dashboard = $this->get200('/api/seller/dashboard');
        $this->assertNoContact($dashboard, 'dashboard');
        $this->assertStringContainsString($this->customer->name, $dashboard, 'the name stays');

        $customers = $this->get200('/api/seller/analytics/customers');
        $this->assertNoContact($customers, 'analytics customers');
        $this->assertStringContainsString($this->customer->name, $customers);

        foreach (['/api/seller/orders', "/api/seller/orders/{$so}", '/api/seller/earnings/orders', "/api/seller/earnings/orders/{$so}/details"] as $url) {
            $this->assertNoContact($this->get200($url), $url);
        }
    }
}
