<?php

namespace App\Services\Exchanges;

use App\Helpers\PlatformUser;
use App\Models\Complaint;
use App\Models\ExchangeRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\Pricing\PricingService;
use App\Services\PromotionService;
use App\Services\Returns\ReturnPolicy;
use App\Services\Returns\ReturnService;
use App\Support\Millimes;
use App\Support\SizeOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Who may exchange what for what. The storefront only renders this: every rule
 * is applied again, on locked stock rows, when the request is submitted.
 *
 * A replacement must be: same seller, seller active, product approved and
 * active, enough stock for the quantity, and a current price (as the
 * storefront shows it, PricingService) at least the unit price the client paid.
 * Both prices are on the seller's delivery-fee basis: fee included, or not.
 * The one exception to the price rule: the very same item sent again because
 * the seller was at fault, which is an even swap (difference 0).
 */
class ExchangeCatalog
{
    public const SELLER_FAULT_REASONS = ['wrong_product', 'wrong_size', 'wrong_color', 'damaged_product', 'not_as_described'];
    public const CLIENT_REASONS       = ['doesnt_fit', 'prefer_other_color', 'changed_mind'];

    /** The reasons the form offers (wrong_size / wrong_color stay accepted: "wrong item"). */
    public const OFFERED = ['doesnt_fit', 'prefer_other_color', 'changed_mind', 'wrong_product', 'damaged_product', 'not_as_described'];

    public function __construct(
        private ExchangeSettings $settings,
        private PricingService $pricing,
        private PromotionService $promotions,
        private ReturnService $returns,
        private ReturnPolicy $policy,
    ) {}

    public static function reasonType(string $complaintType): string
    {
        return in_array($complaintType, self::SELLER_FAULT_REASONS, true)
            ? ExchangeRequest::REASON_SELLER_FAULT : ExchangeRequest::REASON_CLIENT;
    }

    public static function isReason(?string $type): bool
    {
        return in_array($type, [...self::SELLER_FAULT_REASONS, ...self::CLIENT_REASONS], true);
    }

    // ── The delivered line ──────────────────────────────────────────────────

    /**
     * May this line be exchanged now?
     *
     * @return array{eligible: bool, code: ?string, max_quantity: int, window_ends_at: ?\Illuminate\Support\Carbon}
     */
    public function eligibility(OrderItem $line): array
    {
        $no = fn (string $code, $ends = null) => ['eligible' => false, 'code' => $code, 'max_quantity' => 0, 'window_ends_at' => $ends];
        $settings = $this->settings->all();
        if (!$settings['enabled']) {
            return $no('disabled');
        }

        $parcel = $line->sellerOrder;
        if (!$parcel || $parcel->status !== 'delivered') {
            return $no('not_delivered');
        }
        $ends = $this->policy->deliveredAt($parcel)?->copy()->addHours($settings['window_hours']);
        if (!$ends || !$ends->isFuture()) {
            return $no('window_closed', $ends);
        }
        // Orders placed before pack money was spread over the lines: no single unit has a price
        if ($line->pack_id === null && preg_match('/ \(Bundle: .+\)$/u', (string) $line->product_name)) {
            return $no('legacy_pack', $ends);
        }
        if ($this->hasLiveRequest((int) $line->id)) {
            return $no('active_request', $ends);
        }
        $left = (int) $line->quantity - (int) ($this->returns->reservedQuantities((int) $line->order_id)[$line->id] ?? 0);
        if ($left < 1) {
            return $no('nothing_left', $ends);
        }
        return ['eligible' => true, 'code' => null, 'max_quantity' => $left, 'window_ends_at' => $ends];
    }

    /** A return or an exchange still running on this line (one at a time). */
    public function hasLiveRequest(int $orderItemId): bool
    {
        return DB::table('complaint_items as ci')
            ->join('complaints as c', 'c.id', '=', 'ci.complaint_id')
            ->where('ci.order_item_id', $orderItemId)
            ->whereIn('c.status', array_diff(Complaint::BLOCKING_STATUSES, [Complaint::STATUS_REFUNDED, Complaint::STATUS_EXCHANGE_COMPLETED]))
            ->whereNull('c.finance_applied_at')
            ->exists();
    }

