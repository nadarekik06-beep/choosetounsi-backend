<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\Concerns\HasTranslations;

class Product extends Model
{
    use HasFactory, SoftDeletes, HasTranslations;

    // Served in the storefront language from `translations` (filled by ProductTranslator).
    protected $translatable     = ['name', 'description', 'short_description'];
    protected $translatableBase = ['name'];

    protected $hidden = ['translations', 'translations_hash', 'admin_note', 'occasionRows'];

    protected $fillable = [
        'seller_id', 'category_id', 'subcategory_id',
        'name', 'slug', 'description', 'short_description',
        'price', 'delivery_fee', 'parcel_size', 'parcel_size_confirmed_at', 'is_made_to_order', 'preparation_days', 'stock', 'low_stock_threshold', 'sku',
        'is_approved', 'is_active', 'is_platform_product', 'featured', 'views',
        'is_pack', 'pack_quantity', 'pack_contents', 'rejection_reason', 'deleted_by_seller',
        'changes_requested_at',
        'admin_note', 'admin_edited_at', 'admin_edited_by',
    ];

    protected $casts = [
        'is_approved'         => 'boolean',
        'is_active'           => 'boolean',
        'featured'            => 'boolean',
        'is_platform_product' => 'boolean',
        'price'               => 'decimal:3',
        'delivery_fee'        => 'decimal:3',   // legacy (seller-offered free delivery): no longer read
        'parcel_size_confirmed_at' => 'datetime',
        'is_made_to_order'    => 'boolean',
        'preparation_days'    => 'integer',
        'is_pack'             => 'boolean',
        'pack_quantity'       => 'integer',
        'low_stock_threshold' => 'integer',
        'deleted_by_seller'   => 'boolean',
        'changes_requested_at' => 'datetime',
        'admin_edited_at'     => 'datetime',
        'translations'        => 'array',
        'translated_at'       => 'datetime',
    ];

    // Occasions live in product_occasions (see App\Support\Occasions); exposed as `occasions`.
    protected $with   = ['occasionRows'];

    // Delivery is free everywhere and included in the displayed price
    // (App\Services\Pricing\PricingService): no per-product delivery field is exposed.
    protected $appends = ['primary_image_url', 'occasions'];

    // ── Boot ──────────────────────────────────────────────────────────────────

    protected static function boot()
    {
        parent::boot();

        static::creating(function ($product) {
            if (empty($product->slug)) {
                $product->slug = Str::slug($product->getAttributes()['name'] ?? '');
            }
        });

        // A suspended seller's product never goes live (admin approval, admin-created product…)
        static::saving(function ($product) {
            if ($product->is_active && ($product->isDirty('is_active') || !$product->exists)
                && \App\Services\Sellers\SuspendedSellerProducts::sellerIsSuspended($product->seller_id)) {
                $product->is_active     = false;
                $product->hidden_reason = \App\Services\Sellers\SuspendedSellerProducts::REASON;
            }
        });

        // Every product has at least one occasion; callers that know better sync over it
        static::created(function ($product) {
            if (!$product->occasionRows()->exists()) $product->syncOccasions([\App\Support\Occasions::DEFAULT]);
        });

        static::deleting(function ($product) {
            \App\Models\OrderItem::whereIn(
                'variant_id',
                $product->variants()->pluck('id')
            )->update(['variant_id' => null]);
        });

        // Translate name / descriptions with Groq once the product is live or its text changed.
        // Runs after the response is sent; the storefront only ever reads the cached result.
        // Price timeline (seller rule: a live price is lowered through a discount)
        static::saved(function ($product) {
            if ($product->wasRecentlyCreated || $product->wasChanged('price')) {
                \App\Services\PriceHistory::productPriceChanged($product, $product->wasRecentlyCreated);
            }
            // Display caches holding prices are rebuilt with the new price
            if ($product->wasChanged('price')) {
                \App\Support\PricingCache::bump();
            }
        });

        static::saved(function ($product) {
            if (\App\Services\ProductTranslator::needsTranslation($product)) {
                $id = $product->id;
                dispatch(fn () => app(\App\Services\ProductTranslator::class)->translateById($id))->afterResponse();
            }
        });
    }

    /** Product texts are only translated on the storefront (seller/admin screens edit them). */
    protected function localizationActive(): bool
    {
        return \App\Support\Localization::active();
    }

    /** Products are written in any language, so every locale (English too) reads `translations`. */
    protected function translateAttribute(string $key, $value)
    {
        $translations = $this->getAttributeFromArray('translations');
        if (!$translations) {
            return $value;
        }
        $translations = is_array($translations) ? $translations : json_decode($translations, true);

        return ($translations[\App\Support\Localization::locale()][$key] ?? null) ?: $value;
    }

    // ── Relationships ──────────────────────────────────────────────────────────

