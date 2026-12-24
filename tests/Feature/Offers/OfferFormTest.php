<?php

namespace Tests\Feature\Offers;

use App\Models\QuantityOffer;
use App\Models\User;
use App\Notifications\Offers\OfferPriceCheck;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** What the one-screen offer form sends and reads. Product price 35.000, delivery fee 8.000, 15 %. */
class OfferFormTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    private User $seller;
    private \App\Models\Product $product;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
        $this->seller  = $this->seller('free');
        $this->product = $this->product($this->seller, 35);
    }

    /** @param array<int,string> $totals */
    private function body(array $totals, array $extra = []): array
    {
        $tiers = [];
        foreach ($totals as $q => $v) $tiers[] = ['quantity' => $q, 'value' => $v];
        return $extra + ['product_id' => $this->product->id, 'preset' => QuantityOffer::PRESET_PRICE, 'tiers' => $tiers, 'starts_at' => null, 'ends_at' => null];
    }

    private function preview(array $body)
    {
        return $this->as($this->seller)->withHeaders(['Accept-Language' => 'fr'])->postJson('/api/seller/offers/preview', $body);
    }

    private function publish(array $body): QuantityOffer
    {
        $id = $this->as($this->seller)->postJson('/api/seller/offers', $body)->assertCreated()->json('data.id');
        return QuantityOffer::with('tiers')->find($id);
    }

    private function form(?int $offerId = null): array
    {
        return $this->as($this->seller)->postJson('/api/seller/offers/form', ['product_id' => $this->product->id] + ($offerId ? ['offer_id' => $offerId] : []))
            ->assertOk()->json('data');
    }

    private function stored(QuantityOffer $offer): array
    {
        return $offer->fresh('tiers')->tiers->mapWithKeys(fn ($t) => [$t->quantity => [$t->type, (string) $t->value]])->all();
    }

    public function test_the_form_gets_the_normal_price_and_the_shortcut_prices(): void
    {
        $data = $this->form();
        $this->assertSame(['35.000', false, ['2' => '52.500', '3' => '70.000'], []], [$data['unit_price'], $data['prices_differ'], $data['shortcuts'], $data['current']]);
        $this->assertSame(['L', 'XL'], $data['bigger_sizes']);
        // Both shortcuts together are a valid offer
        $this->publish($this->body([2 => $data['shortcuts'][2], 3 => $data['shortcuts'][3]]));
    }

    public function test_the_live_result_has_what_the_client_pays_and_what_the_seller_receives(): void
    {
        $rows = $this->preview($this->body([2 => '65', 3 => '90']))->assertOk()->json('data');
        $this->assertEquals([73, 65, 9.75, 55.25], [$rows[1]['client_pays'], $rows[1]['products_total'], $rows[1]['commission'], $rows[1]['you_receive']]);
        $this->assertEquals([98, 90, 13.5, 76.5], [$rows[2]['client_pays'], $rows[2]['products_total'], $rows[2]['commission'], $rows[2]['you_receive']]);
        // Delivery is in the client's amount when it is charged separately too
        $this->separateSeller($this->seller);
        $this->assertEquals(73, $this->preview($this->body([2 => '65']))->assertOk()->json('data.1.client_pays'));
    }

    public function test_only_two_or_only_three_pieces_and_commas_or_points(): void
    {
        $this->assertSame([2 => ['total_price', '65.500']], $this->stored($this->publish($this->body([2 => '65,5']))));
        QuantityOffer::where('product_id', $this->product->id)->delete();
        $only3 = $this->publish($this->body([3 => '90.5']));
        $this->assertSame([3 => ['total_price', '90.500']], $this->stored($only3));
        $this->assertSame('active', $only3->status());
        $this->assertNull($only3->starts_at);
        $this->assertNull($only3->ends_at);
    }

    public function test_wrong_prices_say_what_is_allowed_under_their_field(): void
    {
        foreach ([
            [[2 => '70'], 'tiers.2', 'Le prix de 2 pièces doit être inférieur à 70 DT.'],
            [[2 => '34'], 'tiers.2', 'Le prix de 2 pièces doit être d\'au moins 35 DT.'],
            [[3 => '105'], 'tiers.3', 'Pour 3 pièces, indiquez un prix d\'au moins 70 DT et inférieur à 105 DT.'],
            [[3 => '69'], 'tiers.3', 'Pour 3 pièces, indiquez un prix d\'au moins 70 DT et inférieur à 105 DT.'],
            [[2 => '65', 3 => '97,5'], 'tiers.3', 'Pour 3 pièces, indiquez un prix d\'au moins 65 DT et inférieur à 97,500 DT.'],
            [[2 => '65', 3 => '64'], 'tiers.3', 'Pour 3 pièces, indiquez un prix d\'au moins 65 DT et inférieur à 97,500 DT.'],
        ] as [$totals, $field, $message]) {
            $this->assertSame($message, $this->preview($this->body($totals))->assertStatus(422)->json('errors')[$field][0] ?? null, json_encode($totals));
            $this->as($this->seller)->postJson('/api/seller/offers', $this->body($totals))->assertStatus(422);
        }
        // The ends of the range are accepted
        $this->preview($this->body([2 => '65', 3 => '65']))->assertOk();
        $this->preview($this->body([2 => '65', 3 => '97.499']))->assertOk();
        // At least one price, and a number
        $this->preview($this->body([]))->assertStatus(422);
        $this->preview($this->body([2 => 'abc']))->assertStatus(422);
        $this->assertSame(0, QuantityOffer::where('product_id', $this->product->id)->count());
    }

    public function test_an_end_date_is_kept_and_must_be_in_the_future(): void
    {
        $end = now('Africa/Tunis')->addDays(3)->format('Y-m-d\TH:i');
        $this->as($this->seller)->postJson('/api/seller/offers', $this->body([2 => '65'], ['ends_at' => now('Africa/Tunis')->subDay()->format('Y-m-d\TH:i')]))
            ->assertStatus(422)->assertJsonValidationErrors('ends_at');
        $offer = $this->publish($this->body([2 => '65'], ['ends_at' => $end]));
        $this->assertSame($end, $offer->ends_at->setTimezone('Africa/Tunis')->format('Y-m-d\TH:i'));
        // Removing the date from the form removes it; pausing stays paused through an edit
        $this->as($this->seller)->patchJson("/api/seller/offers/{$offer->id}/toggle")->assertOk();
        $this->as($this->seller)->putJson("/api/seller/offers/{$offer->id}", $this->body([2 => '64']))->assertOk()->assertJsonPath('data.status', 'paused');
        $this->assertNull($offer->fresh()->ends_at);
    }

    public function test_a_bigger_parcel_is_saved_per_quantity(): void
    {
        $body = $this->body([2 => '65', 3 => '90']);
        $body['tiers'][1]['parcel_size'] = 'L';
        $offer = $this->publish($body);
        $this->assertSame([null, 'L'], $offer->tiers->pluck('parcel_size')->all());
    }

    public function test_an_old_percentage_offer_opens_with_its_prices_and_changes_only_when_edited(): void
    {
        foreach ([[QuantityOffer::PRESET_SECOND, ['percent' => 30], 2, '59.500'], [QuantityOffer::PRESET_THIRD, [], 3, '70.000']] as [$preset, $data, $q, $total]) {
            QuantityOffer::where('product_id', $this->product->id)->delete();
            $offer = $this->offer($this->product, $preset, $data);
            $before = $this->stored($offer);
            $this->assertSame([(string) $q => $total], $this->form($offer->id)['current']);

            // Saved untouched: the form sends the old type back
            $this->as($this->seller)->putJson("/api/seller/offers/{$offer->id}", ['product_id' => $this->product->id, 'preset' => $preset, 'tiers' => [['quantity' => $q]]] + $data)->assertOk();
            $this->assertSame([$preset, $before], [$offer->fresh()->preset, $this->stored($offer)]);

            // A price is typed: it becomes a fixed total
            $this->as($this->seller)->putJson("/api/seller/offers/{$offer->id}", $this->body([$q => '60']))->assertStatus($q === 2 ? 200 : 422);
            $this->as($this->seller)->putJson("/api/seller/offers/{$offer->id}", $this->body([$q => $q === 2 ? '60' : '80']))->assertOk();
            $this->assertSame([QuantityOffer::PRESET_PRICE, [$q => ['total_price', $q === 2 ? '60.000' : '80.000']]], [$offer->fresh()->preset, $this->stored($offer)]);
        }
    }

    public function test_variants_with_different_prices_take_a_percentage_only(): void
    {
        $this->variant($this->product, 'small');
        $this->variant($this->product, 'large', 45);
        $data = $this->form();
        $this->assertSame([true, '35.000'], [$data['prices_differ'], $data['unit_price']]);
        $this->preview($this->body([2 => '65']))->assertStatus(422);
        $offer = $this->publish(['product_id' => $this->product->id, 'preset' => QuantityOffer::PRESET_SECOND, 'percent' => 40, 'tiers' => [['quantity' => 2]]]);
        $this->assertSame([2 => ['percent_unit', '40.000']], $this->stored($offer));
        $this->assertSame([], $this->form($offer->id)['current']);
    }

    public function test_a_price_change_keeps_the_typed_prices_and_tells_the_seller_once(): void
    {
        $offer = $this->publish($this->body([2 => '65', 3 => '90']));
        $this->product->update(['stock' => 40]);
        $this->product->update(['price' => '35.000']);
        Notification::assertNothingSent();

        $this->product->update(['price' => 30]);
        Notification::assertSentTo($this->seller, OfferPriceCheck::class);
        $this->assertSame([2 => ['total_price', '65.000'], 3 => ['total_price', '90.000']], $this->stored($offer));
        // 65 and 90 are no longer cheaper than 2 and 3 × 30: buyers see no offer
        $this->assertNull($this->postJson("/api/products/{$this->product->id}/offer")->assertOk()->json('data'));
    }

    public function test_a_percentage_offer_follows_the_price_without_a_notice(): void
    {
        $this->offer($this->product);
        $this->product->update(['price' => 30]);
        Notification::assertNotSentTo($this->seller, OfferPriceCheck::class);
    }

    public function test_the_admin_form_reads_the_same_figures(): void
    {
        $who = ['seller_id' => $this->seller->id, 'product_id' => $this->product->id];
        $this->assertSame('35.000', $this->as($this->admin)->postJson('/api/admin/offers/form', $who)->assertOk()->json('data.unit_price'));
        $rows = $this->as($this->admin)->postJson('/api/admin/offers/preview', $this->body([2 => '65'], $who))->assertOk()->json('data');
        $this->assertEquals([73, 9.75, 55.25], [$rows[1]['client_pays'], $rows[1]['commission'], $rows[1]['you_receive']]);
        $this->assertSame('The price of 2 pieces must be under 70 DT.',
            $this->as($this->admin)->postJson('/api/admin/offers/preview', $this->body([2 => '70'], $who))->assertStatus(422)->json('errors')['tiers.2'][0]);
        $this->as($this->seller('free'))->postJson('/api/seller/offers/form', ['product_id' => $this->product->id])->assertStatus(403);
    }
}
