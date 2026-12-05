<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Models\AttributeOption;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductModerationLog;
use App\Models\ProductVariant;
use App\Services\PriceHistory;
use App\Services\ProductImages;
use App\Services\ProductChangeTracker;
use App\Support\Multicolor;
use App\Support\Occasions;
use App\Support\ProductListingRules;
use App\Support\StockLevels;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use App\Support\ProductIdentifiers;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SellerProductController extends Controller
{
    // ── Index ──────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $seller = $request->user();
        $query  = $seller->products()->with([
            'category:id,name,name_fr,name_ar,slug',
            'subcategory:id,name,name_fr,name_ar,slug',
            'primaryImage',
        ]);

        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn($q) => $q->where('name', 'like', "%$s%")->orWhere('sku', 'like', "%$s%"));
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN));
        }
        if ($request->filled('is_approved')) {
            $query->where('is_approved', filter_var($request->is_approved, FILTER_VALIDATE_BOOLEAN));
        }

        // Restock filter: effective stock = active variants' sum, or the product's own stock
        if (in_array($request->input('stock_filter'), ['out', 'low'], true)) {
            $eff = '(CASE WHEN EXISTS (SELECT 1 FROM product_variants pv WHERE pv.product_id = products.id)
                          THEN (SELECT COALESCE(SUM(pv.stock),0) FROM product_variants pv WHERE pv.product_id = products.id AND pv.is_active = 1)
                          ELSE products.stock END)';
            $query->where('is_made_to_order', false);   // never low / out of stock
            $request->input('stock_filter') === 'out'
                ? $query->whereRaw("$eff <= 0")
                : $query->whereRaw("$eff BETWEEN 0 AND 5"); // low = restock list: sold out + 1–5
        }

        $products = $query->orderByDesc('created_at')
            ->paginate((int) $request->input('per_page', 12));

        $itemColNames = array_map(
            fn($c) => $c->Field,
            DB::select('SHOW COLUMNS FROM order_items')
        );

        $debugMode    = (bool) config('alerts.debug_mode') || $request->boolean('alert_debug');
        $alertService = new \App\Services\ProductAlertService($debugMode);

        $products->getCollection()->transform(function ($p) use ($alertService) {
                $appUrl = rtrim(config('app.url'), '/');
                $p->primary_image_url = $p->primaryImage
                    ? $appUrl . Storage::url($p->primaryImage->image_path)
                    : null;
            $p->has_variants  = $p->variants()->exists();
            $p->variant_stock = $p->variants()->where('is_active', true)->sum('stock');
            $p->reference_price = PriceHistory::lowestFor($p);
            return $p;
        });

        $withAlerts = $alertService->attachAlerts(
            $products->getCollection(),
            $seller->id,
            $itemColNames
        );
        $products->getCollection()->replace($withAlerts);

        return response()->json(['success' => true, 'data' => $products]);
    }

    // ── Show ───────────────────────────────────────────────────────────────────

    public function show(Request $request, $id)
    {
        $product = $request->user()->products()
            ->with([
                'category:id,name,name_fr,name_ar,slug',
                'subcategory:id,name,name_fr,name_ar,slug',
                'images',
                'primaryImage',
                'attributeValues.attribute',
                'variants.attributeOptions.attribute',
            ])
            ->findOrFail($id);

        try {
            $product->load('variants.images');
        } catch (\Throwable $e) {
            Log::warning('[SellerProduct::show] variants.images not available: ' . $e->getMessage());
        }
        $appUrl = rtrim(config('app.url'), '/');
       $product->primary_image_url = $product->primaryImage
    ? $appUrl . Storage::url($product->primaryImage->image_path)
    : null;

$product->images->each(fn($img) => $img->url = $appUrl . Storage::url($img->image_path));
        // The Multicolore description has its own field (not an info attribute of the form)
        $product->multicolor_label = Multicolor::labelFor($product);
        Multicolor::applyToProduct($product);
        $product->existing_attributes = $product->attributeValues
            ->reject(fn($v) => optional($v->attribute)->slug === Multicolor::LABEL_ATTRIBUTE)
            ->mapWithKeys(fn($v) => [
                $v->attribute->slug => $v->attribute->decodeValue($v->value),
            ]);

$product->variant_rows = $product->variants->map(function ($v) use ($appUrl) {

            $colorGroup  = [];
            $nonColorMap = [];

            foreach ($v->attributeOptions as $opt) {
                $attr = $opt->getAttribute('attribute') ?? $opt->getRelation('attribute');
                $slug = $attr ? $attr->slug : null;

                if ($slug === 'color') {
                    $colorGroup[] = [
                        'id'        => $opt->id,
                        'value'     => $opt->value,
                        'color_hex' => $opt->color_hex ?? null,
                    ];
                } elseif ($slug) {
                    $nonColorMap[$slug] = [
                        'id'        => $opt->id,
                        'value'     => $opt->value,
                        'color_hex' => $opt->color_hex ?? null,
                    ];
                }
            }

            usort($colorGroup, fn($a, $b) => $a['id'] <=> $b['id']);
            ksort($nonColorMap);

            $optionMap = [];

            if (!empty($colorGroup)) {
                $optionMap['color'] = [
                    'id'        => $colorGroup[0]['id'],
                    'ids'       => array_column($colorGroup, 'id'),
                    'value'     => implode('+', array_column($colorGroup, 'value')),
                    'color_hex' => $colorGroup[0]['color_hex'],
                ];
            }

            foreach ($nonColorMap as $slug => $entry) {
                $optionMap[$slug] = $entry;
            }

            $labelParts = [];
            if (isset($optionMap['color'])) {
                $labelParts[] = $optionMap['color']['value'];
            }
            foreach ($optionMap as $slug => $entry) {
                if ($slug !== 'color') {
                    $labelParts[] = $entry['value'];
                }
            }
            $label = implode(' / ', array_filter($labelParts));

            $imageUrls = [];
            if ($v->relationLoaded('images')) {
               $imageUrls = $v->images
                ->map(fn($i) => $appUrl . Storage::url($i->image_path))
                ->toArray();
            }

            return [
                'id'             => $v->id,
                'option_ids'     => $v->attributeOptions->pluck('id')->toArray(),
                'stock'          => $v->stock,
                'price_override' => $v->price_override !== null ? (string) $v->price_override : '',
                'sku'            => $v->sku ?? '',
                'is_active'      => $v->is_active,
                'label'          => $label,
                'option_map'     => $optionMap,
                'image_urls'     => $imageUrls,
            ];
        });

        // Per-variant stock card; the total always comes from the active variants
        $product->load('seller:id,stock_alert_threshold');
        $product->stock_breakdown = StockLevels::breakdown($product);
        $product->stock           = $product->stock_breakdown['total'];
        $product->shop_low_stock_threshold = (int) ($product->seller->stock_alert_threshold ?? config('stock.low_stock_threshold', 2));
        $product->unsetRelation('seller');

        $product->pricing = $this->pricingRules($product);
        // Images as the form edits them: gallery + one set per color group
        $product->image_sets = ProductImages::sets($product->fresh());

        $product->moderation_status = $product->moderationStatus();
        $product->changes_request   = null;
        if ($product->changes_requested_at) {
            $log = $product->moderationLogs()->where('action', 'changes_requested')->first();
            if ($log) {
                $product->changes_request = [
                    'reasons'      => $log->reason_labels,
                    'note'         => $log->note,
                    'requested_at' => optional($log->created_at)->toISOString(),
                ];
            }
        }

        return response()->json(['success' => true, 'data' => $product]);
    }

    // ── Stats ──────────────────────────────────────────────────────────────────

    public function stats(Request $request)
    {
        $seller = $request->user();
        return response()->json([
            'success' => true,
            'data'    => [
                'total'        => $seller->products()->count(),
                'active'       => $seller->products()->where('is_active', true)->count(),
                'approved'     => $seller->products()->where('is_approved', true)->count(),
                'pending'      => $seller->products()->where('is_approved', false)->count(),
                'total_stock'  => (int) $seller->products()->sum('stock'),
                'out_of_stock' => $seller->products()->where('stock', 0)->where('is_made_to_order', false)->count(),
                'total_views'  => (int) $seller->products()->sum('views'),
            ],
        ]);
    }

    // ── Store ──────────────────────────────────────────────────────────────────

    public function store(Request $request)
    {
        try {
            return $this->doStore($request);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('[SellerProduct::store] CRASH: ' . $e->getMessage(), [
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return response()->json([
                'success'     => false,
                'debug_error' => $e->getMessage(),
                'debug_file'  => basename($e->getFile()),
                'debug_line'  => $e->getLine(),
            ], 500);
        }
    }

    private function doStore(Request $request)
    {
        $allFiles = $request->allFiles();
        Log::info('[SellerProduct::store] START', [
            'has_images'       => !empty($allFiles['images']),
            'has_color_images' => !empty($allFiles['color_images']),
            'has_variants'     => !empty($request->input('variants')),
            'name'             => $request->input('name'),
]);

       try {
    $request->validate([
        'name'        => 'required|string|max:255',
        'price'       => 'required|numeric|min:0',
        // Made to order: stock means nothing, empty is stored as 0
        'stock'       => (\App\Support\MadeToOrder::requested($request->all()) ? 'nullable' : 'required') . '|integer|min:0',
        'category_id' => 'required|exists:categories,id',
        'low_stock_threshold' => 'nullable|integer|min:1|max:50',
        // Parcel size for the courier (S = small, L = large, XL = extra large): sets the delivery price.
        // Not sent (or empty) = ParcelSize::DEFAULT
        'parcel_size' => 'nullable|in:' . implode(',', \App\Support\ParcelSize::ALL),
        'short_description' => 'nullable|string|max:500',
    ] + \App\Support\MadeToOrder::rules() + ProductListingRules::variantStockRules(), [
        'parcel_size.in'       => __('seller.product.parcel_size_required'),
        'variants.*.stock.*'   => __('seller.product.rules.variant_stock_integer'),
    ]);
    $merch = $this->validateMerchandising($request, null);
    $this->validateVariantRules($request, null);
} catch (\Throwable $e) {
    Log::error('[SellerProduct::store] VALIDATION FAILED', ['error' => $e->getMessage()]);
    throw $e;
}

// ── Image presence check (outside try/catch) ──────────────────────────────


        $seller   = $request->user();
        $isActive = filter_var($request->input('is_active', true), FILTER_VALIDATE_BOOLEAN);

        // ── Plan limits (subscription_plans) ─────────────────────────────────
        $gate = app(\App\Services\PlanGate::class);
        if ($deny = $gate->canAddProduct($seller->id)) return $deny;

        // Images: gallery or one set per color group, applied once the variants exist
        $images = $this->readImageManifest($request, new Product(), $this->requestedGroupKeys($request, null));
        if ($images instanceof \Illuminate\Http\JsonResponse) return $images;

        $imageCount = $images ? ProductImages::countAfter($images['manifest']) : $this->imageCountAfterSave(null, $request);
        if ($deny = $gate->imagesWithinLimit($seller->id, $imageCount)) return $deny;

        // Listing quality rules shared with the admin "Add product" page (ProductListingRules)
        $variantRows = array_values(array_filter((array) $request->input('variants', []), fn($r) => is_array($r) && !empty($r['option_ids'])));
        $totalStock  = $variantRows
            ? (int) collect($variantRows)->filter(fn($r) => filter_var($r['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN))->sum(fn($r) => max(0, (int) ($r['stock'] ?? 0)))
            : (int) $request->input('stock');
        $ruleErrors = ProductListingRules::creationErrors([
            'category_id'       => (int) $request->input('category_id'),
            'subcategory_id'    => $request->filled('subcategory_id') ? (int) $request->input('subcategory_id') : null,
            'short_description' => $request->input('short_description'),
            'total_stock'       => $totalStock,
            'image_count'       => $imageCount,
            'made_to_order'     => \App\Support\MadeToOrder::requested($request->all()),
        ]);
        if ($variantRows && isset($ruleErrors['stock'])) {
            $ruleErrors['variants'] = $ruleErrors['stock'];
            unset($ruleErrors['stock']);
        }
        ProductListingRules::throwIfAny($ruleErrors);

        // One transaction for every row (product, attributes, variants, images): a failure part-way
        // leaves no half-created product behind. Search indexing runs after the commit.
        DB::beginTransaction();
        try {
            try {
                // Slug and SKU are always made here: a slug/sku sent by the seller (old app, old draft) is ignored
                $product = ProductIdentifiers::createWithUniqueSlug($request->name, fn(string $slug) => $seller->products()->create([
                    'name'              => $request->name,
                    'slug'              => $slug,
                    'sku'               => null,
                    'description'       => $request->description ?? null,
                    'short_description' => $request->short_description ?? null,
                    'price'             => $request->price,
                    'stock'             => (int) $request->stock,
                    'category_id'       => $request->category_id,
                    'subcategory_id'    => $request->subcategory_id ?: null,
                    'is_active'         => $isActive,
                    'is_approved'       => false,
                    'featured'          => false,
                    'views'             => 0,
                    'is_pack'           => $merch['is_pack'],
                    'pack_quantity'     => $merch['pack_quantity'],
                    'pack_contents'     => $merch['pack_contents'],
                    // Delivery is included in the displayed price (ChooseTounsi handles it): no seller option
                    'parcel_size'  => $request->input('parcel_size') ?: \App\Support\ParcelSize::DEFAULT,
                    // Confirmed only when a size was actually sent
                    'parcel_size_confirmed_at' => $request->filled('parcel_size') ? now() : null,
                    'low_stock_threshold' => $request->filled('low_stock_threshold') ? (int) $request->low_stock_threshold : null,
                ] + \App\Support\MadeToOrder::attributes($request->all())));
                ProductIdentifiers::assignSku($product);
                $product->syncOccasions($merch['occasions']);
                Log::info('[SellerProduct::store] Product created', ['id' => $product->id]);
            } catch (\Throwable $e) {
                Log::error('[SellerProduct::store] PRODUCT CREATE FAILED', ['error' => $e->getMessage()]);
                throw $e;
            }

            try {
                $this->saveAttributes($product, $request);
                Log::info('[SellerProduct::store] Attributes saved');
            } catch (\Throwable $e) {
                Log::error('[SellerProduct::store] ATTRIBUTES FAILED', ['error' => $e->getMessage()]);
                throw $e;
            }

            try {
                $this->saveVariants($product, $request);
                if (!empty($request->input('variants', []))) {
                    $product->fresh()->syncActiveStatusFromVariants();
                }
                $this->saveMulticolorLabel($product, $request);
                Log::info('[SellerProduct::store] Variants saved');
            } catch (\Throwable $e) {
                Log::error('[SellerProduct::store] VARIANTS FAILED', ['error' => $e->getMessage()]);
                throw $e;
            }

            if ($images) {
                $this->applyImageManifest($product, $images);
                Log::info('[SellerProduct::store] Images saved');
            } else {
                $this->saveLegacyImages($product, $request, 'store');
            }

            ProductModerationLog::record($product, 'submitted', ['to_status' => 'pending']);
            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }
        $this->notifyAdmins('created', $product, $seller);
        if (method_exists(\App\Http\Controllers\Api\Seller\BlackPepperController::class, 'clearSellerCache')) {
            \App\Http\Controllers\Api\Seller\BlackPepperController::clearSellerCache($seller->id);
        }
        Log::info('[SellerProduct::store] DONE', ['id' => $product->id]);

        return response()->json([
            'success' => true,
            'message' => __('seller.product.created_review'),
            'data'    => $product->load(['images', 'category', 'variants.attributeOptions.attribute']),
        ], 201);
    }

    // ── Update ─────────────────────────────────────────────────────────────────

    public function update(Request $request, $id)
    {
        $seller  = $request->user();
        $product = $seller->products()->findOrFail($id);

        Log::info('[SellerProduct::update] START', ['id' => $id]);

        $merch = $this->validateMerchandising($request, $product);
        $this->validateVariantRules($request, $product);
        // Empty = use the shop default (Paramètres de la boutique)
        $request->validate([
            'low_stock_threshold' => 'nullable|integer|min:1|max:50',
            'parcel_size'         => 'sometimes|required|in:' . implode(',', \App\Support\ParcelSize::ALL),
            'stock'               => 'sometimes|nullable|integer|min:0',
            'short_description'   => 'nullable|string|max:500',
        ] + \App\Support\MadeToOrder::rules() + ProductListingRules::variantStockRules(), [
            'parcel_size.required' => __('seller.product.parcel_size_required'),
            'parcel_size.in'       => __('seller.product.parcel_size_required'),
            'variants.*.stock.*'   => __('seller.product.rules.variant_stock_integer'),
        ]);
        // Edits stay lenient (stock 0 = sold out is fine): only what the edit changes is checked
        ProductListingRules::throwIfAny(ProductListingRules::updateErrors(
            $product, $request->only(['category_id', 'subcategory_id', 'short_description'])
        ));

        $images = $this->readImageManifest($request, $product, $this->requestedGroupKeys($request, $product));
        if ($images instanceof \Illuminate\Http\JsonResponse) return $images;

        // Only uploads are checked, so products already above a lowered limit stay editable
        $imageCount = $images ? ProductImages::countAfter($images['manifest']) : $this->imageCountAfterSave($product, $request);
        if ($this->countUploads($request) > 0
            && ($deny = app(\App\Services\PlanGate::class)->imagesWithinLimit($seller->id, $imageCount))) {
            return $deny;
        }

        // Live products: a lower price must be a discount (crossed-out price + badge)
        if ($violations = $this->priceDecreaseViolations($product, $request)) {
            return response()->json([
                'success' => false,
                'code'    => 'PRICE_DECREASE_REQUIRES_DISCOUNT',
                'message' => __('seller.product.price_decrease_discount'),
                'errors'  => ['price' => [__('seller.product.price_decrease_discount')]],
                'data'    => $violations,
            ], 422);
        }

        // A fixed-amount promotion on this product must stay below every new price
        if ($conflicts = $this->fixedDiscountConflicts($product, $request)) {
            return response()->json([
                'success' => false,
                'code'    => 'PRICE_BELOW_FIXED_DISCOUNT',
                'message' => $conflicts[0],
                'errors'  => ['price' => $conflicts],
            ], 422);
        }

        $tracker = app(ProductChangeTracker::class);
        $before  = $tracker->snapshot($product);

        $isActive = $request->has('is_active')
            ? filter_var($request->is_active, FILTER_VALIDATE_BOOLEAN)
            : $product->is_active;

        // Admin requested changes → any seller edit sends it back to the review queue
        $resubmitting = !$product->is_approved && $product->changes_requested_at !== null;

        try {
            $product->update([
                'name'              => $request->name              ?? $product->name,
                // Slug and SKU never change on a seller edit (product URLs keep working)
                'description'       => $request->description       ?? $product->description,
                'short_description' => $request->short_description ?? $product->short_description,
                'price'             => $request->price             ?? $product->price,
                // Made to order with the field sent empty: 0 (the column is not nullable)
                'stock'             => $request->stock ?? ($request->exists('stock') && \App\Support\MadeToOrder::requested($request->all(), $product) ? 0 : $product->stock),
                'category_id'       => $request->category_id       ?? $product->category_id,
                'subcategory_id'    => $request->subcategory_id    ?? $product->subcategory_id,
                'is_active'         => $isActive,
                'is_pack'           => $merch['is_pack'],
                'pack_quantity'     => $merch['pack_quantity'],
                'pack_contents'     => $merch['pack_contents'],
                'parcel_size'  => $request->input('parcel_size', $product->parcel_size ?? \App\Support\ParcelSize::DEFAULT),
            ] + \App\Support\MadeToOrder::attributes($request->all(), true)
              + ($request->filled('parcel_size') ? ['parcel_size_confirmed_at' => now()] : [])   // the seller chose (or confirmed) it
              + ($request->exists('low_stock_threshold')
                ? ['low_stock_threshold' => $request->filled('low_stock_threshold') ? (int) $request->low_stock_threshold : null]
                : []
            ) + ($resubmitting ? ['changes_requested_at' => null] : []));
            if ($merch['occasions'] !== null) $product->syncOccasions($merch['occasions']);
            Log::info('[SellerProduct::update] Product updated');
        } catch (\Throwable $e) {
            Log::error('[SellerProduct::update] PRODUCT UPDATE FAILED', ['error' => $e->getMessage()]);
            throw $e;
        }

        try {
            $this->saveAttributes($product, $request);
            Log::info('[SellerProduct::update] Attributes saved');
        } catch (\Throwable $e) {
            Log::error('[SellerProduct::update] ATTRIBUTES FAILED', ['error' => $e->getMessage()]);
            throw $e;
        }

        try {
            $this->saveVariants($product, $request);
            if (!empty($request->input('variants', []))) {
                $product->fresh()->syncActiveStatusFromVariants();
            }
            $this->saveMulticolorLabel($product, $request);
            Log::info('[SellerProduct::update] Variants saved');
        } catch (\Throwable $e) {
            Log::error('[SellerProduct::update] VARIANTS FAILED', ['error' => $e->getMessage()]);
            throw $e;
        }

        if ($images) {
            $this->applyImageManifest($product, $images);
            Log::info('[SellerProduct::update] Images saved');
        } else {
            if ($deleteIds = $request->input('delete_image_ids', [])) {
                foreach ($product->images()->whereIn('id', (array) $deleteIds)->get() as $img) {
                    Storage::disk('public')->delete($img->image_path);
                    $img->delete();
                }
            }
            $this->saveLegacyImages($product, $request, 'update');
        }

        if ($resubmitting) {
            ProductModerationLog::record($product, 'resubmitted', [
                'from_status' => 'changes_requested',
                'to_status'   => 'pending',
            ]);
        }
        // Every save is logged. Live products: one grouped admin notification
        // (none for stock-only saves). Products in review keep the review ping.
        $product->refresh();
        $tracker->record($product, $before, $seller, 'seller_edit', $product->is_approved);
        if (!$product->is_approved) {
            $this->notifyAdmins('updated', $product, $seller);
        }
        if (method_exists(\App\Http\Controllers\Api\Seller\BlackPepperController::class, 'clearSellerCache')) {
            \App\Http\Controllers\Api\Seller\BlackPepperController::clearSellerCache($seller->id);
        }

        return response()->json([
            'success' => true,
            'message' => __('seller.product.updated'),
            'data'    => $product->fresh(['images', 'category', 'variants.attributeOptions.attribute']),
        ]);
    }

    // ── Delete ─────────────────────────────────────────────────────────────────

 public function destroy(Request $request, $id)
{
    $seller = $request->user();
    // withTrashed: a product already removed (kept for its order history) answers "removed"
    // again instead of 404, so a retried delete is harmless.
    $product = $seller->products()->withTrashed()->findOrFail($id);
    $pid     = $product->id;
    $pname   = $product->name;

    if ($product->trashed()) {
        return response()->json(['success' => true, 'message' => __('seller.product.removed')]);
    }

    $hasOrders = \App\Models\OrderItem::where('product_id', $pid)->exists();

    if ($hasOrders) {
        // Soft delete — preserves order history and images
        DB::transaction(function () use ($product) {
            $product->update([
                'is_active'         => false,
                'is_approved'       => false,
                'deleted_by_seller' => true,
            ]);
            $product->delete(); // soft delete via SoftDeletes trait
        });

        $this->notifyAdmins('deactivated', $product, $seller);

        return response()->json([
            'success' => true,
            'message' => __('seller.product.removed'),
        ]);
    }

    // No orders — hard delete, clean everything. All rows go in one transaction (nothing is
    // half-deleted if a step fails); photo files are only removed once it has committed.
    $paths = $product->images()->pluck('image_path')->filter()->all();

    DB::transaction(function () use ($product) {
        $product->images()->delete();
        $product->attributeValues()->delete();
        $product->variants()->delete();
        $product->forceDelete(); // ← must be forceDelete, not delete()
    });

    Storage::disk('public')->delete($paths);

    $this->notifyAdmins('deleted', (object) ['id' => $pid, 'name' => $pname], $seller);

    return response()->json(['success' => true, 'message' => __('seller.product.deleted')]);
}

    // ── Image endpoints ─────────────────────────────────────────────────────────

    public function setPrimaryImage(Request $request, $productId, $imageId)
    {
        $product = $request->user()->products()->findOrFail($productId);
        $tracker = app(ProductChangeTracker::class);
        $before  = $tracker->snapshot($product);
        $product->images()->update(['is_primary' => false]);
        $product->images()->where('id', $imageId)->update(['is_primary' => true]);
        $tracker->record($product, $before, $request->user(), 'images', $product->is_approved);
        return response()->json(['success' => true, 'message' => __('seller.product.primary_updated')]);
    }

    public function destroyImage(Request $request, $productId, $imageId)
    {
        $product = $request->user()->products()->findOrFail($productId);

        if ($product->images()->count() <= 1) {
            return response()->json(['success' => false, 'message' => __('seller.product.last_image')], 400);
        }

        $image      = $product->images()->findOrFail($imageId);
        $wasPrimary = $image->is_primary;
        $tracker    = app(ProductChangeTracker::class);
        $before     = $tracker->snapshot($product);

        Storage::disk('public')->delete($image->image_path);
        $image->delete();

        if ($wasPrimary) {
            $product->images()->first()?->update(['is_primary' => true]);
        }
        $tracker->record($product, $before, $request->user(), 'images', $product->is_approved);

        return response()->json(['success' => true, 'message' => __('seller.product.image_deleted')]);
    }

    // ── Images ─────────────────────────────────────────────────────────────────

    /**
     * The form's image manifest (see ProductImages): the full ordered list of the
     * gallery and of each color group, with new files under uploads[key].
     * Returns null when the request uses the older images/color_images fields,
     * a 422 response when invalid, else ['manifest' => …, 'uploads' => …].
     */
    private function readImageManifest(Request $request, Product $product, array $groupKeys)
    {
        if (!$request->has('image_manifest')) return null;

        $manifest = json_decode((string) $request->input('image_manifest'), true);
        if (!is_array($manifest)) {
            return response()->json(['success' => false, 'message' => 'Invalid image data.', 'errors' => ['images' => ['Invalid image data.']]], 422);
        }
        $manifest += ['gallery' => [], 'color_groups' => []];
        $uploads  = array_filter((array) $request->file('uploads', []));

        $v = validator([], []);
        $v->after(fn($v) => ProductImages::validate($v, $product, $manifest, $uploads, $groupKeys, true));
        if ($v->fails()) {
            return response()->json(['success' => false, 'message' => $v->errors()->first(), 'errors' => $v->errors()], 422);
        }

        return ['manifest' => $manifest, 'uploads' => $uploads];
    }

    /** Color groups the product will have after this save. */
    private function requestedGroupKeys(Request $request, ?Product $product): array
    {
        $rows = (array) $request->input('variants', []);
        if ($rows) {
            return ProductImages::groupKeysFor(array_map(fn($r) => (array) ($r['option_ids'] ?? []), array_filter($rows, 'is_array')));
        }
        if (!$product) return [];
        return ProductImages::groupKeysFor(
            $product->variants()->get()->map(fn($v) => $v->attributeOptions->pluck('id')->all())
        );
    }

    /** Stores new files, rewrites image rows, then deletes the files that are no longer used. */
    private function applyImageManifest(Product $product, array $images): void
    {
        $stored = ProductImages::storeUploads($images['manifest'], $images['uploads']);
        try {
            $orphans = DB::transaction(fn() => ProductImages::apply($product, $images['manifest'], $stored));
        } catch (\Throwable $e) {
            foreach ($stored as $path) Storage::disk('public')->delete($path);
            throw $e;
        }
        ProductImages::deleteUnusedFiles($orphans);
    }

    /** Older clients: images[] (gallery) and color_images[group] uploads. */
    private function saveLegacyImages(Product $product, Request $request, string $step): void
    {
        try {
            $this->saveGeneralImages($product, $request);
            $this->saveColorImages($product, $request);
        } catch (\Throwable $e) {
            Log::error("[SellerProduct::$step] IMAGES FAILED", ['error' => $e->getMessage()]);
            throw $e;
        }
    }

    // ── Price rules ─────────────────────────────────────────────────────────────

    /**
     * Whether lowering this product's price must go through a discount: only
     * live products, and only when the seller's plan can create promotions
     * (otherwise the seller would have no way to lower a price at all).
     */
    private function discountRuleApplies(Product $product): bool
    {
        return $product->is_approved
            && app(\App\Services\PlanGate::class)->feature($product->seller_id, 'promotions') === null;
    }

    /**
     * Prices below both today's price and the 30-day lowest price. Going back
     * down to a price already charged in the last 30 days is allowed directly
     * (undoing an increase) — a discount could not show it as a reduction.
     */
    private function priceDecreaseViolations(Product $product, Request $request): array
    {
        if (!$this->discountRuleApplies($product)) return [];

        $below = fn(float $new, float $current, float $lowest) => $new < $current - 0.0005 && $new < $lowest - 0.0005;
        $out   = [];

        $curBase = round((float) $product->price, 3);
        $newBase = $request->filled('price') ? round((float) $request->input('price'), 3) : $curBase;
        $refBase = PriceHistory::lowest($product->id, null, $curBase);
        if ($below($newBase, $curBase, $refBase)) {
            $out['product'] = ['current_price' => $curBase, 'requested_price' => $newBase, 'reference_price' => $refBase];
        }

        $rows = collect((array) $request->input('variants', []))
            ->filter(fn($r) => is_array($r) && !empty($r['id']))
            ->keyBy(fn($r) => (int) $r['id']);

        foreach ($product->variants()->get() as $v) {
            $row      = $rows->get($v->id);
            $override = $row ? ($row['price_override'] ?? null) : $v->price_override;
            $follows  = $override === null || $override === '' || abs((float) $override - $newBase) < 0.0005;
            $curEff   = round((float) ($v->price_override ?? $curBase), 3);
            $newEff   = round((float) ($follows ? $newBase : $override), 3);
            $ref      = PriceHistory::lowest($product->id, $v->id, $curEff);
            // A drop that only comes from the base price is reported once, on the product
            if ($below($newEff, $curEff, $ref) && !(isset($out['product']) && $follows)) {
                $out['variants'][] = [
                    'id' => $v->id, 'label' => $v->label, 'current_price' => $curEff,
                    'requested_price' => $newEff, 'reference_price' => $ref,
                ];
            }
        }

        return $out;
    }

    /** Fixed-amount promotions the requested prices would make free (see PromotionService). */
    private function fixedDiscountConflicts(Product $product, Request $request): array
    {
        if (!$request->has('price') && !$request->has('variants')) return [];

        $newBase  = $request->filled('price') ? round((float) $request->input('price'), 3) : round((float) $product->price, 3);
        $existing = $product->variants()->get()->keyBy('id');
        $input    = $request->input('variants');
        // Same rule as saveVariants(): an empty list leaves the stored variants as they are
        $rows     = is_array($input) && $input
            ? collect($input)->filter(fn($r) => is_array($r))
            : $existing->map(fn($v) => ['id' => $v->id, 'price_override' => $v->price_override]);

        $lines = $rows->map(fn($r) => [
            'label' => !empty($r['id']) ? optional($existing->get((int) $r['id']))->label : null,
            'price' => isset($r['price_override']) && $r['price_override'] !== '' && $r['price_override'] !== null
                ? round((float) $r['price_override'], 3) : null,
        ])->values()->all();

        return app(\App\Services\PromotionService::class)->fixedDiscountConflicts($product, $newBase, $lines);
    }

    /** Pricing info for the seller edit form (lower-price popup). */
    private function pricingRules(Product $product): array
    {
        return [
            'discount_rule'            => $this->discountRuleApplies($product),
            'reference_price'          => PriceHistory::lowestFor($product),
            'variant_reference_prices' => (object) $product->variants()->get()
                ->mapWithKeys(fn($v) => [$v->id => PriceHistory::lowestFor($product, $v)])->all(),
            'window_days'              => PriceHistory::WINDOW_DAYS,
        ];
    }

    // ── Private helpers ─────────────────────────────────────────────────────────

    /**
     * Multi-pack + Season/Occasion fields, validated against fixed values (422 on error).
     * On update, omitted fields keep their stored value. A product saved as a pack
     * must have pack_quantity ≥ 2. Occasions only apply to Occasions::CATEGORY_SLUGS;
     * other categories are stored as all_season. 'occasions' is null when unchanged.
     */
    private function validateMerchandising(Request $request, ?Product $product): array
    {
        $isPack = $request->has('is_pack')
            ? filter_var($request->input('is_pack'), FILTER_VALIDATE_BOOLEAN)
            : (bool) $product?->is_pack;
        $qtyMissing = !$request->filled('pack_quantity') && ($request->has('pack_quantity') || !$product?->pack_quantity);

        $request->validate([
            'is_pack'       => 'sometimes|boolean',
            'pack_quantity' => [Rule::requiredIf($isPack && $qtyMissing), 'nullable', 'integer', 'min:2', 'max:1000'],
            'pack_contents' => 'nullable|string|max:500',
            'occasions'     => 'sometimes|array',
            'occasions.*'   => ['string', Rule::in(Occasions::keys())],
        ], [
            'pack_quantity.required' => __('seller.product.pack_quantity_required'),
            'occasions.*.in'         => __('seller.product.occasion_invalid'),
        ]);

        $categoryId = (int) ($request->input('category_id') ?: $product?->category_id);
        $occasions  = match (true) {
            $request->has('occasions')                    => Occasions::forCategory($categoryId, (array) $request->input('occasions')),
            !Occasions::appliesToCategory($categoryId)    => [Occasions::DEFAULT],
            $product === null                             => [Occasions::DEFAULT],
            default                                       => null,
        };

        return [
            'is_pack'       => $isPack,
            'pack_quantity' => $isPack
                ? ($request->filled('pack_quantity') ? (int) $request->input('pack_quantity') : $product?->pack_quantity)
                : null,
            'pack_contents' => $isPack
                ? ($request->has('pack_contents') ? (trim((string) $request->input('pack_contents')) ?: null) : $product?->pack_contents)
                : null,
            'occasions'     => $occasions,
        ];
    }

    private function saveAttributes(Product $product, Request $request): void
    {
        $attrs = $request->input('attributes', []);
        if (empty($attrs) || !is_array($attrs)) return;

        foreach ($attrs as $slug => $value) {
            $attr = \App\Models\Attribute::where('slug', $slug)->first();
            if (!$attr || $slug === Multicolor::LABEL_ATTRIBUTE) continue;

            $raw = in_array($attr->type, ['select', 'multiselect', 'color'])
                ? json_encode((array) $value)
                : (string) $value;

            $product->attributeValues()->updateOrCreate(
                ['attribute_id' => $attr->id],
                ['value'        => $raw]
            );
        }
    }

    /**
     * Variant rules: one color per variant, an option for every other axis (size /
     * pointure…), one Multicolore per product, and some stock on creation.
     * Combinations (and color sets) the product already has are accepted as they are,
     * so legacy products — several colors in one variant, no size — stay editable.
     */
    private function validateVariantRules(Request $request, ?Product $product): void
    {
        $request->validate(
            ['multicolor_label' => 'nullable|string|max:' . Multicolor::LABEL_MAX],
            ['multicolor_label.max' => __('seller.product.multicolor_label_max', ['max' => Multicolor::LABEL_MAX])]
        );

        $subId = (int) ($request->input('subcategory_id') ?: $product?->subcategory_id);
        $sub   = $subId ? \App\Models\Subcategory::find($subId) : null;
        $axes  = $sub ? $sub->variantAttributes()->get()->filter(fn($a) => $a->options->isNotEmpty())->values() : collect();
        if ($axes->isEmpty()) return;

        $optionAxis = [];   // option id => axis (attribute) id
        foreach ($axes as $axis) foreach ($axis->options as $o) $optionAxis[(int) $o->id] = (int) $axis->id;
        $colorAxis  = $axes->first(fn($a) => $a->slug === 'color' || $a->type === 'color');
        $colorsOf   = fn(array $ids) => array_values(array_filter($ids, fn($i) => $colorAxis && ($optionAxis[$i] ?? null) === (int) $colorAxis->id));

        $rows = array_values(array_filter((array) $request->input('variants', []), 'is_array'));
        if (!$rows) {
            // New product in a subcategory with variants: the combinations are required
            if (!$product) {
                throw ValidationException::withMessages(['variants' => [$colorAxis
                    ? __('seller.product.variant_color_required')
                    : __('seller.product.variant_axis_required', ['axis' => $axes->pluck('name')->implode(', ')])]]);
            }
            return;
        }

        $existingSets = [];
        $existingColorSets = [];
        if ($product) {
            foreach ($product->variants()->with('attributeOptions:id')->get() as $v) {
                $ids = $v->attributeOptions->pluck('id')->map(fn($i) => (int) $i)->sort()->values()->all();
                $existingSets[implode('-', $ids)] = true;
                $existingColorSets[implode('-', $colorsOf($ids))] = true;
            }
        }

        $errors = [];
        $seen   = [];
        $total  = 0;
        foreach ($rows as $row) {
            $ids = array_values(array_unique(array_filter(array_map('intval', (array) ($row['option_ids'] ?? [])), fn($i) => $i > 0)));
            if (!$ids) continue;
            sort($ids);
            $key = implode('-', $ids);
            if (filter_var($row['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN)) $total += max(0, (int) ($row['stock'] ?? 0));

            if (isset($seen[$key])) {
                $errors[] = Multicolor::inOptionIds($ids) ? __('seller.product.multicolor_once') : __('seller.product.variant_duplicate');
                continue;
            }
            $seen[$key] = true;
            if (isset($existingSets[$key])) continue;

            if ($colorAxis) {
                $colors = $colorsOf($ids);
                if (!$colors) {
                    $errors[] = __('seller.product.variant_color_required');
                } elseif (count($colors) > 1 && !isset($existingColorSets[implode('-', $colors)])) {
                    $errors[] = __('seller.product.variant_one_color');
                }
            }
            foreach ($axes as $axis) {
                if ($colorAxis && $axis->id === $colorAxis->id) continue;
                if (!collect($ids)->contains(fn($i) => ($optionAxis[$i] ?? null) === (int) $axis->id)) {
                    $errors[] = __('seller.product.variant_axis_required', ['axis' => $axis->name]);
                }
            }
        }

        if (!$product && $total <= 0 && !\App\Support\MadeToOrder::requested($request->all())) $errors[] = __('seller.product.variant_stock_required');

        if ($errors) throw ValidationException::withMessages(['variants' => array_values(array_unique($errors))]);
    }

    /** Keeps the Multicolore description only while the product has a Multicolore variant. */
    private function saveMulticolorLabel(Product $product, Request $request): void
    {
        if (!$request->has('variants') && !$request->has('multicolor_label')) return;

        $mcId  = Multicolor::optionId();
        $hasMc = $mcId && $product->variants()
            ->whereHas('attributeOptions', fn($q) => $q->where('attribute_options.id', $mcId))->exists();

        if (!$hasMc) {
            Multicolor::saveLabel($product, null);
        } elseif ($request->has('multicolor_label')) {
            Multicolor::saveLabel($product, $request->input('multicolor_label'));
        }
    }

    private function saveVariants(Product $product, Request $request): void
    {
        $variantsInput = $request->input('variants', []);
        if (empty($variantsInput) || !is_array($variantsInput)) return;

        $existingVariants = $product->variants()
            ->with('attributeOptions:id')
            ->get();

        $keepIds = [];

        foreach ($variantsInput as $row) {
            if (!is_array($row)) continue;

            $optionIds = array_values(array_filter(
                array_map('intval', (array) ($row['option_ids'] ?? [])),
                fn($id) => $id > 0
            ));
            if (empty($optionIds)) continue;

            $stock         = (int) ($row['stock'] ?? 0);
            $sku           = !empty($row['sku']) ? (string) $row['sku'] : null;
            $isActive      = filter_var($row['is_active'] ?? '1', FILTER_VALIDATE_BOOLEAN);
            $priceOverride = isset($row['price_override']) && $row['price_override'] !== '' && $row['price_override'] !== null
                ? (float) $row['price_override']
                : null;
            // Same as the base price = no custom price: the variant follows the base price
            // (a later base price change then applies to it too)
            if ($priceOverride !== null && abs($priceOverride - (float) $product->price) < 0.0005) {
                $priceOverride = null;
            }

            $existingId = isset($row['id']) && $row['id'] ? (int) $row['id'] : null;
            $variant    = $existingId
                ? $existingVariants->firstWhere('id', $existingId)
                : null;

            if (!$variant) {
                $sortedIncoming = $optionIds;
                sort($sortedIncoming);
                $count = count($sortedIncoming);

                $variant = $existingVariants->first(function ($v) use ($sortedIncoming, $count) {
                    $vIds = $v->attributeOptions->pluck('id')->sort()->values()->toArray();
                    return count($vIds) === $count && $vIds === $sortedIncoming;
                });
            }

            if ($variant) {
                $variant->update([
                    'stock'          => $stock,
                    'price_override' => $priceOverride,
                    'sku'            => $sku,
                    'is_active'      => $isActive,
                ]);
            } else {
                $variant = ProductVariant::create([
                    'product_id'     => $product->id,
                    'stock'          => $stock,
                    'price_override' => $priceOverride,
                    'sku'            => $sku,
                    'is_active'      => $isActive,
                ]);
            }

            $variant->attributeOptions()->sync($optionIds);
            $keepIds[] = $variant->id;
        }

        if (!empty($keepIds)) {
            $product->variants()->whereNotIn('id', $keepIds)->delete();
        }
    }

    private function saveGeneralImages(Product $product, Request $request): void
    {
        if (!$request->hasFile('images')) return;

        $maxOrder = $product->images()->max('order') ?? -1;
        $isFirst  = $product->images()->count() === 0;

        foreach ((array) $request->file('images') as $i => $file) {
            if (!$file || !$file->isValid()) continue;

            $path = $file->store('products', 'public');

            ProductImage::create([
                'product_id' => $product->id,
                'image_path' => $path,
                'order'      => $maxOrder + $i + 1,
                'is_primary' => $isFirst && $i === 0,
            ]);
        }
    }

   private function saveColorImages(Product $product, Request $request): void
{
    $allFiles = $request->allFiles();
    if (empty($allFiles['color_images'])) return;

    $colorImagesInput = $allFiles['color_images'];
    if (empty($colorImagesInput) || !is_array($colorImagesInput)) return;

    // ── STEP 1: Parse ALL groups into memory ───────────────────────────
    $groups = [];

    foreach ($colorImagesInput as $groupKey => $files) {
        $colorOptionIds = array_values(array_filter(
            array_map('intval', explode('_', (string) $groupKey)),
            fn($id) => $id > 0
        ));

        if (empty($colorOptionIds)) continue;
        sort($colorOptionIds);

        $validFiles = array_values(array_filter(
            (array) $files,
            fn($f) => $f && method_exists($f, 'isValid') && $f->isValid()
        ));

        if (empty($validFiles)) continue;

        $groups[] = [
            'ids'   => $colorOptionIds,
            'files' => $validFiles,
            'key'   => implode('|', $colorOptionIds),
        ];
    }

    if (empty($groups)) return;

    // ── STEP 2: Delete ALL existing color images ────────────────────────
    $existingColorImages = $product->images()
        ->whereNotNull('color_option_id')
        ->get();

    $pathCounts = [];
    foreach ($existingColorImages as $img) {
        $pathCounts[$img->image_path] = ($pathCounts[$img->image_path] ?? 0) + 1;
    }
    foreach ($existingColorImages as $img) {
        $pathCounts[$img->image_path]--;
        if ($pathCounts[$img->image_path] === 0) {
            Storage::disk('public')->delete($img->image_path);
        }
        $img->delete();
    }

    // ── STEP 3: Build a map of which IDs are shared across groups ──────
    // For each group, find which of its IDs are NOT used in any other group.
    // If a truly unique ID exists, use only that.
    // If ALL IDs are shared, store one row per ID so the exact-match
    // retrieval in ProductController can find the right group.
    $allGroupIds = [];
    foreach ($groups as $group) {
        foreach ($group['ids'] as $id) {
            $allGroupIds[$id][] = $group['key'];
        }
    }

    // ── STEP 4: Save all groups ─────────────────────────────────────────
    $maxOrder   = $product->images()->max('order') ?? -1;
    $hasPrimary = $product->images()->where('is_primary', true)->exists();
    $orderIdx   = 0;

    foreach ($groups as $group) {
        $colorOptionIds = $group['ids'];

        // Find IDs that belong ONLY to this group
        $uniqueIds = array_values(array_filter(
            $colorOptionIds,
            fn($id) => count($allGroupIds[$id]) === 1
        ));

        // If we have unique IDs, store just one row using the first unique ID.
        // If NO unique ID exists (all IDs shared), store one row per ID
        // so ProductController exact-match can find this group.
        $storageIds = !empty($uniqueIds)
            ? [$uniqueIds[0]]
            : $colorOptionIds;  // store all IDs — exact match will resolve correctly

        foreach ($group['files'] as $file) {
            $path       = $file->store('products', 'public');
            $setPrimary = !$hasPrimary && $orderIdx === 0;

            foreach ($storageIds as $storageId) {
                ProductImage::create([
                    'product_id'      => $product->id,
                    'variant_id'      => null,
                    'color_option_id' => $storageId,
                    'image_path'      => $path,
                    'order'           => $maxOrder + $orderIdx + 1,
                    'is_primary'      => $setPrimary && ($storageId === $storageIds[0]),
                ]);
            }

            if ($setPrimary) $hasPrimary = true;
            $orderIdx++;
        }

        Log::info('[SellerProduct::saveColorImages] Group saved', [
            'key'         => $group['key'],
            'ids'         => $colorOptionIds,
            'storage_ids' => $storageIds,
            'files'       => count($group['files']),
        ]);
    }
}
    /** Image files uploaded in this request (general, color and variant images). */
    private function countUploads(Request $request): int
    {
        $files = $request->allFiles();
        $count = function ($v) use (&$count) {
            if (is_array($v)) return array_sum(array_map($count, $v));
            return $v instanceof \Illuminate\Http\UploadedFile ? 1 : 0;
        };
        return $count($files['images'] ?? []) + $count($files['color_images'] ?? []) + $count($files['uploads'] ?? []);
    }

    /** Distinct images the product will have once this request is saved. */
    private function imageCountAfterSave(?Product $product, Request $request): int
    {
        $incoming = $this->countUploads($request);
        if (!$product) return $incoming;

        $existing = $product->images()->get(['id', 'image_path', 'color_option_id']);
        $deleted  = array_map('intval', (array) $request->input('delete_image_ids', []));
        $existing = $existing->reject(fn($img) => in_array($img->id, $deleted, true));
        // saveColorImages() replaces every color image when new ones are uploaded
        if (!empty($request->allFiles()['color_images'])) {
            $existing = $existing->whereNull('color_option_id');
        }
        return $existing->unique('image_path')->count() + $incoming;
    }

    
    private function notifyAdmins(string $action, $product, $seller): void
    {
        try {
            $notificationClass = 'App\\Notifications\\ProductActionNotification';
            if (!class_exists($notificationClass)) return;

            $admins = \App\Models\User::where('role', 'admin')
                ->where('is_active', true)
                ->get();

            if ($admins->isEmpty()) return;

            \Illuminate\Support\Facades\Notification::send(
                $admins,
                new $notificationClass(
                    $action,
                    $product->id,
                    $product->name,
                    $seller->name,
                    $seller->id
                )
            );
        } catch (\Throwable $e) {
            Log::error('[SellerProduct] Notification failed: ' . $e->getMessage());
        }
    }
}