    public function seller()         { return $this->belongsTo(User::class, 'seller_id'); }
    public function category()       { return $this->belongsTo(Category::class); }
    public function subcategory()    { return $this->belongsTo(Subcategory::class); }
    public function occasionRows()   { return $this->hasMany(ProductOccasion::class); }

    /** Occasion values, in canonical order. */
    public function getOccasionsAttribute(): array
    {
        $values = $this->occasionRows->pluck('occasion')->all();
        return array_values(array_intersect(\App\Support\Occasions::keys(), $values)) ?: [\App\Support\Occasions::DEFAULT];
    }

    /** Replace this product's occasions (normalized: known values, all_season exclusive). */
    public function syncOccasions(array $values): void
    {
        $values = \App\Support\Occasions::normalize($values);
        DB::transaction(function () use ($values) {
            ProductOccasion::where('product_id', $this->id)->delete();
            ProductOccasion::insert(array_map(fn($o) => ['product_id' => $this->id, 'occasion' => $o], $values));
        });
        $this->unsetRelation('occasionRows');
    }

    public function images()         { return $this->hasMany(ProductImage::class)->orderBy('order'); }
    public function primaryImage()   { return $this->hasOne(ProductImage::class)->where('is_primary', true); }
    public function orderItems()     { return $this->hasMany(OrderItem::class); }
    public function attributeValues(){ return $this->hasMany(ProductAttributeValue::class); }

    public function attributes()
    {
        return $this->attributeValues()->with(['attribute.options']);
    }

    public function variants()
    {
        return $this->hasMany(ProductVariant::class)
            ->with(['attributeOptions.attribute:id,slug,name,name_fr,name_ar,type']);
    }

    public function activeVariants()
    {
        return $this->hasMany(ProductVariant::class)
            ->where('is_active', true)
            ->with(['attributeOptions.attribute:id,slug,name,name_fr,name_ar,type']);
    }

    public function sponsorships()
    {
        return $this->hasMany(\App\Models\Sponsorship::class);
    }

    public function coupons()
    {
        return $this->belongsToMany(Coupon::class, 'coupon_products');
    }

    public function promotions()
    {
        return $this->belongsToMany(Promotion::class, 'promotion_products');
    }

