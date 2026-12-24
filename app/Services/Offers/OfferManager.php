<?php

namespace App\Services\Offers;

use App\Models\Product;
use App\Models\QuantityOffer;
use App\Models\SellerOrder;
use App\Services\Orders\OrderPricing;
use App\Services\Orders\PricingException;
use App\Support\Millimes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** The seller's and the admin's view of offers: list rows and the preview before publishing. */
class OfferManager
{
    public function __construct(private QuantityOfferService $offers, private OrderPricing $pricing) {}

    /**
     * Each tier of a draft offer as it would be sold: what the buyer pays, the
     * commission and what the seller receives. Nothing is saved. Amounts are
     * OrderPricing's, for the cheapest variant.
     */
    public function preview(Product $product, array $data): array
    {
        $tiers = $this->offers->buildTiers($product, $data);

        $draft = new QuantityOffer(['product_id' => $product->id, 'seller_id' => $product->seller_id, 'preset' => $data['preset']]);
        $draft->setRelation('tiers', collect($tiers)->map(fn ($t) => new \App\Models\QuantityOfferTier($t)));

        // A product still waiting for approval can be previewed too
        $live = clone $product;
        $live->is_approved = true;
        $live->is_active = true;
        $variant = $product->variants()->where('is_active', true)->get()
            ->sortBy(fn ($v) => (float) ($v->price_override ?? $product->price))->first();

        $rows = [];
        foreach (array_merge([1], array_column($tiers, 'quantity')) as $quantity) {
            $pieces = [['variant' => $variant, 'quantity' => $quantity]];
            try {
                $with    = $this->pricing->forPieces($live, $pieces, true, $draft);
                $without = $this->pricing->forPieces($live, $pieces, false);
            } catch (PricingException $e) {
                throw ValidationException::withMessages(['product_id' => $e->getMessage()]);
            }
            $apart = $with['has_separate'] ? app(\App\Services\Delivery\DeliverySettings::class)
                ->forSize(\App\Support\ParcelSize::normalize($product->parcel_size))['client_fee'] : 0;
            $total   = $with['total_m'] - $apart;
            $savings = max(0, $without['total_m'] - $with['total_m']);
            $parcel  = array_values($with['parcels'])[0];
            $rows[] = [
                'quantity'       => $quantity,
                'total'          => Millimes::toFloat($total),
                // The whole amount at the door, delivery included
                'client_pays'    => Millimes::toFloat($with['total_m']),
                'normal_total'   => $savings > 0 ? Millimes::toFloat($without['total_m'] - $apart) : null,
                'savings'        => Millimes::toFloat($savings),
                'per_piece'      => Millimes::toFloat(Millimes::divRound($total, $quantity)),
                // The seller's side: price after discount, commission, what they receive
                'products_total' => Millimes::toFloat($parcel['items_subtotal_m']),
                'commission'     => Millimes::toFloat($parcel['commission_m']),
                'you_receive'    => Millimes::toFloat($parcel['seller_payout_m']),
                // Buyers do not see a tier that is not cheaper than what they already get
                'hidden'         => $quantity > 1 && $savings <= 0,
                'available'      => true,
            ];
        }
        $best = collect($rows)->filter(fn ($r) => $r['savings'] > 0)->sortBy('per_piece')->first();
        return array_map(fn ($r) => $r + ['best' => $best && $r['quantity'] === $best['quantity']], $rows);
    }

    /**
     * What the form needs for one product, so the browser never calculates:
     * the normal price, the two shortcut prices, and what an existing
     * percentage offer amounts to in DT.
     */
    public function formData(Product $product, ?QuantityOffer $offer = null): array
    {
        $prices = QuantityOfferService::unitPrices($product);
        $unit   = min($prices);
        $total  = fn (int $q, array $rules) => \App\Support\Millimes::toDecimal(
            OfferCalculator::price(array_fill(0, $q, $unit), $rules)['total_m']);
        $percent = fn (int $q, float $value) => [['quantity' => $q, 'type' => \App\Models\QuantityOfferTier::PERCENT, 'value' => $value, 'parcel_size' => null]];

        $current = [];
        foreach ($offer?->tiers ?? [] as $tier) {
            if ($tier->type === \App\Models\QuantityOfferTier::TOTAL) {
                $current[$tier->quantity] = (string) $tier->value;
            } elseif (count($prices) === 1) {
                $current[$tier->quantity] = $total($tier->quantity, [$tier->toRule()]);
            }
        }
        $size = \App\Support\ParcelSize::normalize($product->parcel_size);

        return [
            'unit_price'    => Millimes::toDecimal($unit),
            // Variants with different prices: no fixed total, only a percentage
            'prices_differ' => count($prices) > 1,
            'shortcuts'     => [2 => $total(2, $percent(2, 50)), 3 => $total(3, $percent(3, 100))],
            'current'       => (object) $current,
            'bigger_sizes'  => array_values(array_filter(['S', 'L', 'XL'], fn ($s) => $s !== $size
                && \App\Support\ParcelSize::largest([$size, $s]) === $s)),
        ];
    }

    /** @param iterable<QuantityOffer> $offers with tiers, product.primaryImage and seller loaded */
    public function rows(iterable $offers): array
    {
        $offers = collect($offers);
        // Units sold through each offer (cancelled and refused parcels do not count)
        $sold = DB::table('order_items as i')->leftJoin('seller_orders as so', 'so.id', '=', 'i.seller_order_id')
            ->whereIn('i.quantity_offer_id', $offers->pluck('id'))
            ->where(fn ($q) => $q->whereNull('so.status')->orWhereNotIn('so.status', SellerOrder::NOT_SHIPPED))
            ->groupBy('i.quantity_offer_id')->selectRaw('i.quantity_offer_id as id, SUM(i.quantity) as units')
            ->pluck('units', 'id');
        $shops = \App\Services\ShopOverview::storeNames($offers->pluck('seller_id')->filter()->unique()->all());

        return $offers->map(function (QuantityOffer $o) use ($sold, $shops) {
            $rules = QuantityOfferService::rules($o);
            return [
                'id'         => $o->id,
                'preset'     => $o->preset,
                'label'      => QuantityOfferService::label($o->preset, $rules),
                'status'     => $o->status(),
                'is_active'  => $o->is_active,
                'starts_at'  => $o->starts_at?->toIso8601String(),
                'ends_at'    => $o->ends_at?->toIso8601String(),
                'created_by' => $o->created_by_role,
                'units_sold' => (int) ($sold[$o->id] ?? 0),
                'tiers'      => $o->tiers->map(fn ($t) => [
                    'quantity' => $t->quantity, 'type' => $t->type, 'value' => (float) $t->value, 'parcel_size' => $t->parcel_size,
                ])->all(),
                'product'    => $o->product ? [
                    'id' => $o->product->id, 'name' => $o->product->name, 'price' => (float) $o->product->price,
                    'image_url' => $o->product->primary_image_url,
                    'is_live' => $o->product->is_approved && $o->product->is_active,
                ] : null,
                'seller'     => ['id' => $o->seller_id, 'name' => $shops[$o->seller_id] ?? $o->seller?->name],
            ];
        })->values()->all();
    }
}