    /**
     * Everything the choice depends on, rules checked.
     *
     * @throws ExchangeException
     */
    public function context(Order $order, int $orderItemId, int $quantity, string $complaintType): array
    {
        $line = OrderItem::where('order_id', $order->id)->whereKey($orderItemId)->with(['sellerOrder', 'product', 'variant'])->first();
        if (!$line) {
            throw new ExchangeException(__('exchange.errors.item_not_found'), 'item_not_found');
        }
        if (!self::isReason($complaintType)) {
            throw new ExchangeException(__('exchange.errors.reason'), 'reason');
        }
        $check = $this->eligibility($line);
        if (!$check['eligible']) {
            throw new ExchangeException(__("exchange.errors.{$check['code']}"), $check['code']);
        }
        if ($quantity < 1 || $quantity > $check['max_quantity']) {
            throw new ExchangeException(__('exchange.errors.quantity', ['max' => $check['max_quantity']]), 'quantity');
        }
        if ($complaintType === 'changed_mind' && $this->policy->enabled() && !$this->policy->categoryAllowsChangedMind($line->product)) {
            throw new ExchangeException(__('returns_policy.changed_mind_excluded', ['item' => $line->product_name]), 'reason');
        }
        return $this->contextFor($line, $quantity, $complaintType);
    }

    /** context() without the eligibility checks: for an exchange that already exists. */
    public function contextFor(OrderItem $line, int $quantity, string $complaintType): array
    {
        $line->loadMissing(['sellerOrder', 'product', 'variant']);
        $sellerId = $line->sellerOrder?->seller_id ?? $line->product?->seller_id;
        $sellerId = $sellerId !== null ? (int) $sellerId : null;

        return [
            'line'           => $line,
            'seller_id'      => $sellerId,
            'quantity'       => $quantity,
            'complaint_type' => $complaintType,
            'reason_type'    => self::reasonType($complaintType),
            'reference'      => $this->reference($line, $sellerId),
        ];
    }

    /**
     * What the client paid for one unit (after promotion / flash sale, coupons
     * aside), on the seller's current delivery basis, and what the seller was
     * paid on for it.
     *
     * @return array{basis: string, paid_m: int, seller_m: int}
     */
    public function reference(OrderItem $line, ?int $sellerId): array
    {
        $qty   = max(1, (int) $line->quantity);
        $total = Millimes::of($line->getRawOriginal('total'));
        $baseM = $total > 0 ? Millimes::divRound($total, $qty) : Millimes::of($line->getRawOriginal('unit_price'));
        $funded = Millimes::divRound(Millimes::of($line->platform_funded_amount ?? 0), $qty);

        $separate = app(\App\Services\Delivery\DeliveryMode::class)->isSeparate($sellerId);
        if ($separate) {
            $paidM = $baseM;
        } elseif ($line->getRawOriginal('display_unit_price') !== null) {
            $paidM = Millimes::of($line->getRawOriginal('display_unit_price'));
        } elseif ($line->getRawOriginal('included_fee_total') !== null) {
            $paidM = $baseM + Millimes::divRound(Millimes::of($line->getRawOriginal('included_fee_total')), $qty);
        } else {
            // Bought without the fee inside the price (older order, or the seller was in separate mode):
            // add the fee of its size so both sides are compared the same way
            $paidM = $baseM + $this->pricing->feeM($line->parcel_size ?: ($line->product ? $this->pricing->sizeOf($line->product) : \App\Support\ParcelSize::DEFAULT));
        }

        // Bought with a quantity offer: the normal price of the piece (what it is exchanged at)
        $normalM = isset($line->offer_snapshot['unit_price_m']) ? (int) $line->offer_snapshot['unit_price_m'] : null;

        return ['basis' => $separate ? 'separate' : 'included', 'paid_m' => $paidM, 'seller_m' => $baseM + $funded, 'normal_m' => $normalM];
    }

