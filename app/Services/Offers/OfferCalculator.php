<?php

namespace App\Services\Offers;

use App\Models\QuantityOfferTier;
use App\Support\Millimes;
use App\Support\ParcelSize;

/**
 * The arithmetic of a quantity offer. Pure: integer millimes in, millimes out.
 * Used by OrderPricing (quotes and orders) and by returns (the frozen rules of
 * an order), so both always agree.
 *
 * A "rule" is ['quantity' => 2..7, 'type' => percent_unit|total_price,
 * 'value' => percent | millimes, 'parcel_size' => ?string].
 */
class OfferCalculator
{
    /**
     * @param int[] $units  normal price of every unit bought (any order)
     * @return array{total_m:int, discount_m:int, covered:array<int,bool>}
     *         covered[i]: unit i is part of an offer group (coupons skip it)
     */
    public static function price(array $units, array $rules): array
    {
        $normal = array_sum($units);
        $none   = ['total_m' => $normal, 'discount_m' => 0, 'covered' => array_fill_keys(array_keys($units), false)];
        if (!$units || !$rules) {
            return $none;
        }
        $out = $rules[array_key_first($rules)]['type'] === QuantityOfferTier::TOTAL
            ? self::byTotal($units, $rules)
            : self::byPercent($units, $rules);

        return $out === null || $out['discount_m'] <= 0 ? $none : $out;
    }

    /**
     * N units of one price u: does the total never go down when a unit is
     * added? Checked past the largest tier, so every combination is seen.
     */
    public static function neverGoesDown(int $unitM, array $rules): bool
    {
        $previous = 0;
        $top = max(array_column($rules, 'quantity')) * 3 + 1;
        for ($n = 1; $n <= $top; $n++) {
            $total = self::price(array_fill(0, $n, $unitM), $rules)['total_m'];
            if ($total < $previous) {
                return false;
            }
            $previous = $total;
        }
        return true;
    }

    /** The parcel an n-unit purchase needs: the biggest size of the tiers it reaches, or null. */
    public static function sizeFor(int $quantity, array $rules): ?string
    {
        $sizes = [];
        foreach ($rules as $r) {
            if ($r['quantity'] <= $quantity && $r['parcel_size'] !== null) {
                $sizes[] = $r['parcel_size'];
            }
        }
        return $sizes ? ParcelSize::largest($sizes) : null;
    }

    /** "X % off one unit of each group": the discounted units are the cheapest ones. */
    private static function byPercent(array $units, array $rules): ?array
    {
        $rule  = $rules[array_key_first($rules)];
        $q     = $rule['quantity'];
        $count = intdiv(count($units), $q);
        if ($count === 0) {
            return null;
        }
        asort($units, SORT_NUMERIC);               // cheapest first, keys kept
        $keys       = array_keys($units);
        $discounted = array_slice($keys, 0, $count);
        // Their partners: the most expensive of the others
        $partners = $q > 1 ? array_slice(array_slice($keys, $count), -$count * ($q - 1)) : [];

        $discount = 0;
        foreach ($discounted as $k) {
            $discount += Millimes::percent($units[$k], $rule['value']);
        }
        $covered = array_fill_keys($keys, false);
        foreach (array_merge($discounted, $partners) as $k) {
            $covered[$k] = true;
        }
        return ['total_m' => array_sum($units) - $discount, 'discount_m' => $discount, 'covered' => $covered];
    }

    /** "n units for Y DT": the cheapest mix of tiers and single units. Same price for every unit. */
    private static function byTotal(array $units, array $rules): ?array
    {
        if (count(array_unique($units)) !== 1) {
            return null;   // fixed prices need one price (variants diverged since the offer was made)
        }
        $u = reset($units);
        $n = count($units);
        $best  = [0];
        $taken = [0];   // units in tier groups at that best price
        for ($m = 1; $m <= $n; $m++) {
            $best[$m]  = $best[$m - 1] + $u;
            $taken[$m] = $taken[$m - 1];
            foreach ($rules as $r) {
                if ($r['quantity'] > $m) continue;
                $price = $best[$m - $r['quantity']] + $r['value'];
                if ($price < $best[$m]) {
                    $best[$m]  = $price;
                    $taken[$m] = $taken[$m - $r['quantity']] + $r['quantity'];
                }
            }
        }
        $covered = [];
        $i = 0;
        foreach (array_keys($units) as $k) {
            $covered[$k] = $i++ < $taken[$n];
        }
        return ['total_m' => $best[$n], 'discount_m' => $u * $n - $best[$n], 'covered' => $covered];
    }
}
