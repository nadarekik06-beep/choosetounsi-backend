<?php

namespace App\Services\Offers;

use App\Models\OrderItem;
use App\Support\Millimes;
use App\Support\ParcelSize;
use Illuminate\Support\Collection;

/**
 * Change-of-mind returns of pieces bought with a quantity offer:
 *
 *     refund = amount paid − price of what the buyer keeps, without the lost tier
 *
 * computed with the rules frozen on the order (never the live offer). The kept
 * lines take their new amounts, so parcel, commission and payout follow.
 * (Seller at fault: the returned piece's own share, as for any line.)
 */
class OfferReturns
{
    /**
     * @param  Collection<int, OrderItem> $lines    every line of the order
     * @param  array<int, int>            $take     line id => units returned now
     * @param  array<int, int>            $reserved line id => units already in an open return
     * @return array{shares: array, after: array, sizes: array} only the offer lines concerned:
     *         shares  line id => share of the returned units (same keys as ReturnService::share)
     *         after   line id => the line's new amounts (millimes), every line of the group
     *         sizes   line id => parcel size of what is kept
     */
    public function plan(Collection $lines, array $take, array $reserved = []): array
    {
        $out = ['shares' => [], 'after' => [], 'sizes' => []];
        $groups = $lines->filter(fn (OrderItem $l) => $l->offer_snapshot !== null)
            ->groupBy(fn (OrderItem $l) => ($l->seller_order_id ?? 0) . '|' . $l->product_id . '|' . $l->quantity_offer_id);

        foreach ($groups as $group) {
            $taken = $group->filter(fn ($l) => ($take[$l->id] ?? 0) > 0);
            if ($taken->isEmpty()) continue;

            $counts = fn (bool $minusTake) => $group->mapWithKeys(fn ($l) => [$l->id => max(0,
                (int) $l->quantity - (int) ($reserved[$l->id] ?? 0) - ($minusTake ? (int) ($take[$l->id] ?? 0) : 0))])->all();

            $open    = $group->contains(fn ($l) => ($reserved[$l->id] ?? 0) > 0);
            $before  = $open ? $this->value($group, $counts(false)) : $this->current($group);
            $after   = $this->value($group, $counts(true));
            // Never give back a negative amount (after a partial return at the seller's fault)
            if (array_sum(array_column($after, 'net')) > array_sum(array_column($before, 'net'))) {
                $after = $before;
            }

            $delta = [];
            foreach (['total', 'discount', 'net', 'commission'] as $k) {
                $delta[$k] = array_sum(array_column($before, $k)) - array_sum(array_column($after, $k));
            }
            $units = $taken->sum(fn ($l) => (int) $take[$l->id]);
            $given = array_fill_keys(array_keys($delta), 0);
            foreach ($taken->values() as $i => $line) {
                $part = [];
                foreach ($delta as $k => $v) {
                    $part[$k] = $i === $taken->count() - 1 ? $v - $given[$k] : Millimes::share($v, (int) $take[$line->id], $units);
                    $given[$k] += $part[$k];
                }
                $out['shares'][$line->id] = [
                    'unit_price'        => round((float) $line->unit_price, 3),
                    'gross_amount'      => Millimes::toFloat($part['total']),
                    'discount_amount'   => Millimes::toFloat($part['discount']),
                    'net_amount'        => Millimes::toFloat($part['net']),
                    'commission_amount' => Millimes::toFloat($part['commission']),
                    'seller_amount'     => Millimes::toFloat($part['net'] - $part['commission']),
                ];
            }

            $keptUnits = array_sum($counts(true));
            $rules     = $group->first()->offer_snapshot['rules'];
            foreach ($group as $line) {
                $out['after'][$line->id] = $after[$line->id];
                $normal = $line->offer_snapshot['normal_size'] ?? $line->parcel_size;
                $tier   = OfferCalculator::sizeFor($keptUnits, $rules);
                $out['sizes'][$line->id] = $tier ? ParcelSize::largest([$normal, $tier]) : ParcelSize::normalize($normal);
            }
        }
        return $out;
    }

    /** The lines' amounts as they stand. */
    private function current(Collection $group): array
    {
        return $group->mapWithKeys(fn (OrderItem $l) => [$l->id => [
            'total'      => Millimes::of($l->getRawOriginal('total')),
            'discount'   => Millimes::of($l->discount_amount),
            'net'        => Millimes::of($l->net_total),
            'commission' => Millimes::of($l->commission_amount),
        ]])->all();
    }

    /** The price of these quantities under the order's frozen offer. */
    private function value(Collection $group, array $counts): array
    {
        $units = $lineOf = [];
        foreach ($group as $line) {
            for ($n = 0; $n < ($counts[$line->id] ?? 0); $n++) {
                $lineOf[count($units)] = $line->id;
                $units[] = (int) $line->offer_snapshot['unit_price_m'];
            }
        }
        $price   = OfferCalculator::price($units, $group->first()->offer_snapshot['rules']);
        $weights = [];
        foreach ($price['covered'] as $u => $covered) {
            if ($covered) $weights[$lineOf[$u]] = ($weights[$lineOf[$u]] ?? 0) + $units[$u];
        }
        $shares = [];
        $given = 0;
        $sum = array_sum($weights);
        foreach (array_keys($weights) as $i => $id) {
            $shares[$id] = $i === count($weights) - 1 ? $price['discount_m'] - $given : Millimes::share($price['discount_m'], $weights[$id], $sum);
            $given += $shares[$id];
        }

        $out = [];
        foreach ($group as $line) {
            $qty      = $counts[$line->id] ?? 0;
            $total    = (int) $line->offer_snapshot['unit_price_m'] * $qty - ($shares[$line->id] ?? 0);
            $original = max(1, (int) $line->offer_snapshot['quantity']);
            $coupon   = min($total, Millimes::share((int) ($line->offer_snapshot['coupon_m'] ?? 0), min($qty, $original), $original));
            $net      = $total - $coupon;
            $out[$line->id] = [
                'total'      => $total,
                'discount'   => $coupon,
                'net'        => $net,
                'commission' => Millimes::percent($net, (float) $line->commission_percentage),
            ];
        }
        return $out;
    }
}