    /**
     * Orders with at least one line that can be exchanged right now, by the
     * admin's window: what the general form offers, so it always agrees with
     * the button on the item.
     *
     * @return array<int, array{id:int, order_number:string, delivered_at:string, hours_left:int}>
     */
    public function exchangeableOrders(\Illuminate\Database\Eloquent\Builder $orders): array
    {
        $settings = $this->settings->all();
        if (!$settings['enabled']) {
            return [];
        }
        $cut = now()->subHours($settings['window_hours']);

        return $orders
            ->whereHas('sellerOrders', fn ($so) => $so->where('status', 'delivered')->whereRaw('COALESCE(delivery_confirmed_at, updated_at) >= ?', [$cut]))
            ->orderByDesc('id')->limit(30)->get()
            ->map(function (Order $order) {
                $ends = OrderItem::where('order_id', $order->id)->with(['sellerOrder', 'product'])->get()
                    ->map(fn (OrderItem $line) => $this->eligibility($line))
                    ->where('eligible', true)->pluck('window_ends_at');
                if ($ends->isEmpty()) {
                    return null;
                }
                $last = $ends->max();
                $window = $this->settings->all()['window_hours'];
                return [
                    'id'           => $order->id,
                    'order_number' => $order->order_number,
                    'delivered_at' => $last->copy()->subHours($window)->toIso8601String(),
                    'hours_left'   => max(1, (int) ceil(now()->diffInMinutes($last, false) / 60)),
                ];
            })->filter()->values()->all();
    }

    /** Is the admin's exchange window still open on this line's parcel? (no query) */
    public function windowOpenFor(OrderItem $line): bool
    {
        $settings = $this->settings->all();
        $parcel = $line->sellerOrder;
        if (!$settings['enabled'] || !$parcel || $parcel->status !== 'delivered') {
            return false;
        }
        $ends = $this->policy->deliveredAt($parcel)?->copy()->addHours($settings['window_hours']);
        return $ends !== null && $ends->isFuture();
    }

    // ── Candidates ──────────────────────────────────────────────────────────

    public function sellerIsActive(?int $sellerId): bool
    {
        if ($sellerId === null || PlatformUser::isPlatform($sellerId)) {
            return true;
        }
        return (bool) DB::table('users')->where('id', $sellerId)->where('role', 'seller')->where('is_active', true)->exists();
    }

    /** The seller's products a client can see. */
    private function visibleProducts(?int $sellerId)
    {
        return Product::query()
            ->where(function ($q) use ($sellerId) {
                if ($sellerId === null || PlatformUser::isPlatform($sellerId)) {
                    $q->whereNull('seller_id');
                    if (PlatformUser::id()) $q->orWhere('seller_id', PlatformUser::id());
                } else {
                    $q->where('seller_id', $sellerId);
                }
            })
            ->where('is_approved', true)->where('is_active', true)
            ->where(fn ($q) => $q->where('deleted_by_seller', false)->orWhereNull('deleted_by_seller'));
    }

    private function isSameItem(OrderItem $line, Product $product, ?ProductVariant $variant): bool
    {
        if ((int) $product->id !== (int) $line->product_id) {
            return false;
        }
        return $variant ? (int) $variant->id === (int) $line->variant_id : $line->variant_id === null;
    }

    /** One choosable unit: a variant, or the product itself when it has none. */
    private function option(array $ctx, Product $product, ?ProductVariant $variant, $promotion): ?array
    {
        $same = $this->isSameItem($ctx['line'], $product, $variant);
        $fault = $ctx['reason_type'] === ExchangeRequest::REASON_SELLER_FAULT;
        if ($same && !$fault) {
            return null;   // the item they have, for a change of mind: nothing to exchange
        }
        if ($variant) {
            $variant->setRelation('product', $product);
        }

        $base  = PromotionService::basePrice($product, $variant);
        $block = $this->pricing->priceWith($product, $base, $variant?->id, $promotion);
        $priceM = $same ? $ctx['reference']['paid_m'] : Millimes::of($block['final_price']);
        // Made to order counts as available whatever its stored stock
        $stock  = $product->orderableUnits($variant);
        $diffM  = $priceM - $ctx['reference']['paid_m'];
        // Offer piece swapped for the same product at the same normal price: nothing to pay,
        // even when that piece was discounted or free (the exchange fee stays as usual)
        if (($ctx['reference']['normal_m'] ?? null) !== null && (int) $product->id === (int) $ctx['line']->product_id
            && Millimes::of($base) === $ctx['reference']['normal_m']) {
            $priceM = $ctx['reference']['paid_m'];
            $diffM  = 0;
        }

        $why = $stock < $ctx['quantity'] ? 'out_of_stock' : ($diffM < 0 ? 'lower_price' : null);

        return [
            'variant_id'  => $variant ? (int) $variant->id : null,
            'label'       => $variant ? (string) $variant->label : null,
            'stock'       => max(0, $stock),
            'price'       => Millimes::toFloat($priceM),
            'price_m'     => $priceM,
            'difference'  => Millimes::toFloat(max(0, $diffM) * $ctx['quantity']),
            'difference_m' => max(0, $diffM) * $ctx['quantity'],
            'selectable'  => $why === null,
            'unavailable' => $why,
            'same_item'   => $same,
        ];
    }

