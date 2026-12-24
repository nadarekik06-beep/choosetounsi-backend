<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Services\Offers\OfferBlocks;
use App\Support\Millimes;
use App\Models\Pack;
use App\Models\PackItem;
use App\Models\Product;
use App\Models\ProductVariant;
use App\Services\UserPreferenceService;
use App\Services\Recommendation\InteractionTracker;
use App\Services\PromotionService;          // ← already imported, just moved up
use App\Support\GuestCheckout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CartController extends Controller
{
    private UserPreferenceService $preferenceService;
    private PromotionService $promotionService;         // ← PROMO FIX: declare property

    /** The prices the client sees (delivery included): every amount of the cart payload. */
    private \App\Services\Pricing\PricingService $pricing;

    public function __construct(
        UserPreferenceService $preferenceService,
        PromotionService $promotionService,             // ← PROMO FIX: inject
        \App\Services\Pricing\PricingService $pricing
    ) {
        $this->preferenceService = $preferenceService;
        $this->promotionService  = $promotionService;  // ← PROMO FIX: assign
        $this->pricing           = $pricing;
    }

    /**
     * GET /api/cart
     */
    public function index(Request $request)
    {
        $items = $this->cartQuery($request)
            ->with([
                // Product row relations (only loaded when product_id is set)
                'product.images',
                'product.primaryImage',
                'product.category:id,name,name_fr,name_ar',
                'product.seller:id,name',
                'variant.attributeOptions.attribute',
                'variant.images',
                // Pack row relation (only loaded when pack_id is set)
                'pack.items.product',
            ])
            ->get();

        // A pack deleted while in the cart leaves a row with nothing in it
        // (carts.pack_id is nullOnDelete): drop it and name it once.
        [$orphans, $items] = $items->partition(fn ($item) => $item->isOrphan());
        if ($orphans->isNotEmpty()) {
            Cart::whereIn('id', $orphans->pluck('id'))->delete();
        }
        $items = $items->values();

        // Shop names (not the sellers' personal names), one query for the whole cart
        $storeNames = \App\Services\ShopOverview::storeNames(
            $items->map(fn($item) => $item->product?->seller_id)->filter()->all()
        );

        $mapped = $items->map(fn($item) => $item->isPack()
            ? $this->formatPackCartItem($item)
            : $this->formatCartItem($item, $storeNames)
        );
        // Per shop: multi-item discount / "add another item" hint, delivery, and the cart total
        $summary = $this->withOfferSavings($this->pricing->cartSummary($items), $items, $request);

        return response()->json([
            'success' => true,
            'data'    => [
                // One block per product with a quantity offer, shown under its line
                'offers'    => app(OfferBlocks::class)->forCart($items),
                'items'    => $mapped,
                'count'    => $mapped->sum('quantity'),
                'subtotal' => round($mapped->sum('line_total'), 3),
                'savings'  => round($mapped->sum(fn ($i) => $i['line_savings'] ?? 0), 3),
                'promo_ended' => $mapped->filter(fn ($i) => $i['promo_ended'] ?? false)->pluck('name')->values(),
                'removed_packs' => $orphans->map(fn ($i) => $i->pack_name ?: 'Pack')->values(),
                // Per shop: multi-item discount / "add another item" hint, and the cart total
                'summary'     => $summary,
                'free_delivery' => $summary['free_delivery'],
            ],
        ]);
    }

    /**
     * POST /api/cart/summary  { item_ids: [...] }
     *
     * The same per-shop summary for the rows the buyer ticked in the cart
     * drawer (the storefront never computes a discount itself).
     */
    public function summary(Request $request)
    {
        $request->validate(['item_ids' => 'required|array|max:200', 'item_ids.*' => 'integer']);

        $rows = $this->cartQuery($request)
            ->whereIn('id', $request->input('item_ids'))
            ->with(['product', 'variant', 'pack.items.product'])
            ->get();

        return response()->json(['success' => true, 'data' => $this->withOfferSavings($this->pricing->cartSummary($rows), $rows, $request)]);
    }

    /** Quantity offers in the drawer: one saving per shop, taken off the total. */
    private function withOfferSavings(array $summary, $rows, Request $request): array
    {
        $savings = app(OfferBlocks::class)->cartSavings(collect($rows), $request->user()?->id);
        $totalM  = array_sum($savings);
        foreach ($summary['shops'] as &$shop) {
            $shop['offer_discount'] = Millimes::toFloat($savings[(int) $shop['seller_id']] ?? 0);
        }
        unset($shop);
        $summary['offer_discount'] = Millimes::toFloat($totalM);
        $summary['total'] = Millimes::toFloat(Millimes::of($summary['total']) - $totalM);
        return $summary;
    }

    /**
     * POST /api/cart
     *
     * Accepts EITHER:
     *   A) Regular product:  { product_id, variant_id?, quantity? }
     *   B) Pack bundle:      { pack_id, pack_selections: [{pack_item_id, variant_id}] }
     *
     * Existing product logic is completely unchanged.
     * Pack logic is a new isolated branch that returns early.
     */
    public function store(Request $request)
    {
        // ── BRANCH B: Pack ────────────────────────────────────────────────────
        if ($request->filled('pack_id')) {
            return $this->storePack($request);
        }

        // ── BRANCH A: Regular product (original logic, untouched) ─────────────
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'variant_id' => 'nullable|exists:product_variants,id',
            'quantity'   => 'integer|min:1|max:100',
        ]);

        if ($denied = $this->guestWithoutToken($request)) {
            return $denied;
        }
        $productId = $request->product_id;
        $variantId = $request->variant_id ?? null;
        $qty       = $request->quantity   ?? 1;

        $product = Product::findOrFail($productId);

        $this->ensureNotProductOwner($request, $product);

        if ($product->variants()->exists() && !$variantId) {
            return response()->json([
                'success' => false,
                'message' => __('messages.cart.select_variant'),
            ], 422);
        }

        $query = $this->cartQuery($request)
                     ->where('product_id', $productId)
                     ->whereNull('pack_id');   // ← don't match pack rows
        $query = $variantId
            ? $query->where('variant_id', $variantId)
            : $query->whereNull('variant_id');

        $cartItem    = $query->first();
        $existingQty = $cartItem ? $cartItem->quantity : 0;

        if ($variantId) {
            $variant = ProductVariant::findOrFail($variantId);

            if ($variant->product_id !== $product->id) {
                return response()->json([
                    'success' => false,
                    'message' => __('messages.cart.invalid_variant'),
                ], 422);
            }

            $available = $product->orderableUnits($variant);
            $requested = $existingQty + $qty;

            if ($requested > $available) {
                $canAdd = $available - $existingQty;
                return response()->json([
                    'success'   => false,
                    'message'   => $this->quantityRefusal($product, $canAdd, $available, $existingQty),
                    'available' => $available,
                    'in_cart'   => $existingQty,
                    'can_add'   => max(0, $canAdd),
                ], 422);
            }
        } else {
            $available = $product->orderableUnits();
            $requested = $existingQty + $qty;

            if ($requested > $available) {
                $canAdd = $available - $existingQty;
                return response()->json([
                    'success'   => false,
                    'message'   => $this->quantityRefusal($product, $canAdd, $available, $existingQty),
                    'available' => $available,
                    'in_cart'   => $existingQty,
                    'can_add'   => max(0, $canAdd),
                ], 422);
            }
        }

        // Remember the promotion shown now: if it ends while the item waits in the
        // cart, the cart and checkout say so (the price is always recalculated live)
        $shown    = $this->promotionService->priceLine($product, $variantId ? ProductVariant::find($variantId) : null);
        $snapshot = [
            'promotion_id_snapshot' => $shown['promotion']['id'] ?? null,
            'promo_price_snapshot'  => $shown['promotion'] ? $shown['final_price'] : null,
        ];

        if ($cartItem) {
            $cartItem->fill($snapshot)->save();
            $cartItem->increment('quantity', $qty);
        } else {
            Cart::create($this->owner($request) + [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'quantity'   => $qty,
            ] + $snapshot);
        }

        app(InteractionTracker::class)->recordFromRequest($request, 'cart_add', $product);

        return $this->index($request);
    }

    /**
     * PUT /api/cart/{id}
     */
    public function update(Request $request, $id)
    {
        $request->validate(['quantity' => 'required|integer|min:1|max:100']);

        $item = $this->cartQuery($request)
            ->with(['variant', 'product'])
            ->findOrFail($id);

        if ($item->isOrphan()) {
            return $this->index($request);
        }

        // Pack rows: just update quantity directly (no stock check per-item)
        if ($item->isPack()) {
            $item->update(['quantity' => (int) $request->quantity]);
            return $this->index($request);
        }

        // Product rows: existing stock clamp logic
        // Made to order: the per-line maximum, so a stock of 0 never removes the row
        $available = $item->product->orderableUnits($item->variant);

        $requested = (int) $request->quantity;

        if ($requested > $available) {
            if ($available <= 0) {
                $item->delete();
                return $this->index($request);
            }
            $requested = $available;
        }

        $item->update(['quantity' => $requested]);

        return $this->index($request);
    }

    /**
     * DELETE /api/cart/{id}
     */
    public function destroy(Request $request, $id)
    {
        $this->cartQuery($request)->findOrFail($id)->delete();
        return $this->index($request);
    }

    /**
     * DELETE /api/cart
     */
    public function clear(Request $request)
    {
        if ($request->user() || GuestCheckout::cartToken($request)) {
            $this->cartQuery($request)->delete();
        }
        return response()->json([
            'success' => true,
            'data'    => ['items' => [], 'count' => 0, 'subtotal' => 0],
        ]);
    }

    /** Why the asked quantity doesn't fit: the stock, or (made to order) the per-line maximum. */
    private function quantityRefusal(Product $product, int $canAdd, int $available, int $inCart): string
    {
        if ($product->isMadeToOrder()) {
            return __('messages.cart.max_per_line', ['max' => $available]);
        }
        return $canAdd > 0
            ? __('messages.cart.can_add_more', ['count' => $canAdd, 'available' => $available, 'in_cart' => $inCart])
            : __('messages.cart.all_stock_in_cart', ['available' => $available]);
    }

    // ── Private: Pack store ────────────────────────────────────────────────────

    /**
     * Handle POST /api/cart when pack_id is present.
     * Validates selections, checks stock, upserts a single cart row.
     */
    private function storePack(Request $request)
    {
        $request->validate([
            'pack_id'                           => 'required|integer|exists:packs,id',
            'pack_selections'                   => 'required|array',
            'pack_selections.*.pack_item_id'    => 'required|integer',
            'pack_selections.*.variant_id'      => 'nullable|integer',
        ]);

        if ($denied = $this->guestWithoutToken($request)) {
            return $denied;
        }

        $pack = Pack::with(['items.product', 'items.product.variants'])
            ->where('is_active', true)
            ->where('is_approved', true)
            ->findOrFail($request->pack_id);

        $selectionMap = collect($request->pack_selections)->keyBy('pack_item_id');

        // ── Validate each item's variant and stock ────────────────────────────
        foreach ($pack->items as $item) {
            $sel       = $selectionMap->get($item->id);
            $variantId = $sel['variant_id'] ?? null;

            if ($variantId) {
                $variant = ProductVariant::find($variantId);

                if (!$variant || $variant->product_id !== $item->product_id) {
                    return response()->json([
                        'success' => false,
                        'message' => __('messages.cart.item_invalid_variant', ['product' => $item->product->name]),
                    ], 422);
                }

                if (!$item->product->canSupply($item->quantity, $variant)) {
                    return response()->json([
                        'success' => false,
                        'message' => __('messages.cart.item_variant_stock', ['product' => $item->product->name, 'variant' => $variant->label, 'stock' => $variant->stock]),
                    ], 422);
                }
            } else {
                // Product with no variant required
                if ($item->product->variants()->exists()) {
                    return response()->json([
                        'success' => false,
                        'message' => __('messages.cart.item_select_variant', ['product' => $item->product->name]),
                    ], 422);
                }

                if (!$item->product->canSupply($item->quantity)) {
                    return response()->json([
                        'success' => false,
                        'message' => __('messages.cart.item_stock', ['product' => $item->product->name]),
                    ], 422);
                }
            }
        }

        // ── Upsert: one pack = one cart row ───────────────────────────────────
        // Adding it again refreshes the price and selections, keeps the quantity
        $row = Cart::firstOrNew($this->owner($request) + ['pack_id' => $pack->id]);
        $row->fill([
            'product_id'           => null,
            'variant_id'           => null,
            'quantity'             => $row->exists ? max(1, (int) $row->quantity) : 1,
            'pack_price_snapshot'  => $pack->pack_price,
            'pack_name'            => $pack->name,
            'pack_selections'      => $request->pack_selections,
        ])->save();

        return $this->index($request);
    }

    // ── Guest cart ─────────────────────────────────────────────────────────────

    /**
     * POST /api/cart/merge (signed in, header X-Cart-Token)
     *
     * Right after login: the guest cart of this browser becomes the account's
     * cart. Same product/variant or pack in both → quantities added (product
     * rows capped at the stock); the seller's own products are dropped.
     */
    public function merge(Request $request)
    {
        $user  = $request->user();
        $token = GuestCheckout::cartToken($request);

        if ($token) {
            DB::transaction(function () use ($user, $token) {
                $guestRows = Cart::with(['product', 'variant'])
                    ->whereNull('user_id')->where('guest_token', $token)
                    ->lockForUpdate()->get();

                foreach ($guestRows as $row) {
                    if ($row->product && (int) $row->product->seller_id === (int) $user->id) {
                        $row->delete();
                        continue;
                    }

                    $mine = Cart::where('user_id', $user->id)
                        ->when($row->isPack(),
                            fn ($q) => $q->where('pack_id', $row->pack_id),
                            fn ($q) => $q->whereNull('pack_id')->where('product_id', $row->product_id)
                                ->when($row->variant_id, fn ($q2) => $q2->where('variant_id', $row->variant_id), fn ($q2) => $q2->whereNull('variant_id')))
                        ->lockForUpdate()->first();

                    if (!$mine) {
                        $row->update(['user_id' => $user->id, 'guest_token' => null]);
                        continue;
                    }

                    $qty = (int) $mine->quantity + (int) $row->quantity;
                    if (!$row->isPack()) {
                        $stock = $row->product ? $row->product->orderableUnits($row->variant) : 0;
                        $qty   = max(1, min($qty, max($stock, (int) $mine->quantity)));
                    }
                    $mine->update(['quantity' => min($qty, 100)]);
                    $row->delete();
                }
            });
        }

        return $this->index($request);
    }

    /** This request's cart rows: the account's, or the guest token's (nothing without a token). */
    private function cartQuery(Request $request)
    {
        if ($user = $request->user()) {
            return Cart::where('user_id', $user->id);
        }
        $token = GuestCheckout::cartToken($request);
        return Cart::whereNull('user_id')->where('guest_token', $token ?? '')
            ->when(!$token, fn ($q) => $q->whereRaw('1 = 0'));
    }

    /** Owner columns for a new cart row. */
    private function owner(Request $request): array
    {
        return $request->user()
            ? ['user_id' => $request->user()->id]
            : ['user_id' => null, 'guest_token' => GuestCheckout::cartToken($request)];
    }

    /** A guest adding to the cart must send its cart token. */
    private function guestWithoutToken(Request $request): ?\Illuminate\Http\JsonResponse
    {
        if ($request->user() || GuestCheckout::cartToken($request)) {
            return null;
        }
        return response()->json([
            'success' => false,
            'code'    => 'cart_token_missing',
            'message' => __('messages.guest.cart_token_missing'),
        ], 422);
    }

    // ── Private: Formatters ────────────────────────────────────────────────────