    public function moderationLogs()
    {
        return $this->hasMany(ProductModerationLog::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function editLogs()
    {
        return $this->hasMany(ProductEditLog::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    public function reviews()
    {
        return $this->hasMany(\App\Models\Review::class);
    }

    public function activeSponsorship()
    {
        return $this->hasOne(\App\Models\Sponsorship::class)
                    ->where('status', 'active')
                    ->orderByDesc('boost_score');
    }

    // ── Scopes ─────────────────────────────────────────────────────────────────

    public function scopeApproved($query)      { return $query->where('is_approved', true); }
    public function scopePending($query)        { return $query->where('is_approved', false); }
    public function scopeActive($query)         { return $query->where('is_active', true); }

    /** Admin moderation queue: never reviewed (or sent back to review), not rejected, not deleted by the seller. */
    public function scopeAwaitingReview($query)
    {
        return $query->where('is_approved', false)
            ->whereNull('rejection_reason')
            ->whereNull('changes_requested_at')
            ->where(fn($q) => $q->where('deleted_by_seller', false)
                                ->orWhereNull('deleted_by_seller'));
    }
    public function scopeAvailable($query)      { return $query->where('is_approved', true)->where('is_active', true); }
    public function scopeFeatured($query)       { return $query->where('featured', true); }
    /** Sellable as far as stock goes: units on the shelf, or made to order. */
    public function scopeInStock($query)
    {
        return $query->where(fn ($q) => $q->where($q->qualifyColumn('stock'), '>', 0)
            ->orWhere($q->qualifyColumn('is_made_to_order'), true));
    }
    // ?gender=women|men: that gender plus unisex (rule lives in GenderResolver); anything else is ignored
    public function scopeForGender($query, ?string $gender)
    {
        $resolver = app(\App\Services\Gender\GenderResolver::class);
        if (!$resolver->isBrowsable($gender)) return $query;
        return $query->whereIn($query->getModel()->getTable() . '.gender', $resolver->matchingValues($gender));
    }

    /**
     * Filter on the price the customer sees and pays (after promotion, delivery
     * included), in SQL so pagination stays exact. Storefront listings only.
     */
    public function scopeWhereFinalPrice($query, string $operator, float $value)
    {
        abort_unless(in_array($operator, ['>=', '<=', '>', '<', '='], true), 500);
        [$sql, $bindings] = app(\App\Services\Pricing\PricingService::class)->displayPriceSql($this->getTable());
        return $query->whereRaw("({$sql}) {$operator} ?", [...$bindings, $value]);
    }

    /** Sort on the price the customer sees and pays (after promotion, delivery included). */
    public function scopeOrderByFinalPrice($query, string $direction = 'asc')
    {
        $direction = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
        [$sql, $bindings] = app(\App\Services\Pricing\PricingService::class)->displayPriceSql($this->getTable());
        return $query->orderByRaw("({$sql}) {$direction}", $bindings);
    }
    public function scopePlatform($query)       { return $query->where('is_platform_product', true); }
    public function scopeSeller($query)         { return $query->where('is_platform_product', false); }
    public function scopeAvailableBrand($query)
    {
        $query->where('is_platform_product', true)->where('is_active', true);
        // WearTounsi switched off by the admin: the brand shows nowhere on the storefront
        return \App\Support\SiteFeatures::enabled('wear_tounsi') ? $query : $query->whereRaw('1 = 0');
    }

    /** Products tagged with any of $occasions; optionally all_season products too. */
    public function scopeWithOccasions($query, array $occasions, bool $includeAllSeason = false)
    {
        $occasions = array_values(array_intersect(\App\Support\Occasions::keys(), $occasions));
        if ($includeAllSeason) $occasions[] = \App\Support\Occasions::DEFAULT;
        if (!$occasions) return $query;
        return $query->whereIn($this->qualifyColumn('id'), fn($q) => $q
            ->select('product_id')->from('product_occasions')->whereIn('occasion', array_unique($occasions)));
    }

    public function scopeHasAttribute($query, string $attrSlug, array $values)
    {
        $attribute = DB::table('attributes')
            ->where('slug', $attrSlug)->select('id')->first();

        if (!$attribute) return $query->whereRaw('1 = 0');

        $isVariant = DB::table('subcategory_attributes')
            ->where('attribute_id', $attribute->id)->where('is_variant', true)->exists();

        $optionIds = array_values(array_map('intval', $values));

        if ($isVariant) {
            return $query->whereExists(function ($sub) use ($optionIds) {
                $sub->select(DB::raw(1))
                    ->from('product_variants')
                    ->join('variant_attribute_values', 'variant_attribute_values.variant_id', '=', 'product_variants.id')
                    ->whereColumn('product_variants.product_id', 'products.id')
                    ->where('product_variants.is_active', true)
                    ->whereIn('variant_attribute_values.attribute_option_id', $optionIds);
            });
        }

        return $query->whereExists(function ($sub) use ($attribute, $optionIds) {
            $sub->select(DB::raw(1))
                ->from('product_attribute_values')
                ->whereColumn('product_attribute_values.product_id', 'products.id')
                ->where('product_attribute_values.attribute_id', $attribute->id)
                ->where(function ($orQ) use ($optionIds) {
                    foreach ($optionIds as $id) {
                        $orQ->orWhere('product_attribute_values.value', 'like', '%"' . $id . '"%')
                            ->orWhere('product_attribute_values.value', (string) $id);
                    }
                });
        });
    }

    // ── Delivery ────────────────────────────────────────────────────────────────

    /**
     * Delivery is free for every client and included in the displayed price:
     * display price = price + the admin client fee of parcel_size, read live
     * (App\Services\Pricing\PricingService). Seller-offered free delivery
     * (delivery_fee = 0) no longer exists; the column is kept, unread.
     */
    public function isFreeDelivery(): bool
    {
        return false;
    }

    /** The seller or an admin chose the parcel size (older products silently got S). */
    public function parcelSizeConfirmed(): bool
    {
        return $this->parcel_size_confirmed_at !== null;
    }

    public function getHasVariantsAttribute(): bool
    {
        if ($this->relationLoaded('variants')) {
            return $this->variants->isNotEmpty();
        }
        return $this->variants()->exists();
    }

    public function getVariantStockAttribute(): int
    {
        if ($this->relationLoaded('variants')) {
            return (int) $this->variants->sum('stock');
        }
        return (int) $this->variants()->sum('stock');
    }

    /** Cover, else first gallery image, else first color image (same order as ProductImages::coverOf). */
    public function getPrimaryImageUrlAttribute(): ?string
    {
        if ($this->relationLoaded('images')) {
            $cover = \App\Services\ProductImages::pickCover($this->images);
        } else {
            // primaryImage as before; the fallback query doesn't attach a relation (keeps API payloads unchanged)
            $cover = $this->primaryImage ?? ($this->exists
                ? $this->images()->reorder()
                    ->orderByRaw('(color_option_id IS NOT NULL OR variant_id IS NOT NULL)')->orderBy('order')->orderBy('id')->first()
                : null);
        }
        return $cover ? Storage::url($cover->image_path) : null;
    }

    // ── Other Helpers ──────────────────────────────────────────────────────────

    /**
     * Admin moderation status, derived from product fields.
     *
     * deleted_by_seller → soft-deleted by the seller
     * changes_requested → not approved + changes_requested_at set (waiting on seller)
     * rejected          → not approved + rejection_reason set
     * pending           → not approved, never reviewed (or resubmitted)
     * disabled          → approved + not active
     * approved          → approved + active
     */
    public function moderationStatus(): string
    {
        if ($this->deleted_by_seller) return 'deleted_by_seller';
        if (!$this->is_approved) {
            if ($this->rejection_reason) return 'rejected';
            if ($this->changes_requested_at) return 'changes_requested';
            return 'pending';
        }
        if (!$this->is_active) return 'disabled';
        return 'approved';
    }

    // ── Stock rules (the only place that knows "made to order ignores stock") ──

    public function isMadeToOrder(): bool
    {
        return (bool) $this->is_made_to_order;
    }

    /** Units one cart line may hold: the stock, or the per-line maximum when made to order. */
    public function orderableUnits(?ProductVariant $variant = null): int
    {
        return $this->isMadeToOrder()
            ? \App\Support\MadeToOrder::MAX_PER_LINE
            : (int) ($variant ? $variant->stock : $this->stock);
    }

    /** The stock side only: can $quantity units be sold? */
    public function canSupply(int $quantity, ?ProductVariant $variant = null): bool
    {
        return $this->isMadeToOrder() || (int) ($variant ? $variant->stock : $this->stock) >= $quantity;
    }

    /** Live (approved, active, variant active) and stock allows it. */
    public function isPurchasable(int $quantity = 1, ?ProductVariant $variant = null): bool
    {
        return $this->is_approved && $this->is_active
            && (!$variant || $variant->is_active)
            && $this->canSupply($quantity, $variant);
    }

    public function isAvailable(): bool
    {
        return $this->isPurchasable();
    }

    public function syncActiveStatusFromVariants(): void
    {
        $totalVariants = $this->variants()->count();
        if ($totalVariants === 0) return;
        $shouldBeActive = $this->variants()->where('is_active', true)->count() > 0;
        // Hidden on purpose (plan limit, suspended seller): a variant edit never brings it back
        if ($shouldBeActive && $this->hidden_reason) return;
        if ($this->is_active !== $shouldBeActive) {
            $this->is_active = $shouldBeActive;
            $this->saveQuietly();
        }
    }

    public function getPrimaryImageUrl(): ?string
    {
        return $this->primary_image_url;
    }

    public function incrementViews(): void { $this->increment('views'); }

    public function getFormattedPriceAttribute(): string
    {
        return number_format($this->price, 3) . ' TND';
    }

    public function isOutOfStock(): bool { return !$this->isMadeToOrder() && $this->stock <= 0; }
    public function isLowStock(): bool   { return !$this->isMadeToOrder() && $this->stock > 0 && $this->stock < 10; }

    public function syncAttributeValues(array $data): void
    {
        $attrMap = Attribute::whereIn('slug', array_keys($data))->pluck('id', 'slug');
        foreach ($data as $slug => $value) {
            if (!isset($attrMap[$slug]) || $value === null || $value === '') continue;
            ProductAttributeValue::updateOrCreate(
                ['product_id' => $this->id, 'attribute_id' => $attrMap[$slug]],
                ['value' => $value]
            );
        }
    }

    public function getAttributeValuesForForm(): array
    {
        return $this->attributeValues()
            ->with('attribute')->get()
            ->mapWithKeys(function ($pav) {
                $attr  = $pav->attribute;
                $value = $attr->decodeValue($pav->value);
                return [$attr->slug => $value];
            })->toArray();
    }

    public function syncVariants(array $variantsData): void
    {
        $incomingIds = collect($variantsData)->pluck('id')->filter()->values()->toArray();
        if (!empty($incomingIds)) {
            $this->variants()->whereNotIn('id', $incomingIds)->delete();
        } else {
            $this->variants()->delete();
        }
        foreach ($variantsData as $vData) {
            $variant = isset($vData['id']) && $vData['id']
                ? ProductVariant::find($vData['id'])
                : new ProductVariant(['product_id' => $this->id]);
            if (!$variant) continue;
            $variant->fill([
                'product_id'     => $this->id,
                'sku'            => $vData['sku'] ?? null,
                'price_override' => isset($vData['price_override']) && $vData['price_override'] !== ''
                    ? (float) $vData['price_override'] : null,
                'stock'     => (int) ($vData['stock'] ?? 0),
                'is_active' => (bool) ($vData['is_active'] ?? true),
            ])->save();
            if (isset($vData['option_ids']) && is_array($vData['option_ids'])) {
                $optionIds = array_filter($vData['option_ids'], fn($id) => $id > 0);
                $variant->attributeOptions()->sync($optionIds);
            }
        }
    }
}