<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\Subcategory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Services\Catalog\CategoryImages;
use App\Services\Catalog\SubcategoryBar;
use App\Services\Gender\GenderMenu;

class CategoryController extends Controller
{
    /**
     * GET /api/categories
     */
    public function index(CategoryImages $images)
    {
        $categories = Category::active()->ordered()
            ->select(['id', 'name', 'name_ar', 'name_fr', 'slug', 'icon', 'image', 'is_gendered'])
            ->get();

        // image_url: admin custom image, else the photo of the category's best product (cached, see CategoryImages)
        $categories->each(function ($c) use ($images) {
            [$url, $source] = $images->forCategory((int) $c->id);
            $c->setAttribute('image_url', $url);
            $c->setAttribute('image_source', $source);
        });

        return response()->json(['success' => true, 'data' => $categories]);
    }

    /**
     * GET /api/categories/tree
     * Categories page: every active category with its photo and its subcategories that have
     * visible products (photo + count). Cached 10 min; rebuilt at once after an admin edit.
     * [{ id, slug, name, name_fr, name_ar, icon, is_gendered, image_url, image_source,
     *    product_count, has_products, show_in_menu,
     *    subcategories: [{ id, slug, name, name_fr, name_ar, icon, count, image_url, image_source }] }]
     */
    public function tree(CategoryImages $images, GenderMenu $menu)
    {
        $hide = $menu->hideEmpty();
        $key  = 'category_tree:m' . $menu->version() . ':p' . SubcategoryBar::version() . ':h' . (int) $hide;

        $data = Cache::remember($key, 600, function () use ($images, $hide) {
            $cats = DB::table('categories')->where('is_active', true)->orderBy('order')->orderBy('id')
                ->get(['id', 'slug', 'name', 'name_fr', 'name_ar', 'icon', 'is_gendered']);
            $subs = DB::table('subcategories')->where('is_active', true)->orderBy('order')->orderBy('id')
                ->get(['id', 'category_id', 'slug', 'name', 'name_fr', 'name_ar', 'icon'])->groupBy('category_id');

            $visible = fn () => DB::table('products')->whereNull('deleted_at')
                ->where('is_approved', true)->where('is_active', true);
            $subCounts = $visible()->whereNotNull('subcategory_id')->groupBy('subcategory_id')
                ->pluck(DB::raw('COUNT(*) as n'), 'subcategory_id');
            $catCounts = $visible()->whereNotNull('category_id')->groupBy('category_id')
                ->pluck(DB::raw('COUNT(*) as n'), 'category_id');

            return $cats->map(function ($c) use ($images, $subs, $subCounts, $catCounts, $hide) {
                [$url, $source] = $images->forCategory((int) $c->id);
                $n = (int) ($catCounts[$c->id] ?? 0);
                return [
                    'id' => (int) $c->id, 'slug' => $c->slug,
                    'name' => $c->name, 'name_fr' => $c->name_fr, 'name_ar' => $c->name_ar,
                    'icon' => $c->icon, 'is_gendered' => (bool) $c->is_gendered,
                    'image_url' => $url, 'image_source' => $source,
                    'product_count' => $n, 'has_products' => $n > 0, 'show_in_menu' => !$hide || $n > 0,
                    'subcategories' => ($subs[$c->id] ?? collect())
                        ->map(function ($s) use ($images, $subCounts) {
                            [$u, $src] = $images->forSubcategory((int) $s->id);
                            return [
                                'id' => (int) $s->id, 'slug' => $s->slug,
                                'name' => $s->name, 'name_fr' => $s->name_fr, 'name_ar' => $s->name_ar,
                                'icon' => $s->icon, 'count' => (int) ($subCounts[$s->id] ?? 0),
                                'image_url' => $u, 'image_source' => $src,
                            ];
                        })
                        ->filter(fn ($s) => $s['count'] > 0)->values()->all(),
                ];
            })->all();
        });

        return response()->json(['success' => true, 'data' => $data]);
    }

