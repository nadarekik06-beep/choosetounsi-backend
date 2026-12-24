<?php

namespace App\Services\Offers;

use App\Models\Product;
use App\Models\QuantityOffer;
use App\Services\Delivery\DeliveryMode;
use App\Services\Delivery\DeliverySettings;
use App\Services\PromotionService;
use App\Support\Millimes;
use App\Support\ParcelSize;
use Carbon\Carbon;

/**
 * The quantity offers a client can use right now, for product lists (/deals and
 * a store's "Special offers"): for each product, its best offer card ("3 pieces
 * for 99 DT, save 15 DT").
 *
 * A list cannot afford the per-product calculator (dozens of queries each), so
 * the card's total is worked out here from the same parts: OfferCalculator on the
 * base prices, the promotion price when it is cheaper, and one parcel fee. Only
 * what the client pays: no commission. A fixed number of queries whatever the
 * number of offers, and nothing cached, so a paused or ended offer is gone at once.
 * tests/Feature/Offers/OfferListingTest.php holds it equal to OfferBlocks' cards.
 */
class OfferListing
{
    public function __construct(
        private PromotionService $promotions,
        private DeliverySettings $delivery,
        private DeliveryMode $modes,
    ) {}

    /** @return array<int, array> product_id => best card, newest offers first */
    public function cards(?int $sellerId = null): array
    {
        $offers = QuantityOffer::with('tiers')->liveAt(Carbon::now())
            ->when($sellerId, fn ($q) => $q->whereIn('product_id', Product::query()->where('seller_id', $sellerId)->select('id')))
            ->orderBy('id')->get()->keyBy('product_id');       // newest wins, as on the product page
        if ($offers->isEmpty()) {
            return [];
        }
        $products = Product::available()->whereIn('id', $offers->keys())
            ->with(['variants' => fn ($q) => $q->where('is_active', true)])->get();
        $promotions = $this->promotions->activePromotionsFor($products->modelKeys());

        $out = [];
        foreach ($products as $product) {
            $card = $this->best($product, $offers[$product->id], $promotions[$product->id] ?? null);
            if ($card) {
                $out[$product->id] = $card;
            }
        }
        return collect($out)->sortByDesc('offer_id')->all();
    }

    private function best(Product $product, QuantityOffer $offer, $promotion): ?array
    {
        // A flash sale pauses the offer
        if ($promotion && $promotion->type === 'flash_sale') {
            return null;
        }
        $rules = QuantityOfferService::rules($offer);
        if (!$rules) {
            return null;
        }
        // What can be bought, cheapest first: [base price, price paid without the offer, units in stock]
        $lines = [];
        foreach ($product->variants->isEmpty() ? [null] : $product->variants as $variant) {
            $base = PromotionService::basePrice($product, $variant);
            $paid = $this->promotions->priceWith($product, $base, $variant?->id, $promotion)['final_price'];
            $lines[] = [
                'base'  => Millimes::of($base),
                'paid'  => Millimes::of($paid),
                'stock' => max(0, (int) $product->orderableUnits($variant)),
                'id'    => (int) ($variant?->id ?? 0),
            ];
        }
        usort($lines, fn ($a, $b) => [$a['base'], $a['id']] <=> [$b['base'], $b['id']]);
        $differ = count(array_unique(array_column($lines, 'base'))) > 1;
        $inStock = array_sum(array_column($lines, 'stock'));

        $productSize = ParcelSize::normalize($product->parcel_size);
        $productFee  = $this->delivery->forSize($productSize)['client_fee'];
        $apart       = $this->modes->isSeparate($product->seller_id) ? $productFee : 0;

        $best = null;
        foreach ($offer->tiers as $tier) {
            $n = (int) $tier->quantity;
            if ($inStock < $n) continue;

            $bases = $paid = [];
            foreach ($lines as $line) {
                for ($i = 0; $i < $line['stock'] && count($bases) < $n; $i++) {
                    $bases[] = $line['base'];
                    $paid[]  = $line['paid'];
                }
            }
            if (!OfferCalculator::neverGoesDown(min($bases), $rules)) continue;
            $price = OfferCalculator::price($bases, $rules);
            if ($price['discount_m'] <= 0) continue;

            $size = ParcelSize::largest(array_filter([$productSize, OfferCalculator::sizeFor($n, $rules)]));
            $total  = $price['total_m'] + $this->delivery->forSize($size)['client_fee'] - $apart;
            $normal = array_sum($paid) + $productFee - $apart;
            if ($total >= $normal) continue;               // not really cheaper (promotion, bigger parcel)

            if (!$best || $total * $best['quantity'] < $best['total_m'] * $n) {
                $best = ['quantity' => $n, 'total_m' => $total, 'savings_m' => $normal - $total];
            }
        }
        if (!$best) {
            return null;
        }
        return [
            'offer_id' => (int) $offer->id,
            'quantity' => $best['quantity'],
            'total'    => Millimes::toFloat($best['total_m']),
            'savings'  => Millimes::toFloat($best['savings_m']),
            // Colors / sizes at different prices: the total shown is the cheapest mix
            'from'     => $differ,
        ];
    }
}