    /** Every option of one product (null when none can be chosen). */
    private function card(array $ctx, Product $product, $promotion): ?array
    {
        $variants = $product->variants->where('is_active', true);
        $options = $variants->isEmpty()
            ? array_filter([$this->option($ctx, $product, null, $promotion)])
            : SizeOrder::variants($variants->values())
                ->map(fn ($v) => $this->option($ctx, $product, $v, $promotion))->filter()->values()->all();
        $options = array_values($options);
        $selectable = array_values(array_filter($options, fn ($o) => $o['selectable']));
        if (!$selectable) {
            return null;
        }
        return [
            'product'          => $product,
            'options'          => $options,
            'has_variants'     => $variants->isNotEmpty(),
            'min_difference_m' => min(array_column($selectable, 'difference_m')),
        ];
    }

    private function present(array $card): array
    {
        /** @var Product $p */
        $p = $card['product'];
        return [
            'product_id'       => (int) $p->id,
            'slug'             => $p->slug,
            'name'             => $p->name,
            'image_url'        => $p->primary_image_url ? url($p->primary_image_url) : null,
            'category_id'      => $p->category_id ? (int) $p->category_id : null,
            'made_to_order'    => (bool) $p->is_made_to_order,
            'preparation_days' => $p->is_made_to_order ? (int) $p->preparation_days : null,
            'has_variants'     => $card['has_variants'],
            'min_difference'   => Millimes::toFloat($card['min_difference_m']),
            'options'          => array_map(fn ($o) => array_diff_key($o, ['price_m' => 1, 'difference_m' => 1]), $card['options']),
        ];
    }

    /**
     * A: the same product (other variants; the same item again when the seller is
     * at fault). B: the shop's other products, same subcategory first, then same
     * category, then the smallest difference. Paginated.
     */
    public function suggestions(array $ctx, ?string $search = null, ?int $categoryId = null, int $page = 1): array
    {
        $empty = ['same_product' => [], 'others' => ['data' => [], 'total' => 0, 'page' => 1, 'has_more' => false], 'categories' => []];
        if (!$this->sellerIsActive($ctx['seller_id'])) {
            return $empty + ['empty_reason' => 'seller_unavailable'];
        }

        $qty = $ctx['quantity'];
        $products = $this->visibleProducts($ctx['seller_id'])
            ->where(fn ($q) => $q->where('stock', '>=', $qty)
                ->orWhere('is_made_to_order', true)
                ->orWhereHas('variants', fn ($v) => $v->where('is_active', true)->where('stock', '>=', $qty)))
            ->with(['variants' => fn ($q) => $q->where('is_active', true)->with('attributeOptions.attribute')])
            ->get();

        $promos = $this->promotions->activePromotionsFor($products->pluck('id')->all());
        $cards = $products->map(fn (Product $p) => $this->card($ctx, $p, $promos[$p->id] ?? null))->filter()->values();

        $original = $ctx['line']->product;
        $same = $cards->first(fn ($c) => (int) $c['product']->id === (int) $ctx['line']->product_id);
        $others = $cards->reject(fn ($c) => (int) $c['product']->id === (int) $ctx['line']->product_id);

        $categories = $this->categoriesOf($others);

        $needle = mb_strtolower(trim((string) $search));
        $others = $others
            ->when($categoryId, fn (Collection $c) => $c->filter(fn ($card) => (int) $card['product']->category_id === $categoryId))
            ->when($needle !== '', fn (Collection $c) => $c->filter(function ($card) use ($needle) {
                $a = $card['product']->getAttributes();
                return str_contains(mb_strtolower(implode(' ', [$a['name'] ?? '', $a['name_fr'] ?? '', $a['name_ar'] ?? ''])), $needle);
            }))
            ->sortBy(function ($card) use ($original) {
                $p = $card['product'];
                $rank = $original && $original->subcategory_id && (int) $p->subcategory_id === (int) $original->subcategory_id ? 0
                    : ($original && $original->category_id && (int) $p->category_id === (int) $original->category_id ? 1 : 2);
                return sprintf('%d-%012d-%012d', $rank, $card['min_difference_m'], $p->id);
            })->values();

        $per   = (int) config('exchanges.per_page', 12);
        $page  = max(1, $page);
        $slice = $others->slice(($page - 1) * $per, $per)->values();

        // Images only for what is on screen
        $shown = $slice->pluck('product');
        if ($same) $shown->push($same['product']);
        if ($shown->isNotEmpty()) {
            (new \Illuminate\Database\Eloquent\Collection($shown->all()))->load('images');
        }

        return [
            'same_product' => $same ? [$this->present($same)] : [],
            'others'       => [
                'data'     => $slice->map(fn ($c) => $this->present($c))->all(),
                'total'    => $others->count(),
                'page'     => $page,
                'has_more' => $others->count() > $page * $per,
            ],
            'categories'   => $categories,
            'empty_reason' => $cards->isEmpty() ? 'nothing_eligible' : null,
        ];
    }

