<?php

namespace Tests\Feature\Offers;

use App\Models\Product;
use App\Models\QuantityOffer;
use App\Models\User;
use App\Services\Offers\OfferBlocks;
use App\Services\Offers\OfferListing;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Quantity offers in product lists (/deals, a store's special offers): only the
 * ones usable right now, each product once, and the same total as the product page.
 */
class OfferListingTest extends TestCase
{
    use DatabaseTransactions, OfferTestHelpers;

    private const TIERS = ['tiers' => [['quantity' => 2, 'value' => '65'], ['quantity' => 3, 'value' => '90']]];

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
        $this->setUpOffers();
    }

    private function priced(Product $product, array $tiers = self::TIERS): QuantityOffer
    {
        return $this->offer($product, QuantityOffer::PRESET_PRICE, $tiers);
    }

    /** The listing card must be one of the product page's cards: its best one. */
    private function assertSameAsProductPage(Product $product, string $case): array
    {
        $card  = app(OfferListing::class)->cards()[$product->id] ?? null;
        $block = app(OfferBlocks::class)->forProduct($product->fresh(), []);
        $best  = $block ? collect($block['cards'])->firstWhere('best', true) : null;

        $this->assertNotNull($card, "{$case}: listed");
        $this->assertNotNull($best, "{$case}: on the product page");
        $this->assertSame(
            [$best['quantity'], (float) $best['total'], (float) $best['savings'], $best['from']],
            [$card['quantity'], (float) $card['total'], (float) $card['savings'], $card['from']],
            $case
        );
        return $card;
    }

    private function listed(Product $product): bool
    {
        return isset(app(OfferListing::class)->cards()[$product->id]);
    }

    public function test_the_amounts_are_the_product_pages(): void
    {
        foreach (['included', 'separate'] as $mode) {
            $seller = $this->seller('free');
            if ($mode === 'separate') $this->separateSeller($seller);

            $plain = $this->product($seller, 35);
            $this->priced($plain);
            $card = $this->assertSameAsProductPage($plain, "{$mode} plain");
            $this->assertSame([3, $mode === 'separate' ? 90.0 : 98.0, 15.0], [$card['quantity'], $card['total'], $card['savings']]);

            // Colors at different prices: "from" the cheapest mix
            $mixed = $this->product($seller, 40);
            $this->variant($mixed, 'red');
            $this->variant($mixed, 'blue', 30);
            $this->offer($mixed);
            $this->assertTrue($this->assertSameAsProductPage($mixed, "{$mode} mixed prices")['from']);

            // A tier that needs a bigger parcel pays its fee
            $big = $this->product($seller, 35);
            $this->priced($big, ['tiers' => [['quantity' => 2, 'value' => '65', 'parcel_size' => 'L'], ['quantity' => 3, 'value' => '90', 'parcel_size' => 'L']]]);
            $this->assertSameAsProductPage($big, "{$mode} bigger parcel");

            // A promotion weaker than the offer: the offer still saves, against the promo price
            $promoted = $this->product($seller, 35);
            $this->priced($promoted);
            $this->promotion($promoted, 'discount', 5);
            $this->assertSameAsProductPage($promoted, "{$mode} weak promotion");

            // Limited stock: only the quantities it can supply
            $few = $this->product($seller, 35, false, 2);
            $this->priced($few);
            $this->assertSame(2, $this->assertSameAsProductPage($few, "{$mode} stock of 2")['quantity']);
        }
    }

    public function test_offers_the_client_cannot_use_are_not_listed(): void
    {
        $seller = $this->seller('free');
        $make = function (int $stock = 20) use ($seller) {
            $p = $this->product($seller, 35, false, $stock);
            return [$p, $this->priced($p)];
        };

        [$paused, $offer] = $make();
        $this->assertTrue($this->listed($paused));
        $offer->update(['is_active' => false]);
        $this->assertFalse($this->listed($paused), 'paused: gone at once');

        [$expired, $offer] = $make();
        $offer->update(['ends_at' => now()->subMinute()]);
        $this->assertFalse($this->listed($expired), 'ended');

        [$later, $offer] = $make();
        $offer->update(['starts_at' => now()->addDay()]);
        $this->assertFalse($this->listed($later), 'not started');

        [$empty] = $make(1);
        $this->assertFalse($this->listed($empty), 'not enough stock for 2');

        [$flash] = $make();
        $this->promotion($flash, 'flash_sale', 10);
        $this->assertFalse($this->listed($flash), 'flash sale pauses the offer');

        [$cheaper] = $make();
        $this->promotion($cheaper, 'discount', 40);
        $this->assertFalse($this->listed($cheaper), 'the promotion is already better');

        [$hidden] = $make();
        DB::table('products')->where('id', $hidden->id)->update(['is_approved' => false]);
        $this->assertFalse($this->listed($hidden), 'not approved');
    }

    public function test_the_store_list_and_the_deals_page(): void
    {
        $seller = $this->seller('free');
        $other  = $this->seller('free');
        $mine   = $this->product($seller, 35);
        $theirs = $this->product($other, 35);
        $this->priced($mine);
        $this->priced($theirs);
        $both = $this->product($seller, 35);
        $this->priced($both);
        $this->promotion($both, 'discount', 5);

        $rows = $this->getJson("/api/offers/products?seller_id={$seller->id}")->assertOk()->json('data');
        $this->assertEqualsCanonicalizing([$mine->id, $both->id], array_column($rows, 'id'));
        $this->assertNotEmpty($rows[0]['offer_badge']);
        $this->assertEquals(3, $rows[0]['quantity_offer']['quantity']);

        $without = $this->seller('free');
        $this->assertSame([], $this->getJson("/api/offers/products?seller_id={$without->id}")->assertOk()->json('data'));

        $deals = collect($this->getJson('/api/deals')->assertOk()->json('data.products'));
        foreach ([$mine, $theirs, $both] as $p) {
            $this->assertSame(1, $deals->where('id', $p->id)->count(), "product {$p->id} once");
        }
        $this->assertNotNull($deals->firstWhere('id', $both->id)['deal'], 'the promotion stays on its card');
        $this->assertNotNull($deals->firstWhere('id', $both->id)['quantity_offer']);

        // Paused: gone from the next request, although the promotions list is cached
        QuantityOffer::where('product_id', $mine->id)->first()->update(['is_active' => false]);
        $deals = collect($this->getJson('/api/deals')->json('data.products'));
        $this->assertNull($deals->firstWhere('id', $mine->id));
    }

    public function test_price_lookups_do_not_use_up_the_write_limit(): void
    {
        config(['app.api_writes_per_minute' => 2, 'app.api_quotes_per_minute' => 50]);
        $product = $this->product($this->seller('free'), 35);
        $this->priced($product);
        $this->as($this->customer);
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/checkout/quote', ['product_id' => $product->id, 'quantity' => 1])->assertOk();
            $this->postJson("/api/products/{$product->id}/offer", ['pieces' => [['variant_id' => null, 'quantity' => 2]]])->assertOk();
        }
        // The write budget is still whole
        $this->postJson('/api/coupons/validate', [])->assertStatus(422);
    }

    public function test_the_number_of_queries_does_not_grow_with_the_offers(): void
    {
        $seller = $this->seller('free');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            app(OfferListing::class)->cards();
            DB::disableQueryLog();
            return count(DB::getQueryLog());
        };
        $add = function (int $n) use ($seller) {
            for ($i = 0; $i < $n; $i++) {
                $p = $this->product($seller, 35);
                $this->variant($p, "v{$i}");
                $this->priced($p);
            }
        };
        $add(1);
        $count();                  // settings caches warm up
        $one = $count();
        $add(5);
        $this->assertSame($one, $count());
        $this->assertLessThanOrEqual(8, $one);
    }
}
