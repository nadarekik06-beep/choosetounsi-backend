<?php

namespace App\Http\Controllers\Api\Seller;

use App\Support\SizeOrder;
use App\Http\Controllers\Controller;
use App\Models\Pack;
use App\Models\PackItem;
use App\Models\Product;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SellerPackController extends Controller
{
    // ── Index ──────────────────────────────────────────────────────────────

public function index(Request $request)
{
    $seller = $request->user();

    $packs = Pack::where('seller_id', $seller->id)
        ->with(['items' => fn($q) => $q->with([   // ← 'items' not 'itemsWithDetails'
            'product:id,name,slug,price,is_made_to_order,preparation_days',
            'product.primaryImage',
            // no variant relation here either
        ])])
        ->orderByDesc('created_at')
        ->paginate((int) $request->input('per_page', 12));

    // items are eager-loaded above: the list shows how many each pack holds (only this endpoint adds the field)
    $packs->getCollection()->transform(fn($pack) => $this->formatPack($pack) + ['items_count' => $pack->items->count()]);

    return response()->json(['success' => true, 'data' => $packs]);
}

    // ── Show ───────────────────────────────────────────────────────────────

public function show(Request $request, int $id)
{
    $pack = Pack::where('seller_id', $request->user()->id)
        ->with([
            'items' => fn($q) => $q->orderBy('order')->with([
                'product:id,name,slug,price,is_active,is_approved,is_made_to_order,preparation_days',
                'product.primaryImage',
                'product.variants' => fn($q) => $q
                    ->where('is_active', true)
                    ->with(['attributeOptions.attribute:id,slug,name,name_fr,name_ar,type']),
            ]),
        ])
        ->findOrFail($id);

    return response()->json(['success' => true, 'data' => $this->formatPack($pack, true)]);
}
    // ── Store ──────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        try {
            $request->validate([
                'name'        => 'required|string|max:255',
                'pack_price'  => 'required|numeric|gt:0|regex:/^\d+(\.\d{1,3})?$/',
                'items'       => 'required|array|min:1',
                'items.*.product_id' => 'required|integer',
                'items.*.quantity'   => 'required|integer|min:1',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Same 422 as before (message), plus the field-keyed errors update() already sends (wizard highlights the field)
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first() ?? $e->getMessage(), 'errors' => $e->errors()], 422);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $seller = $request->user();

        // Verify every product belongs to this seller
        $productIds = collect($request->items)->pluck('product_id')->unique()->values();
        $ownedCount = Product::where('seller_id', $seller->id)
            ->whereIn('id', $productIds)
            ->count();

        if ($ownedCount !== $productIds->count()) {
            return response()->json([
                'success' => false,
                'message' => __('seller.common.products_not_owned'),
            ], 403);
        }

        if ($refused = $this->priceRefused($request->pack_price, $request->items)) {
            return $refused;
        }

        DB::beginTransaction();

        try {
            $pack = Pack::create([
                'seller_id'         => $seller->id,
                'name'              => $request->name,
                'slug'              => Pack::uniqueSlug($request->name),
                'description'       => $request->description      ?? null,
                'short_description' => $request->short_description ?? null,
                'pack_price'        => $request->pack_price,
                'original_price'    => 0, // recalculated below
                'is_active'         => filter_var($request->input('is_active', true), FILTER_VALIDATE_BOOLEAN),
                'is_approved'       => true,
            ]);

            // Save image
            if ($request->hasFile('image')) {
                $path = $request->file('image')->store('packs', 'public');
                $pack->update(['image_path' => $path]);
            }

            // Save items
            $this->syncItems($pack, $request->items);

            // Recalculate original_price after items exist
            $pack->recalculateOriginalPrice();

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('seller.pack.created'),
                'data' => $this->formatPack($pack->load([
    'items.product.primaryImage',
    'items.product.variants.attributeOptions.attribute',
]), true),
            ], 201);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[SellerPack::store] ' . $e->getMessage(), [
                'file' => $e->getFile(), 'line' => $e->getLine(),
            ]);
            return response()->json([
                'success' => false,
                'message' => __('seller.pack.create_failed'),
                'debug'   => $e->getMessage(),
            ], 500);
        }
    }

    // ── Update ─────────────────────────────────────────────────────────────

    public function update(Request $request, int $id)
    {
        $pack = Pack::where('seller_id', $request->user()->id)->findOrFail($id);

        // Same price rules as create (AUDIT H-1), on the new items when they change
        try {
            $request->validate([
                'pack_price'         => 'sometimes|required|numeric|gt:0|regex:/^\d+(\.\d{1,3})?$/',
                'items'              => 'sometimes|required|array|min:1',
                'items.*.product_id' => 'required_with:items|integer',
                'items.*.quantity'   => 'required_with:items|integer|min:1',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        }
        $items = $request->has('items')
            ? $request->items
            : $pack->items()->get(['product_id', 'quantity'])->map(fn ($i) => ['product_id' => $i->product_id, 'quantity' => $i->quantity])->all();
        if ($refused = $this->priceRefused($request->input('pack_price', $pack->pack_price), $items)) {
            return $refused;
        }

        DB::beginTransaction();
        try {
            $pack->update([
                'name'              => $request->input('name', $pack->name),
                'slug'              => Pack::uniqueSlug($request->input('name', $pack->name), $pack->id),
                'description'       => $request->input('description',       $pack->description),
                'short_description' => $request->input('short_description', $pack->short_description),
                'pack_price'        => $request->input('pack_price',        $pack->pack_price),
                'is_active'         => $request->has('is_active')
                    ? filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN)
                    : $pack->is_active,
            ]);

            // Replace image if new one uploaded
            if ($request->hasFile('image')) {
                if ($pack->image_path) {
                    Storage::disk('public')->delete($pack->image_path);
                }
                $pack->update(['image_path' => $request->file('image')->store('packs', 'public')]);
            }

            // Re-sync items if provided
            if ($request->has('items')) {
                $productIds = collect($request->items)->pluck('product_id')->unique()->values();
                $ownedCount = Product::where('seller_id', $request->user()->id)
                    ->whereIn('id', $productIds)
                    ->count();

                if ($ownedCount !== $productIds->count()) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => __('seller.common.products_not_owned'),
                    ], 403);
                }

                $this->syncItems($pack, $request->items);
                $pack->recalculateOriginalPrice();
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => __('seller.pack.updated'),
'data' => $this->formatPack($pack->load([
    'items.product.primaryImage',
    'items.product.variants.attributeOptions.attribute',
]), true),            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('[SellerPack::update] ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * A pack must cost more than 0 and less than its items at their current
     * prices (product price × quantity). Null = accepted.
     */
    private function priceRefused($price, array $items): ?\Illuminate\Http\JsonResponse
    {
        $priceM = \App\Support\Millimes::of(is_numeric($price) ? (string) $price : 0);
        if ($priceM <= 0) {
            return response()->json(['success' => false, 'message' => __('seller.pack.price_positive'),
                'errors' => ['pack_price' => [__('seller.pack.price_positive')]]], 422);
        }
        $prices = Product::whereIn('id', collect($items)->pluck('product_id')->map(fn ($id) => (int) $id))->pluck('price', 'id');
        $itemsM = collect($items)->sum(fn ($row) => \App\Support\Millimes::of($prices[(int) $row['product_id']] ?? 0) * max(1, (int) ($row['quantity'] ?? 1)));
        if ($priceM >= $itemsM) {
            $msg = __('seller.pack.price_below_items', [
                'price' => \App\Support\Millimes::toDecimal($priceM), 'items' => \App\Support\Millimes::toDecimal($itemsM),
            ]);
            return response()->json(['success' => false, 'message' => $msg, 'errors' => ['pack_price' => [$msg]]], 422);
        }
        return null;
    }

    // ── Destroy ────────────────────────────────────────────────────────────

    public function destroy(Request $request, int $id)
    {
        $pack = Pack::where('seller_id', $request->user()->id)->findOrFail($id);
        $pack->delete(); // boot() handles image cleanup
        return response()->json(['success' => true, 'message' => __('seller.pack.deleted')]);
    }

    /**
     * POST /api/seller/packs/preview — read-only: a draft pack's prices as buyers see them
     * (same PricingService::packClient the storefront cards use). Nothing is saved.
     * Body: pack_price, items[{product_id, quantity}]
     */
    public function preview(Request $request)
    {
        $v = $request->validate([
            'pack_price'         => 'required|numeric|min:0',
            'items'              => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer',
            'items.*.quantity'   => 'required|integer|min:1',
        ]);
        $products = Product::where('seller_id', $request->user()->id)
            ->whereIn('id', collect($v['items'])->pluck('product_id')->map(fn ($i) => (int) $i))
            ->get()->keyBy('id');

        $items = collect($v['items'])->filter(fn ($r) => $products->has((int) $r['product_id']))->map(function ($r) use ($products) {
            $item = new PackItem(['product_id' => (int) $r['product_id'], 'quantity' => (int) $r['quantity']]);
            $item->setRelation('product', $products[(int) $r['product_id']]);
            return $item;
        })->values();

        if ($items->isEmpty()) {
            return response()->json(['success' => true, 'data' => null]);
        }
        $pack = new Pack(['pack_price' => $v['pack_price'], 'original_price' => 0]);
        $pack->setRelation('items', $items);

        // Same split and commission as an order of this pack
        $money = app(\App\Services\Orders\OrderPricing::class)->previewPack(
            (int) $request->user()->id,
            \App\Support\Millimes::of((string) $v['pack_price']),
            $items->map(fn ($i) => ['product' => $i->product, 'variant' => null, 'per_pack' => $i->quantity])->all(),
        );

        return response()->json(['success' => true, 'data' => app(\App\Services\Pricing\PricingService::class)->packClient($pack) + [
            'products_total' => \App\Support\Millimes::toFloat($money['price_m']),
            'commission'     => \App\Support\Millimes::toFloat($money['commission_m']),
            'you_receive'    => \App\Support\Millimes::toFloat($money['seller_m']),
        ]]);
    }

    // ── Seller's own products list (for item picker) ───────────────────────

    public function sellerProducts(Request $request)
    {
        $seller   = $request->user();
        $search   = $request->input('search', '');

        // ?all=1 (wizard): also list inactive / unapproved products, flagged, so they can be shown greyed out
        $all      = $request->boolean('all');

        $products = Product::where('seller_id', $seller->id)
            ->when(!$all, fn($q) => $q->where('is_active', true)->where('is_approved', true))
            ->when($search, fn($q) => $q->where('name', 'like', "%{$search}%"))
            ->with([
                'primaryImage',
                'variants:id,product_id,stock,price_override,is_active',
                'variants.attributeOptions.attribute:id,slug,name,name_fr,name_ar',
            ])
            ->orderBy('name')
            ->limit(500)
            ->get()
            ->map(fn($p) => [
                'id'                => $p->id,
                'name'              => $p->name,
                'price'             => (float) $p->price,
                'parcel_size'       => \App\Support\ParcelSize::normalize($p->parcel_size),
                'primary_image_url' => $p->primary_image_url,
                'is_active'         => (bool) $p->is_active,
                'is_approved'       => (bool) $p->is_approved,
                'has_variants'      => $p->variants->isNotEmpty(),
                'is_made_to_order'  => $p->isMadeToOrder(),
                'preparation_days'  => $p->isMadeToOrder() ? $p->preparation_days : null,
                'stock'             => $p->variants->isNotEmpty()
                    ? (int) $p->variants->sum('stock')
                    : (int) $p->stock,
                'variants'          => SizeOrder::variants($p->variants)->map(fn($v) => [
                    'id'             => $v->id,
                    'label'          => $v->label,
                    'stock'          => $v->stock,
                    'price_override' => $v->price_override,
                    'is_active'      => $v->is_active,
                    'option_map'     => $v->option_map,
                ]),
            ]);

        return response()->json(['success' => true, 'data' => $products]);
    }

    // ── Stats ──────────────────────────────────────────────────────────────

    public function stats(Request $request)
    {
        $seller = $request->user();
        return response()->json([
            'success' => true,
            'data' => [
                'total'    => Pack::where('seller_id', $seller->id)->count(),
                'active'   => Pack::where('seller_id', $seller->id)->where('is_active', true)->count(),
                'approved' => Pack::where('seller_id', $seller->id)->where('is_approved', true)->count(),
                'pending'  => Pack::where('seller_id', $seller->id)->where('is_approved', false)->count(),
            ],
        ]);
    }

    // ── Private helpers ────────────────────────────────────────────────────

    /**
     * Replace all pack items with the new payload.
     * $itemsData = [['product_id' => X, 'variant_id' => Y|null, 'quantity' => N], ...]
     */
    private function syncItems(Pack $pack, array $itemsData): void
{
    $pack->items()->delete();

    foreach ($itemsData as $idx => $row) {
        $product = Product::find((int) $row['product_id']);
        if (!$product) continue;

        // allowed_variant_ids: array of variant IDs seller wants to expose,
        // or null/empty = all active variants
        $allowedIds = null;
        if (!empty($row['allowed_variant_ids']) && is_array($row['allowed_variant_ids'])) {
            $allowedIds = array_values(array_map('intval', $row['allowed_variant_ids']));
        }

        // Snapshot: use lowest available variant price (or product price)
        $unitPrice = (float) $product->price;
        if ($allowedIds) {
            $override = \App\Models\ProductVariant::whereIn('id', $allowedIds)
                ->whereNotNull('price_override')
                ->min('price_override');
            if ($override !== null) $unitPrice = (float) $override;
        }

        PackItem::create([
            'pack_id'              => $pack->id,
            'product_id'           => $product->id,
            'allowed_variant_ids'  => $allowedIds,
            'quantity'             => max(1, (int) ($row['quantity'] ?? 1)),
            'unit_price_snapshot'  => $unitPrice,
            'order'                => $idx,
        ]);
    }
}

    /**
     * Format a pack for the API response.
     */
    private function formatPack(Pack $pack, bool $withItems = false): array
{
    $data = [
        'id'                => $pack->id,
        'name'              => $pack->name,
        'slug'              => $pack->slug,
        'description'       => $pack->description,
        'short_description' => $pack->short_description,
        'image_url'         => $pack->image_url,
        'pack_price'        => (float) $pack->pack_price,
        'original_price'    => (float) $pack->original_price,
        'savings'           => $pack->savings,
        'is_active'         => $pack->is_active,
        'is_approved'       => $pack->is_approved,
        'views'             => $pack->views,
        'created_at'        => $pack->created_at,
    ];

    if ($withItems) {
        $items = $pack->relationLoaded('items')
            ? $pack->items
            : $pack->items()->with([
                'product:id,name,slug,price,is_active,is_approved,is_made_to_order,preparation_days',
                'product.primaryImage',
                'product.variants' => fn($q) => $q
                    ->where('is_active', true)
                    ->with(['attributeOptions.attribute:id,slug,name,name_fr,name_ar,type']),
            ])->orderBy('order')->get();

        $minUnits = PHP_INT_MAX;

        $data['items'] = $items->map(function ($item) use (&$minUnits) {

            $allVariants = $item->product
                ? $item->product->variants
                : collect();

            $allowedIds = $item->allowed_variant_ids;

            $availableVariants = SizeOrder::variants($allVariants
                ->when(
                    !empty($allowedIds),
                    fn($c) => $c->whereIn('id', $allowedIds)
                ))
                ->map(fn($v) => [
                    'id'             => $v->id,
                    'label'          => $v->label,
                    'stock'          => $v->stock,
                    'price_override' => $v->price_override,
                    'option_map'     => $v->option_map,
                ])
                ->values();

            // Made to order never limits the pack
            $maxStock = $item->product?->isMadeToOrder()
                ? \App\Support\MadeToOrder::MAX_PER_LINE * max(1, (int) $item->quantity)
                : ($availableVariants->isNotEmpty()
                    ? $availableVariants->max('stock')
                    : ($item->product?->stock ?? 0));

            $units    = $item->quantity > 0
                ? intdiv((int) $maxStock, (int) $item->quantity)
                : 0;
            $minUnits = min($minUnits, $units);

            return [
                'id'                  => $item->id,
                'product_id'          => $item->product_id,
                'allowed_variant_ids' => $item->allowed_variant_ids,
                'quantity'            => $item->quantity,
                'unit_price_snapshot' => (float) $item->unit_price_snapshot,
                'order'               => $item->order,
                'available_variants'  => $availableVariants,
                'product'             => $item->product ? [
                    'id'                => $item->product->id,
                    'name'              => $item->product->name,
                    'slug'              => $item->product->slug,
                    'price'             => (float) $item->product->price,
                    'primary_image_url' => $item->product->primary_image_url,
                    'has_variants'      => $allVariants->isNotEmpty(),
                    'is_made_to_order'  => $item->product->isMadeToOrder(),
                    'preparation_days'  => $item->product->isMadeToOrder() ? $item->product->preparation_days : null,
                ] : null,
            ];
        })->values();

        $data['available_stock'] = $minUnits === PHP_INT_MAX ? 0 : $minUnits;
    }

    return $data;
}
    /**
     * Unique slug generator (also used by Pack model, mirrored here for update slugging).
     */
    public static function uniquePackSlug(string $name, ?int $excludeId = null): string
    {
        $base    = Str::slug($name);
        $slug    = $base;
        $counter = 2;
        while (true) {
            $q = DB::table('packs')->where('slug', $slug);
            if ($excludeId) $q->where('id', '!=', $excludeId);
            if (!$q->exists()) break;
            $slug = $base . '-' . $counter++;
        }
        return $slug;
    }
}