private function safeSessionId(Request $request): ?string
{
    try {
        return $request->session()->getId();
    } catch (\Throwable $e) {
        return null;
    }
}

    /**
     * Format a regular product cart row.
     *
     * PROMO FIX: base price is now passed through PromotionService so the
     * cart drawer, subtotal, and checkout summary all reflect the discounted
     * price when a flash sale or discount is active.
     * Everything else is identical to the original.
     */
    private function formatCartItem(Cart $item, array $storeNames = []): array
    {
        $product = $item->product;
        $variant = $item->variant;
 
        // Same promotion and rounding as checkout's order lines, shown as the client's
        // prices (delivery of the product's size included)
        $base      = $this->promotionService->priceLine($product, $variant);
        $promoData = $this->pricing->toClient($base, $product);
        $price     = $promoData['final_price'];
        $ended     = \App\Services\Orders\OrderPricing::promotionEnded($item, $base);
 
        $imageUrl = $this->resolveImageUrl($product, $variant);
        $stock    = $product->orderableUnits($variant);   // made to order: the per-line maximum
 
        $variantLabel   = null;
        $variantOptions = [];
 
        if ($variant && $variant->relationLoaded('attributeOptions')) {
            \App\Support\Multicolor::applyToVariant($variant);
            $variantLabel = $variant->attributeOptions->pluck('value')->join(' / ');
            foreach ($variant->attributeOptions as $opt) {
                $variantOptions[$opt->attribute->slug] = [
                    'id'        => $opt->id,
                    'value'     => $opt->value,
                    'color_hex' => $opt->color_hex,
                ];
            }
        }
 
        return [
            'id'               => $item->id,
            'product_id'       => $product->id,
            'variant_id'       => $variant?->id,
            'name'             => $product->name,
            'slug'             => $product->slug,
            'sku'              => $variant?->sku ?? $product->sku,
            'category'         => $product->category?->name,
            'seller_id'        => $product->seller_id,
            'seller_name'      => $storeNames[(int) $product->seller_id] ?? $product->seller?->name,
            'price'            => $price,
            'original_price'   => $promoData['original_price'],
            'discount_percent' => $promoData['discount_percent'],
            'promo_type'       => $promoData['promo_type'],
            'promotion'        => $promoData['promotion'],
            'promotion_source' => $promoData['promotion']['source'] ?? null,
            'discount_amount'  => $promoData['discount_amount'],
            'line_savings'     => \App\Support\Millimes::toFloat(\App\Support\Millimes::of($promoData['discount_amount']) * (int) $item->quantity),
            // Added during a promotion that has ended: normal price now, tell the buyer
            'promo_ended'       => $ended,
            'promo_ended_price' => $ended ? $this->pricing->display($item->promo_price_snapshot, $product) : null,
            'quantity'         => $item->quantity,
            'stock'            => $stock,
            'is_made_to_order' => $product->isMadeToOrder(),
            'preparation_days' => $product->isMadeToOrder() ? (int) $product->preparation_days : null,
            'line_total'       => \App\Support\Millimes::toFloat(\App\Support\Millimes::of($price) * (int) $item->quantity),
            'image_url'        => $imageUrl,
            'variant_label'    => $variantLabel,
            'variant_options'  => $variantOptions,
            'is_pack'          => false,
            'free_delivery'    => $promoData['free_delivery'],
        ] + (isset($promoData['delivery_charge']) ? ['delivery_charge' => $promoData['delivery_charge']] : []);
    }

    /**
     * Format a pack cart row.
     * Returns the pack_price_snapshot as the price — not the sum of items.
     * Unchanged — promotions don't apply to packs.
     */
    private function formatPackCartItem(Cart $item): array
    {
        $pack     = $item->pack;
        $imageUrl = null;

        if ($pack) {
            $imageUrl = $pack->image_url ?? null;
        }
        // The pack's CURRENT price as the client sees it (one included delivery per pack):
        // carts saved earlier refresh to it; checkout prices the same way
        $priceM = $pack
            ? \App\Support\Millimes::of($pack->pack_price) + $this->pricing->packFeeM($pack)
            : \App\Support\Millimes::of($item->pack_price_snapshot);

        $chargeM = $pack ? $this->pricing->separatePackFeeM($pack) : 0;

        return [
            'id'              => $item->id,
            'product_id'      => null,
            'variant_id'      => null,
            'pack_id'         => $item->pack_id,
            'pack_slug'       => $pack?->slug,
            'pack_selections' => $item->pack_selections ?? [],
            'name'            => $item->pack_name ?? $pack?->name ?? 'Bundle',
            'slug'            => $pack?->slug ?? '',
            'sku'             => null,
            'category'        => 'Bundle',
            'seller_id'       => null,
            'seller_name'     => null,
            'price'           => \App\Support\Millimes::toFloat($priceM),
            'quantity'        => max(1, (int) $item->quantity),
            'stock'           => 999, // checked per product at checkout
            'is_made_to_order' => (bool) $pack?->is_made_to_order,
            'preparation_days' => $pack?->preparation_days,
            'line_total'      => \App\Support\Millimes::toFloat($priceM * max(1, (int) $item->quantity)),
            'free_delivery'   => $chargeM === 0,
            'image_url'       => $imageUrl,
            'variant_label'   => null,
            'variant_options' => [],
            'is_pack'         => true,
        ] + ($chargeM > 0 ? ['delivery_charge' => \App\Support\Millimes::toFloat($chargeM)] : []);
    }

    /** Main image of the variant's color group, else the product cover (sizes share images). */
    private function resolveImageUrl(Product $product, ?ProductVariant $variant): ?string
    {
        return \App\Services\ProductImages::thumbnailFor($product, $variant);
    }
}