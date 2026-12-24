<?php

namespace App\Services\Offers;

use App\Models\Product;
use App\Models\QuantityOffer;
use App\Models\QuantityOfferTier;
use App\Services\PromotionService;
use App\Support\Millimes;
use App\Support\ParcelSize;
use App\Support\TunisTime;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Offers in the database: which one is live on a product, and saving one
 * (seller and admin share this, so their offers behave exactly alike).
 * Prices are never computed here: App\Services\Orders\OrderPricing does that.
 */
class QuantityOfferService
{
    /** @return array<int, QuantityOffer> product_id => its live offer (tiers loaded) */
    public function liveFor(array $productIds, ?CarbonInterface $at = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$ids) {
            return [];
        }
        return QuantityOffer::with('tiers')->liveAt($at ?? Carbon::now())
            ->whereIn('product_id', $ids)->orderBy('id')->get()
            ->keyBy('product_id')->all();   // newest wins if two ever overlap
    }

    public static function rules(QuantityOffer $offer): array
    {
        return $offer->tiers->map(fn (QuantityOfferTier $t) => $t->toRule())->values()->all();
    }

    /** "2e à -50 %", "2 achetés = 3e offert", "Prix par quantité", in the request's language. */
    public static function label(string $preset, array $rules): string
    {
        return match ($preset) {
            QuantityOffer::PRESET_SECOND => __('messages.offers.label_second', ['percent' => rtrim(rtrim(number_format((float) ($rules[0]['value'] ?? 0), 2, '.', ''), '0'), '.')]),
            QuantityOffer::PRESET_THIRD  => __('messages.offers.label_third'),
            default                      => __('messages.offers.label_price'),
        };
    }

    /** Normal prices of what can be bought: the active variants', or the product's. @return int[] millimes */
    public static function unitPrices(Product $product): array
    {
        $variants = $product->variants()->where('is_active', true)->get();
        $prices = $variants->isEmpty()
            ? [Millimes::of(PromotionService::basePrice($product))]
            : $variants->map(fn ($v) => Millimes::of(PromotionService::basePrice($product, $v)))->all();
        return array_values(array_unique($prices));
    }

    /** An amount inside a sentence: "70", "52,500" (decimal comma in French and Arabic). */
    private static function dt(int $millimes): string
    {
        $text = preg_replace('/\.000$/', '', Millimes::toDecimal($millimes));
        return app()->getLocale() === 'en' ? $text : str_replace('.', ',', $text);
    }

    /**
     * The tiers a form asks for, checked. Throws a 422 keyed like the form.
     *
     * @param  array{preset:string, percent?:mixed, tiers?:array} $data
     * @return array<int, array{quantity:int, type:string, value:string, parcel_size:?string}>
     */
    public function buildTiers(Product $product, array $data): array
    {
        $fail = fn (string $field, string $key, array $vars = []) => throw ValidationException::withMessages([$field => __("messages.offers.{$key}", $vars)]);
        $preset = $data['preset'] ?? null;
        if (!in_array($preset, QuantityOffer::PRESETS, true)) {
            $fail('preset', 'preset_invalid');
        }
        $prices = self::unitPrices($product);
        $unitM  = min($prices);
        if ($unitM <= 0) {
            $fail('product_id', 'no_price');
        }
        $input = collect($data['tiers'] ?? [])->keyBy(fn ($t) => (int) ($t['quantity'] ?? 0));
        $productSize = ParcelSize::normalize($product->parcel_size);
        $size = function (int $q) use ($input, $productSize, $fail) {
            $s = $input[$q]['parcel_size'] ?? null;
            if ($s === null || $s === '') return null;
            if (!ParcelSize::isValid($s)) $fail('tiers', 'size_invalid');
            $s = ParcelSize::normalize($s);
            return ParcelSize::largest([$productSize, $s]) !== $productSize ? $s : null;
        };

        if ($preset === QuantityOffer::PRESET_SECOND) {
            $percent = $data['percent'] ?? 50;
            if (!is_numeric($percent) || $percent <= 0 || $percent > 99) {
                $fail('percent', 'percent_invalid');
            }
            $tiers = [['quantity' => 2, 'type' => QuantityOfferTier::PERCENT, 'value' => (string) round((float) $percent, 2), 'parcel_size' => $size(2)]];
        } elseif ($preset === QuantityOffer::PRESET_THIRD) {
            $tiers = [['quantity' => 3, 'type' => QuantityOfferTier::PERCENT, 'value' => '100', 'parcel_size' => $size(3)]];
        } else {
            if (count($prices) > 1) {
                $fail('preset', 'prices_differ');
            }
            $tiers = [];
            $rules = [];                                  // the tiers accepted so far
            $perUnit = [1, $unitM];                       // [quantity, total] of the previous tier
            foreach ($input->sortKeys() as $q => $t) {
                if ($q < 2 || $q > QuantityOffer::MAX_QUANTITY) $fail('tiers', 'quantity_invalid');
                $raw = str_replace(',', '.', trim((string) ($t['value'] ?? '')));
                if (!preg_match('/^\d+(\.\d{1,3})?$/', $raw)) $fail("tiers.{$q}", 'price_invalid', ['quantity' => $q]);
                $total = Millimes::of($raw);
                if ($total <= 0) $fail("tiers.{$q}", 'price_invalid', ['quantity' => $q]);
                // Allowed: from what one piece less costs (a total never goes down) to
                // strictly under the previous price per piece (compared without dividing)
                $min = OfferCalculator::price(array_fill(0, $q - 1, $unitM), $rules)['total_m'];
                $max = intdiv($perUnit[1] * $q + $perUnit[0] - 1, $perUnit[0]);   // exclusive
                if ($total >= $max || $total < $min) {
                    $vars = ['quantity' => $q, 'normal' => self::dt($max), 'max' => self::dt($max), 'min' => self::dt($min)];
                    $fail("tiers.{$q}", $q === 2 && $total >= $max ? 'not_cheaper' : ($q === 2 ? 'too_low' : 'out_of_range'), $vars);
                }
                $perUnit = [$q, $total];
                $tiers[] = ['quantity' => $q, 'type' => QuantityOfferTier::TOTAL, 'value' => Millimes::toDecimal($total), 'parcel_size' => $size($q)];
                $rules[] = (new QuantityOfferTier(end($tiers)))->toRule();
            }
            if (!$tiers) $fail('tiers', 'no_tier');
        }

        // A bigger quantity never needs a smaller parcel
        $previous = null;
        foreach ($tiers as $t) {
            if ($previous !== null && ParcelSize::largest([$previous, $t['parcel_size'] ?? $productSize]) !== ($t['parcel_size'] ?? $productSize)) {
                $fail('tiers', 'size_shrinks');
            }
            $previous = $t['parcel_size'] ?? $productSize;
        }
        $rules = array_map(fn ($t) => (new QuantityOfferTier($t))->toRule(), $tiers);
        if (!OfferCalculator::neverGoesDown($unitM, $rules)) {
            $fail('tiers', 'total_goes_down');
        }
        return $tiers;
    }

    /**
     * Create or edit an offer. One offer switched on at a time per product
     * (periods may follow each other), checked under a lock on the product row.
     *
     * @param array{preset:string, percent?:mixed, tiers?:array, starts_at?:mixed, ends_at?:mixed, is_active?:mixed} $data
     */
    public function save(Product $product, array $data, string $role, ?int $actorId, ?QuantityOffer $offer = null): QuantityOffer
    {
        return DB::transaction(function () use ($product, $data, $role, $actorId, $offer) {
            DB::table('products')->where('id', $product->id)->lockForUpdate()->first(['id']);

            $startsAt = TunisTime::toUtc($data['starts_at'] ?? null);
            $endsAt   = TunisTime::toUtc($data['ends_at'] ?? null);
            if ($endsAt && $endsAt <= ($startsAt ?? now())) {
                throw ValidationException::withMessages(['ends_at' => __('messages.offers.dates_invalid')]);
            }
            $active = filter_var($data['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
            $tiers  = $this->buildTiers($product, $data);
            if ($active) {
                $this->assertNoOverlap($product->id, $offer?->id, $startsAt, $endsAt);
            }

            $offer ??= new QuantityOffer([
                'product_id' => $product->id, 'seller_id' => $product->seller_id,
                'created_by_role' => $role, 'created_by_id' => $actorId,
            ]);
            $offer->fill(['preset' => $data['preset'], 'is_active' => $active, 'starts_at' => $startsAt, 'ends_at' => $endsAt])->save();
            $offer->tiers()->delete();
            $offer->tiers()->createMany($tiers);

            return $offer->load('tiers', 'product');
        });
    }

    public function assertNoOverlap(int $productId, ?int $exceptId, ?CarbonInterface $startsAt, ?CarbonInterface $endsAt): void
    {
        $clash = QuantityOffer::where('product_id', $productId)->where('is_active', true)->whereNull('disabled_by_admin_at')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $startsAt ?? now()))
            ->when($endsAt, fn ($q) => $q->where(fn ($w) => $w->whereNull('starts_at')->orWhere('starts_at', '<', $endsAt)))
            ->exists();
        if ($clash) {
            throw ValidationException::withMessages(['product_id' => __('messages.offers.already_one')]);
        }
    }
}
