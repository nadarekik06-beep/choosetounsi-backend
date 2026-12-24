<?php

namespace App\Services\Offers;

use App\Models\Cart;
use App\Models\Pack;
use App\Models\Product;
use App\Services\Delivery\DeliveryMode;
use App\Services\Delivery\DeliverySettings;
use App\Services\Orders\OrderPricing;
use App\Services\Orders\PricingException;
use App\Services\Pricing\PricingService;
use App\Services\PromotionService;
use App\Support\Millimes;
use App\Support\Multicolor;
use App\Support\ParcelSize;
use Illuminate\Support\Collection;

/**
 * What the storefront shows about offers and packs. Every amount comes from
 * OrderPricing (the calculator of orders); the frontend only displays them.
 *
 * A card's total is the product's own price for that many pieces: what one
 * parcel of only these pieces costs, without a separate delivery fee (shown
 * apart, as today). A bigger parcel asked by a tier stays inside the total.
 */
class OfferBlocks
{
    public function __construct(
        private QuantityOfferService $offers,
        private OrderPricing $pricing,
        private PricingService $display,
        private DeliverySettings $delivery,
    ) {}

    /**
     * @param  array<int, int> $current variant id (0 = not chosen) => quantity
     * @return array|null null when there is no offer to show (none live, flash sale,
     *                    promotion better, product not orderable)
     */
    public function forProduct(Product $product, array $current): ?array
    {
        $offer = $this->offers->liveFor([$product->id])[$product->id] ?? null;
        if (!$offer || !$product->is_approved || !$product->is_active) {
            return null;
        }
        $variants = $product->variants()->where('is_active', true)->with('attributeOptions.attribute')->get()->keyBy('id');

        // The pieces chosen so far, one entry per unit. A variant product's piece
        // without a (valid) variant is a piece the buyer has not chosen yet.
        $units = [];
        $asked = 0;
        foreach ($current as $id => $qty) {
            for ($i = 0; $i < min(100, (int) $qty) && $asked < 100; $i++, $asked++) {
                if ($variants->isEmpty()) $units[] = 0;
                elseif ($variants->has((int) $id)) $units[] = (int) $id;
            }
        }
        $pricesDiffer = count(QuantityOfferService::unitPrices($product)) > 1;

        $price = function (int $n) use ($product, $variants, $units, $pricesDiffer): ?array {
            $chosen = array_slice($units, 0, $n);
            $missing = $n - count($chosen);
            if ($missing > 0) {
                $chosen = array_merge($chosen, $this->placeholders($product, $variants, $chosen, $missing));
            }
            $card = $this->priceUnits($product, $variants, $chosen);
            // "From X DT": the pieces still to choose could cost more
            return $card ? $card + ['from' => $pricesDiffer && $missing > 0] : null;
        };

        // Buyers may mix colors and sizes: a quantity is open while the stock of
        // all variants together can supply it
        $stock = fn (int $n) => $variants->isEmpty()
            ? $product->canSupply($n)
            : $variants->sum(fn ($v) => max(0, (int) $product->orderableUnits($v))) >= $n;

        // "1 piece" and the quantities the seller filled, nothing else
        $tierQuantities = $offer->tiers->pluck('quantity')->map(fn ($q) => (int) $q)->all();
        $cards = [];
        foreach (array_merge([1], $tierQuantities) as $n) {
            $card = $price($n);
            if (!$card) return null;
            // A tier that is not cheaper than what the buyer already gets is hidden
            if ($n > 1 && $card['savings_m'] <= 0) continue;
            $card['available'] = $stock($n);
            $cards[$n] = $card;
        }
        ksort($cards);
        $saving = array_filter($cards, fn ($c) => $c['savings_m'] > 0);
        if (!$saving) {
            return null;
        }
        $open = array_filter($saving, fn ($c) => $c['available']) ?: $saving;
        $best = array_key_first(collect($open)->sortBy(fn ($c) => $c['total_m'] / $c['quantity'])->all());

        $count     = $asked;
        $selection = $count > 0 ? $price($count) : null;
        $next      = $count > 0 && $count < 100 ? $price($count + 1) : null;

        return [
            'product_id'   => $product->id,
            'product_name' => $product->name,
            'product_slug' => $product->slug,
            'offer_id'     => $offer->id,
            'preset'       => $offer->preset,
            'label'        => QuantityOfferService::label($offer->preset, QuantityOfferService::rules($offer)),
            'quantity'     => $count,
            'cards'        => array_values(array_map(fn ($c, $n) => $this->shown($c) + ['best' => $n === $best], $cards, array_keys($cards))),
            'selection'    => $selection ? $this->shown(['available' => $stock($count)] + $selection) : null,
            // One more piece is worth suggesting only when it saves more
            'next'         => $next && $stock($count + 1) && $next['savings_m'] > ($selection['savings_m'] ?? 0)
                ? ['quantity' => $count + 1, 'add_amount' => Millimes::toFloat($next['total_m'] - $selection['total_m']), 'savings' => Millimes::toFloat($next['savings_m'])]
                : null,
            'variants'     => $variants->values()->map(function ($v) use ($product) {
                Multicolor::applyToVariant($v);
                return [
                    'id'    => $v->id,
                    'label' => $v->attributeOptions->pluck('value')->join(' / '),
                    'stock' => $product->orderableUnits($v),
                ];
            })->all(),
        ];
    }