    /**
     * GET /api/categories/with-products
     */
    public function withProducts()
    {
        $categories = Category::active()->ordered()
            ->select(['id', 'name', 'name_ar', 'name_fr', 'slug', 'icon', 'image'])
            ->whereHas('activeProducts')
            ->with([
                'activeProducts' => function ($query) {
                    $query->inStock()
                          ->with(['primaryImage'])
                          ->select(['id', 'category_id', 'name', 'slug', 'price', 'stock', 'is_made_to_order', 'preparation_days'])
                          ->orderByDesc('created_at')
                          ->limit(4);
                },
            ])
            ->get();

        app(\App\Services\Pricing\PricingService::class)->attachMany($categories->flatMap->activeProducts);

        return response()->json(['success' => true, 'data' => $categories]);
    }

    /**
     * GET /api/categories/{slug}
     */
    public function show($slug)
    {
        $category = Category::where('slug', $slug)->active()->firstOrFail();
        return response()->json(['success' => true, 'data' => $category]);
    }

    /**
     * GET /api/categories/{slug}/products
     *
     * Query params:
     *   subcategory_slug  — filter by subcategory slug (sent by frontend as ?sub=xxx)
     *   subcategory_id    — filter by subcategory id (alternative)
     *   sort              — created_at | price | views
     *   order             — asc | desc
     *   price_min / price_max
     *   in_stock          — 1 = only in stock
     *   search
     *   per_page
     */
    public function products(Request $request, $slug)
    {
        $category = Category::where('slug', $slug)->active()->firstOrFail();

        $query = $category->products()
            ->with(['seller:id,name', 'primaryImage'])
            ->where('is_approved', true)
            ->where('is_active', true);

        // ─── Subcategory filter ───────────────────────────────────────────
        // The frontend sends ?subcategory_slug=t-shirt
        // We resolve it to an ID first (more reliable than whereHas on a nullable FK)

        $subSlug = $request->query('subcategory_slug');
        $subId   = $request->query('subcategory_id');

        if ($subSlug) {
            // Resolve slug → id
            $subcategory = Subcategory::where('slug', $subSlug)
                ->where('category_id', $category->id)
                ->first();

            if ($subcategory) {
                // Filter by the actual FK column — no join needed, most reliable
                $query->where('subcategory_id', $subcategory->id);
            } else {
                // Slug sent but not found in DB → return empty result
                return response()->json([
                    'success'  => true,
                    'category' => $category,
                    'data'     => [
                        'data'         => [],
                        'current_page' => 1,
                        'last_page'    => 1,
                        'total'        => 0,
                        'from'         => null,
                        'to'           => null,
                    ],
                ]);
            }
        } elseif ($subId) {
            $query->where('subcategory_id', (int) $subId);
        }

        // ─── Gender (?gender=women|men → that gender + unisex) ─────────────
        $query->forGender($request->query('gender'));

        // ─── Text search ──────────────────────────────────────────────────
        if ($search = $request->query('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('short_description', 'like', "%{$search}%");
            });
        }

        // ─── Price range ──────────────────────────────────────────────────
        // On the price paid (after promotion)
        if ($min = $request->query('price_min')) $query->whereFinalPrice('>=', (float) $min);
        if ($max = $request->query('price_max')) $query->whereFinalPrice('<=', (float) $max);

        // ─── In stock ─────────────────────────────────────────────────────
        if (filter_var($request->query('in_stock'), FILTER_VALIDATE_BOOLEAN)) {
            $query->inStock();   // made to order counts as in stock
        }

