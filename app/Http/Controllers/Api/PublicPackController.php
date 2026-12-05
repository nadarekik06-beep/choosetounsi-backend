<?php

namespace App\Http\Controllers\Api;

use App\Support\SizeOrder;
use App\Http\Controllers\Controller;
use App\Models\Pack;
use Illuminate\Http\Request;

class PublicPackController extends Controller
{
    /**
     * GET /api/packs
     * Public listing — no auth required.
     */
    public function index(Request $request)
    {
        $perPage = min((int) $request->input('per_page', 12), 48);
        $sort    = $request->input('sort', 'created_at');

        $packs = Pack::where('is_active', true)
            ->where('is_approved', true)
            ->when($request->filled('seller_id'), fn ($q) => $q->where('seller_id', $request->query('seller_id')))
            ->with([
                'seller:id,name',
                'items' => fn($q) => $q->orderBy('order')->with([
                    'product:id,name,slug,price,seller_id,parcel_size,is_made_to_order,preparation_days',
                    'product.primaryImage',
                ]),
            ])
            // (sorting on the seller's pack price = sorting on the displayed one for same-size packs)
            ->when($sort === 'savings_desc', fn($q) =>
                $q->orderByRaw('(original_price - pack_price) DESC')
            )
            ->when($sort === 'price_asc',  fn($q) => $q->orderBy('pack_price'))
            ->when($sort === 'price_desc', fn($q) => $q->orderByDesc('pack_price'))
            ->when($sort === 'created_at' || !in_array($sort, ['savings_desc','price_asc','price_desc']),
                fn($q) => $q->orderByDesc('created_at')
            )
            ->paginate($perPage);

        $packs->getCollection()->transform(fn($pack) => $this->formatPackCard($pack));

        return response()->json(['success' => true, 'data' => $packs]);
    }

    /**
     * GET /api/packs/{slug}
     * Public detail — no auth required.
     */
    public function show(Request $request, string $slug)
    {
        $pack = Pack::where('slug', $slug)
            ->where('is_active', true)
            ->where('is_approved', true)
            ->with([
                'seller:id,name',
                'items' => fn($q) => $q->orderBy('order')->with([
                    'product:id,name,slug,price,stock,seller_id,parcel_size,is_made_to_order,preparation_days',
                    'product.primaryImage',
                    'product.variants' => fn($q) => $q
                        ->where('is_active', true)
                        ->with(['attributeOptions.attribute:id,slug,name,name_fr,name_ar,type']),
                ]),
            ])
            ->first();

        if (!$pack) {
            return response()->json(['success' => false, 'message' => __('messages.not_found.pack')], 404);
        }

        // Increment views
        $pack->increment('views');

        return response()->json(['success' => true, 'data' => $this->formatPackDetail($pack)]);
    }

    // ── Private helpers ────────────────────────────────────────────────────

    /**
     * Minimal format for the listing cards (no variant details).
     */
    private function formatPackCard(Pack $pack): array
    {
        return [
            'id'                => $pack->id,
            'name'              => $pack->name,
            'slug'              => $pack->slug,
            'short_description' => $pack->short_description,
            'image_url'         => $pack->image_url,   // accessor on Pack model
            // pack_price / original_price / savings / discount_percent as the client sees them
            ...app(\App\Services\Pricing\PricingService::class)->packClient($pack),
            'items_count'       => $pack->items->count(),
            'is_made_to_order'  => $pack->is_made_to_order,
            'preparation_days'  => $pack->preparation_days,
            'seller'            => $pack->seller ? [
                'id'   => $pack->seller->id,
                'name' => $pack->seller->name,
            ] : null,
            'items' => $pack->items->map(fn($item) => [
                'id'       => $item->id,
                'quantity' => $item->quantity,
                'product'  => $item->product ? [
                    'name'              => $item->product->name,
                    'is_made_to_order'  => $item->product->isMadeToOrder(),
                    'preparation_days'  => $item->product->isMadeToOrder() ? $item->product->preparation_days : null,
                    'primary_image_url' => $item->product->primary_image_url,
                ] : null,
            ])->values(),
        ];
    }

    /**
     * Full format for the detail page (with variant data for selection).
     */
    private function formatPackDetail(Pack $pack): array
    {
        $data = [
            'id'                => $pack->id,
            'name'              => $pack->name,
            'slug'              => $pack->slug,
            'description'       => $pack->description,
            'short_description' => $pack->short_description,
            'image_url'         => $pack->image_url,
            // pack_price / original_price / savings / discount_percent as the client sees them:
            // a pack is one unit, its price includes one delivery (free for the client)
            ...app(\App\Services\Pricing\PricingService::class)->packClient($pack),
            'is_active'         => $pack->is_active,
            'items_count'       => $pack->items->count(),
            'is_made_to_order'  => $pack->is_made_to_order,
            'preparation_days'  => $pack->preparation_days,
            'seller'            => $pack->seller ? [
                'id'   => $pack->seller->id,
                'name' => $pack->seller->name,
            ] : null,
        ];

        $pricing = app(\App\Services\Pricing\PricingService::class);

        $data['items'] = $pack->items->map(function ($item) use ($pricing) {
            $allVariants = $item->product?->variants ?? collect();
            $allowedIds  = $item->allowed_variant_ids; // cast to array on model

            $availableVariants = SizeOrder::variants($allVariants
                ->when(!empty($allowedIds), fn($c) => $c->whereIn('id', $allowedIds)))
                ->map(fn($v) => [
                    'id'             => $v->id,
                    'label'          => $v->label,
                    // Made to order: the buyer is never limited by the stored stock
                    'stock'          => $item->product->orderableUnits($v),
                    // The variant's own price as displayed (never the seller's base price)
                    'price_override' => $v->price_override !== null ? $pricing->display($v->price_override, $item->product) : null,
                    'option_map'     => $v->option_map,
                ])
                ->values();

            return [
                'id'                  => $item->id,
                'product_id'          => $item->product_id,
                'quantity'            => $item->quantity,
                'allowed_variant_ids' => $item->allowed_variant_ids,
                'available_variants'  => $availableVariants,
                'product'             => $item->product ? [
                    'id'                => $item->product->id,
                    'name'              => $item->product->name,
                    'slug'              => $item->product->slug,
                    // Its price when bought alone, as displayed on its own page
                    'price'             => $pricing->display($item->product->price, $item->product),
                    'primary_image_url' => $item->product->primary_image_url,
                    'has_variants'      => $allVariants->isNotEmpty(),
                    'is_made_to_order'  => $item->product->isMadeToOrder(),
                    'preparation_days'  => $item->product->isMadeToOrder() ? $item->product->preparation_days : null,
                ] : null,
            ];
        })->values();

        return $data;
    }
}