    /**
     * Stand-ins for the pieces not chosen yet: the cheapest ones still in stock
     * after those already chosen, so the price shown is a real "from" price.
     *
     * @param  int[] $chosen
     * @return int[] variant ids (0 for a product without variants)
     */
    private function placeholders(Product $product, Collection $variants, array $chosen, int $missing): array
    {
        if ($variants->isEmpty()) {
            return array_fill(0, $missing, 0);
        }
        $cheapest = $variants->sortBy(fn ($v) => [Millimes::of(PromotionService::basePrice($product, $v)), $v->id])->values();
        $used = array_count_values($chosen);
        $out = [];
        foreach ($cheapest as $v) {
            $free = max(0, (int) $product->orderableUnits($v) - ($used[$v->id] ?? 0));
            for ($i = 0; $i < $free && count($out) < $missing; $i++) $out[] = (int) $v->id;
        }
        while (count($out) < $missing) $out[] = (int) $cheapest->first()->id;
        return $out;
    }

    /** One block per product (with a live offer) among the cart's product rows. */
    public function forCart(Collection $rows): array
    {
        $blocks = [];
        foreach ($rows->filter(fn (Cart $r) => !$r->isOrphan() && !$r->isPack() && $r->product)->groupBy('product_id') as $group) {
            $current = [];
            foreach ($group as $row) {
                $current[(int) $row->variant_id] = ($current[(int) $row->variant_id] ?? 0) + (int) $row->quantity;
            }
            if ($block = $this->forProduct($group->first()->product, $current)) {
                $blocks[] = $block + ['cart_item_ids' => $group->pluck('id')->values()->all()];
            }
        }
        return $blocks;
    }

    /** Same, from a quote's product lines (checkout, buy now included). */
    public function forQuote(array $quote): array
    {
        $byProduct = [];
        foreach ($quote['parcels'] as $parcel) {
            foreach ($parcel['lines'] as $line) {
                if ($line['kind'] !== 'product') continue;
                $id = (int) ($line['variant']->id ?? 0);
                $byProduct[$line['product']->id]['product'] = $line['product'];
                $byProduct[$line['product']->id]['current'][$id] = ($byProduct[$line['product']->id]['current'][$id] ?? 0) + $line['quantity'];
                $byProduct[$line['product']->id]['cart_ids'][] = $line['cart_id'];
            }
        }
        $blocks = [];
        foreach ($byProduct as $entry) {
            if ($block = $this->forProduct($entry['product'], $entry['current'])) {
                $blocks[] = $block + ['cart_item_ids' => array_values(array_filter($entry['cart_ids']))];
            }
        }
        return $blocks;
    }