    private function categoriesOf(Collection $cards): array
    {
        $ids = $cards->pluck('product.category_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }
        return \App\Models\Category::whereIn('id', $ids)->get()
            ->map(fn ($c) => ['id' => (int) $c->id, 'name' => $c->name])->sortBy('name')->values()->all();
    }

    /**
     * The rules again for one precise choice, with its frozen figures. $lock:
     * the stock row is locked until the caller's transaction ends.
     *
     * @return array{product: Product, variant: ?ProductVariant, option: array, seller_m: int, commission_tier: float, parcel_size: string, image_url: ?string, label: string}
     * @throws ExchangeException
     */
    public function resolve(array $ctx, int $productId, ?int $variantId, bool $lock = false): array
    {
        if ($lock) {
            $variantId
                ? DB::table('product_variants')->where('id', $variantId)->lockForUpdate()->first()
                : DB::table('products')->where('id', $productId)->lockForUpdate()->first();
        }
        $gone = fn (string $key = 'unavailable') => new ExchangeException(__("exchange.errors.{$key}"), $key);

        if (!$this->sellerIsActive($ctx['seller_id'])) {
            throw $gone();
        }
        // Another seller's product, hidden, rejected or deleted: all the same "unavailable"
        $product = $this->visibleProducts($ctx['seller_id'])->whereKey($productId)
            ->with(['variants' => fn ($q) => $q->where('is_active', true)->with('attributeOptions.attribute'), 'images'])->first();
        if (!$product) {
            throw $gone();
        }
        $variant = null;
        if ($product->variants->isNotEmpty()) {
            $variant = $variantId ? $product->variants->firstWhere('id', $variantId) : null;
            if (!$variant) {
                throw $gone($variantId ? 'unavailable' : 'choose_variant');
            }
        } elseif ($variantId) {
            throw $gone();
        }

        $promotion = $this->promotions->getActivePromotionForProduct($product->id);
        $option = $this->option($ctx, $product, $variant, $promotion);
        if (!$option) {
            throw $gone('same_item');
        }
        if (!$option['selectable']) {
            throw $gone($option['unavailable'] === 'out_of_stock' ? 'out_of_stock' : 'price_changed');
        }

        $base  = PromotionService::basePrice($product, $variant);
        $block = $this->promotions->priceWith($product, $base, $variant?->id, $promotion);
        $funded = $promotion && ($promotion->funded_by ?? 'seller') === 'platform';

        return [
            'product'         => $product,
            'variant'         => $variant,
            'option'          => $option,
            // What the seller would be paid on for one new unit (platform-funded promo: the original)
            'seller_m'        => $option['same_item'] ? $ctx['reference']['seller_m']
                : Millimes::of($funded ? $block['original_price'] : $block['final_price']),
            'commission_tier' => (float) $block['original_price'],
            'parcel_size'     => $this->pricing->sizeOf($product),
            'image_url'       => $product->primary_image_url ? url($product->primary_image_url) : null,
            'label'           => trim($product->name . ($variant && $variant->label ? " — {$variant->label}" : '')),
        ];
    }
}
