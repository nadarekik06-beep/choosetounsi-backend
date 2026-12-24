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
     * @param  array<int, int> $current variant id (0 = none) => quantity already chosen
     * @return array|null null when there is no offer to show (none live, flash sale,
     *                    promotion better, product not orderable)
     */
    public function forProduct(Product $product, array $current, ?int $variantId = null): ?array
    {
        $offer = $this->offers->liveFor([$product->id])[$product->id] ?? null;
        if (!$offer || !$product->is_approved || !$product->is_active) {
            return null;
        }
        $variants = $product->variants()->where('is_active', true)->with('attributeOptions.attribute')->get()->keyBy('id');

        // The pieces chosen so far, one entry per unit
        $units = [];
        foreach ($current as $id => $qty) {
            for ($i = 0; $i < min(100, (int) $qty); $i++) $units[] = (int) $id;
        }
        $extra = $variantId ?? (end($units) !== false ? end($units) : 0);
        if ($variants->isNotEmpty() && !$variants->has($extra)) {
            $extra = (int) ($variants->first(fn ($v) => $product->canSupply(1, $v))?->id ?? $variants->keys()->first());
        }
        if ($variants->isEmpty()) {
            $extra = 0;
        }

        $price = function (int $n) use ($product, $variants, $units, $extra): ?array {
            $chosen = array_slice($units, 0, $n);
            while (count($chosen) < $n) $chosen[] = $extra;
            return $this->priceUnits($product, $variants, $chosen);
        };

        $tierQuantities = $offer->tiers->pluck('quantity')->all();
        $cards = [];
        for ($n = 1; $n <= max($tierQuantities); $n++) {
            $card = $price($n);
            if (!$card) return null;
            // A tier that is not cheaper than what the buyer already gets is hidden
            if (in_array($n, $tierQuantities, true) && $card['savings_m'] <= 0) continue;
            $cards[$n] = $card;
        }
        $saving = array_filter($cards, fn ($c) => $c['savings_m'] > 0);
        if (!$saving) {
            return null;
        }
        $best = array_key_first(collect($saving)->sortBy(fn ($c) => $c['total_m'] / $c['quantity'])->all());

        $count     = count($units);
        $selection = $count > 0 ? $price($count) : null;
        $next      = $count > 0 && $count < 100 ? $price($count + 1) : null;

        return [
            'product_id'   => $product->id,
            'product_name' => $product->name,
            'offer_id'     => $offer->id,
            'preset'       => $offer->preset,
            'label'        => QuantityOfferService::label($offer->preset, QuantityOfferService::rules($offer)),
            'quantity'     => $count,
            'cards'        => array_values(array_map(fn ($c, $n) => $this->shown($c) + ['best' => $n === $best], $cards, array_keys($cards))),
            'selection'    => $selection ? $this->shown($selection) : null,
            // One more piece is worth suggesting only when it saves more
            'next'         => $next && $next['available'] && $next['savings_m'] > ($selection['savings_m'] ?? 0)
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

    /** One block per product (with a live offer) among the cart's product rows. */
    public function forCart(Collection $rows): array
    {
        $blocks = [];
        foreach ($rows->filter(fn (Cart $r) => !$r->isOrphan() && !$r->isPack() && $r->product)->groupBy('product_id') as $group) {
            $current = [];
            foreach ($group as $row) {
                $current[(int) $row->variant_id] = ($current[(int) $row->variant_id] ?? 0) + (int) $row->quantity;
            }
            if ($block = $this->forProduct($group->first()->product, $current, (int) $group->first()->variant_id)) {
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
            if ($block = $this->forProduct($entry['product'], $entry['current'], array_key_first($entry['current']))) {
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
        ];
    }
}