    /**
     * What quantity offers take off the cart drawer's totals, per shop: the
     * difference between the same cart priced without and with them, so the
     * drawer's lines, this amount and the total always add up.
     *
     * @return array<int, int> seller id (0 = platform) => millimes
     */
    public function cartSavings(Collection $rows, ?int $userId): array
    {
        try {
            $with = $this->pricing->forCartPreview($rows, $userId);
            if (!$with || $with['offer_discount_m'] <= 0) {
                return [];
            }
            $without = $this->pricing->forCartPreview($rows, $userId, false);
        } catch (PricingException $e) {
            return [];
        }
        $totals = fn (array $q) => collect($q['parcels'])->mapWithKeys(fn ($p) => [(int) $p['seller_id'] => $p['parcel_total_m']])->all();
        $before = $totals($without);
        $out = [];
        foreach ($totals($with) as $sellerId => $total) {
            if ($before[$sellerId] > $total) $out[$sellerId] = $before[$sellerId] - $total;
        }
        return $out;
    }

    /** "Disponible aussi en pack": at most 2 active, approved packs in stock that hold this product. */
    public function packsFor(Product $product): array
    {
        return Pack::where('is_active', true)->where('is_approved', true)
            ->whereHas('items', fn ($q) => $q->where('product_id', $product->id))
            ->with(['items' => fn ($q) => $q->orderBy('order'), 'items.product.primaryImage', 'items.product.variants'])
            ->orderByDesc('id')->limit(10)->get()
            ->filter(fn (Pack $pack) => $pack->items->every(fn ($i) => $i->product && $i->product->is_approved && $i->product->is_active)
                && ($pack->is_made_to_order || $pack->available_stock > 0))
            ->take(2)->values()
            ->map(fn (Pack $pack) => [
                'id'        => $pack->id,
                'name'      => $pack->name,
                'slug'      => $pack->slug,
                'image_url' => $pack->image_url,
                'products'  => $pack->items->map(fn ($i) => ['name' => $i->product->name, 'quantity' => (int) $i->quantity])->values()->all(),
            ] + $this->display->packClient($pack))
            ->all();
    }

    /** @param int[] $chosen variant id per unit */
    private function priceUnits(Product $product, Collection $variants, array $chosen): ?array
    {
        $pieces = [];
        $available = true;
        foreach (array_count_values($chosen) as $variantId => $quantity) {
            $variant = $variantId ? $variants->get($variantId) : null;
            if ($variants->isNotEmpty() && !$variant) return null;
            $pieces[]  = ['variant' => $variant, 'quantity' => $quantity];
            $available = $available && $product->canSupply($quantity, $variant);
        }
        try {
            $with    = $this->pricing->forPieces($product, $pieces);
            $without = $this->pricing->forPieces($product, $pieces, false);
        } catch (PricingException $e) {
            return null;
        }
        // Separate mode: the product size's fee is shown apart, as today
        $apart = $with['has_separate'] ? $this->delivery->forSize(ParcelSize::normalize($product->parcel_size))['client_fee'] : 0;
        $total  = $with['total_m'] - $apart;
        $normal = $without['total_m'] - $apart;

        return [
            'quantity'  => count($chosen),
            'total_m'   => $total,
            'normal_m'  => $normal,
            'savings_m' => max(0, $normal - $total),
            'available' => $available,
        ];
    }

    private function shown(array $card): array
    {
        return [
            'quantity'     => $card['quantity'],
            'total'        => Millimes::toFloat($card['total_m']),
            'normal_total' => $card['savings_m'] > 0 ? Millimes::toFloat($card['normal_m']) : null,
            'savings'      => Millimes::toFloat($card['savings_m']),
            'per_piece'    => Millimes::toFloat(Millimes::divRound($card['total_m'], $card['quantity'])),
            'available'    => $card['available'],
            'from'         => $card['from'] ?? false,
        ];
    }
}