        // ─── Attribute filters ─────────────────────────────────────────────
        // Frontend sends: attrs[color]=1,3&attrs[size]=5
        // Values stored in product_attribute_values.value as:
        //   select/color   → "5"          (single option ID as string)
        //   multiselect    → "[3,7,12]"   (JSON array of option IDs)
        //   boolean        → "1" or "0"
        // Logic: OR within an attribute, AND across attributes.
        if ($attrs = $request->query('attrs')) {
            foreach ($attrs as $attrSlug => $optionIds) {
                if (empty($optionIds)) continue;

                // Parse IDs sent from frontend
                $ids = is_array($optionIds)
                    ? array_map('intval', $optionIds)
                    : array_filter(array_map('intval', explode(',', (string) $optionIds)));

                if (empty($ids)) continue;

                $query->whereHas('attributeValues', function ($q) use ($attrSlug, $ids) {
                    // Match the right attribute by slug
                    $q->whereHas('attribute', fn($a) => $a->where('slug', $attrSlug));

                    // Match value — OR group across all selected option IDs.
                    // select/color:    value = "5"         → exact string match
                    // multiselect:     value = "[3,7,12]"  → JSON array contains the ID
                    $q->where(function ($vq) use ($ids) {
                        foreach ($ids as $optId) {
                            $idStr  = (string) $optId;
                            $idJson = (string) $optId;   // JSON_CONTAINS needle must be valid JSON

                            // select / color: stored as plain string e.g. "5"
                            $vq->orWhere('value', $idStr);

                            // multiselect: stored as JSON array e.g. "[3,7]"
                            // JSON_CONTAINS(json_doc, candidate) — both args must be valid JSON
                            $vq->orWhereRaw('JSON_VALID(`value`) = 1 AND JSON_CONTAINS(`value`, ?)', [$idJson]);
                        }
                    });
                });
            }
        }

        // ─── Sorting ──────────────────────────────────────────────────────
        $sort  = $request->query('sort',  'created_at');
        $order = in_array($request->query('order'), ['asc', 'desc'])
            ? $request->query('order')
            : 'desc';

        match ($sort) {
            'price'  => $query->orderByFinalPrice($order),
            'views'  => $query->orderByDesc('views'),
            default  => $query->orderByDesc('created_at'),
        };

        $perPage  = min((int) $request->query('per_page', 20), 60);
        $products = $query->paginate($perPage);

        // Append primary image URL + promotion pricing
        $pricing = app(\App\Services\Pricing\PricingService::class)->priceMany($products->getCollection());
        $products->getCollection()->transform(function ($product) use ($pricing) {
            $product->primary_image_url = $product->primaryImage
                ? Storage::url($product->primaryImage->image_path)
                : null;
            return app(\App\Services\Pricing\PricingService::class)->attach($product, $pricing[$product->id]);
        });

        return response()->json([
            'success'  => true,
            'category' => $category,
            'data'     => $products,
        ]);
    }

    // ── Admin endpoints ────────────────────────────────────────────────────

    public function adminIndex()
    {
        $categories = Category::withCount(['products'])->ordered()->get();
        return response()->json(['success' => true, 'data' => $categories]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'        => 'required|string|max:255|unique:categories,name',
            'name_ar'     => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'icon'        => 'nullable|string|max:100',
            'image'       => 'nullable|string|max:500',
            'is_active'   => 'sometimes|boolean',
            'order'       => 'sometimes|integer',
        ]);
        $category = Category::create($validated);
        return response()->json(['success' => true, 'message' => 'Category created.', 'data' => $category], 201);
    }

    public function update(Request $request, $category)
    {
        $category  = Category::findOrFail($category);
        $validated = $request->validate([
            'name'        => 'sometimes|string|max:255|unique:categories,name,' . $category->id,
            'name_ar'     => 'nullable|string|max:255',
            'description' => 'nullable|string',
            'icon'        => 'nullable|string|max:100',
            'image'       => 'nullable|string|max:500',
            'is_active'   => 'sometimes|boolean',
            'order'       => 'sometimes|integer',
        ]);
        $category->update($validated);
        return response()->json(['success' => true, 'message' => 'Category updated.', 'data' => $category]);
    }

    public function destroy($category)
    {
        Category::findOrFail($category)->delete();
        return response()->json(['success' => true, 'message' => 'Category deleted.']);
    }
}