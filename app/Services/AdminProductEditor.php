<?php

namespace App\Services;

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Cart;
use App\Models\Product;
use App\Models\ProductAttributeValue;
use App\Models\ProductEditLog;
use App\Models\ProductImage;
use App\Models\ProductModerationLog;
use App\Models\ProductVariant;
use App\Models\Subcategory;
use App\Models\User;
use App\Notifications\ProductReviewedNotification;
use App\Notifications\ProductAddedByAdminNotification;
use App\Support\Multicolor;
use App\Support\Occasions;
use App\Support\ProductListingRules;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Admin product editor: reads a product as one editable document and saves the
 * whole document back atomically (fields, attributes, variants, every image set).
 *
 * Images come in three scopes, exactly as the storefront reads them
 * (Api\ProductController::show):
 *   gallery      — no variant_id, no color_option_id
 *   color group  — color_option_id rows; one logical image (= one file path) may
 *                  have a row per color of its group
 *   variant      — variant_id rows
 * A logical image is addressed by the lowest row id among the rows sharing its path.
 */
class AdminProductEditor
{
    public const GALLERY_MAX          = 8;   // same cap as the seller form
    public const SET_MAX              = 5;   // per color group / per variant
    public const MAX_COLORS_PER_GROUP = 5;

    // ── Read ─────────────────────────────────────────────────────────────────

    public function payload(Product $product): array
    {
        $product->load([
            'seller:id,name,email',
            'category:id,name,slug',
            'subcategory:id,name,slug,category_id',
            'images',
            'attributeValues.attribute',
            'variants.images',
            'editLogs.admin:id,name',
            'moderationLogs.admin:id,name',
        ]);

        $sets    = $this->imageSets($product);
        $orders  = DB::table('order_items')
            ->whereIn('variant_id', $product->variants->pluck('id'))
            ->select('variant_id')->distinct()->pluck('variant_id')->flip();
        $editor  = $product->admin_edited_by ? User::select('id', 'name')->find($product->admin_edited_by) : null;
        $creator = $product->created_by_admin_id ? User::select('id', 'name')->find($product->created_by_admin_id) : null;

        return [
            'product' => [
                'id'                => $product->id,
                'name'              => $product->getRawOriginal('name'),
                'slug'              => $product->slug,
                'sku'               => $product->sku,
                'description'       => $product->getRawOriginal('description'),
                'short_description' => $product->getRawOriginal('short_description'),
                'price'             => (string) $product->price,
                'stock'             => (int) $product->stock,
                'category_id'       => $product->category_id,
                'subcategory_id'    => $product->subcategory_id,
                'is_active'         => (bool) $product->is_active,
                'is_approved'       => (bool) $product->is_approved,
                'is_pack'           => (bool) $product->is_pack,
                'pack_quantity'     => $product->pack_quantity,
                'pack_contents'     => $product->pack_contents,
                'featured'          => (bool) $product->featured,
                'occasions'         => $product->occasions,
                'parcel_size'       => $product->parcel_size ?? \App\Support\ParcelSize::DEFAULT,
                'is_made_to_order'  => (bool) $product->is_made_to_order,
                'preparation_days'  => $product->preparation_days,
                // Browsing gender (Femme / Homme / unisex / kids); the admin value is gender_override
                'gender'            => $product->gender,
                'gender_override'   => $product->gender_override,
                'gender_source'     => $product->gender_source,
                // Older products silently got S: false until a seller or an admin chooses the size
                'parcel_size_confirmed' => $product->parcelSizeConfirmed(),
                // What the client sees: base price, plus the included delivery of the saved size (included mode)
                'display_price'     => app(\App\Services\Pricing\PricingService::class)->display($product->price, $product),
                'included_fees'     => array_map(fn ($m) => \App\Support\Millimes::toFloat($m), app(\App\Services\Pricing\PricingService::class)->fees()),
                ...(app(\App\Services\Pricing\PricingService::class)->isSeparate($product) ? ['delivery_fee_mode' => 'separate'] : []),
                'admin_note'        => $product->admin_note,
                'admin_edited_at'   => optional($product->admin_edited_at)->toISOString(),
                'admin_edited_by'   => $editor ? ['id' => $editor->id, 'name' => $editor->name] : null,
                'status'            => $product->moderationStatus(),
                'rejection_reason'  => $product->rejection_reason,
                'seller'            => $product->seller ? $product->seller->only(['id', 'name', 'email']) : null,
                'category'          => $product->category ? $product->category->only(['id', 'name', 'slug']) : null,
                'subcategory'       => $product->subcategory ? $product->subcategory->only(['id', 'name', 'slug']) : null,
                'created_at'        => optional($product->created_at)->toISOString(),
                'updated_at'        => optional($product->updated_at)->toISOString(),
                'storefront_url'    => rtrim(config('app.frontend_url'), '/') . '/products/' . $product->slug,
                // Seller's Multicolore description, shown read-only next to its swatch
                'multicolor_label'  => Multicolor::labelFor($product),
                'created_by_admin'  => $creator ? ['id' => $creator->id, 'name' => $creator->name] : null,
            ],
            // Listing problems (missing subcategory, stock 0, …): shown on edit, never blocking
            'quality_warnings' => ProductListingRules::warnings($product),
            'attributes' => (object) $product->attributeValues
                ->filter(fn($v) => $v->attribute && $v->attribute->slug !== Multicolor::LABEL_ATTRIBUTE)
                ->mapWithKeys(fn($v) => [$v->attribute->slug => $v->attribute->decodeValue($v->value)])
                ->all(),
            'variants' => $product->variants->map(fn(ProductVariant $v) => [
                'id'             => $v->id,
                'option_ids'     => $v->attributeOptions->pluck('id')->values(),
                'label'          => $v->label,
                'stock'          => (int) $v->stock,
                'price_override' => $v->price_override !== null ? (string) $v->price_override : '',
                'sku'            => $v->sku ?? '',
                'is_active'      => (bool) $v->is_active,
                'has_orders'     => isset($orders[$v->id]),
            ])->values(),
            'images' => $sets,
            'history' => $product->editLogs->take(50)->map(fn($l) => [
                'id'         => $l->id,
                'admin'      => $l->admin ? $l->admin->only(['id', 'name']) : null,
                'summary'    => $l->summary,
                'changes'    => $l->changes,
                'created_at' => optional($l->created_at)->toISOString(),
            ])->values(),
            'moderation' => $product->moderationLogs->take(20)->map(fn($l) => [
                'id'          => $l->id,
                'action'      => $l->action,
                'admin'       => $l->admin ? $l->admin->only(['id', 'name']) : null,
                'reasons'     => $l->reason_labels,
                'note'        => $l->note,
                'created_at'  => optional($l->created_at)->toISOString(),
            ])->values(),
            'limits' => [
                'gallery_max'          => self::GALLERY_MAX,
                'set_max'              => self::SET_MAX,
                'max_colors_per_group' => self::MAX_COLORS_PER_GROUP,
                'max_file_kb'          => 5120,
            ],
            'occasions' => [
                'values'         => Occasions::VALUES,
                'category_slugs' => Occasions::CATEGORY_SLUGS,
            ],
        ];
    }

    /** Empty editor document for the admin "Add product" page (same shape as payload()). */
    public function blank(User $seller): array
    {
        $shop = optional($seller->sellerApplication)->business_name;

        return [
            'product' => [
                'id' => null, 'name' => '', 'slug' => '', 'sku' => null, 'description' => null, 'short_description' => null,
                // No defaults: the admin enters the real price and quantity
                'price' => null, 'stock' => null, 'category_id' => null, 'subcategory_id' => null,
                'is_active' => true, 'is_approved' => false, 'is_pack' => false, 'pack_quantity' => null, 'pack_contents' => null,
                'featured' => false, 'occasions' => [Occasions::DEFAULT], 'parcel_size' => \App\Support\ParcelSize::DEFAULT, 'is_made_to_order' => false, 'preparation_days' => null, 'parcel_size_confirmed' => false,
                'gender' => null, 'gender_override' => null, 'gender_source' => null,
                'admin_note' => null, 'admin_edited_at' => null, 'admin_edited_by' => null, 'status' => 'new',
                'rejection_reason' => null, 'created_at' => null, 'updated_at' => null, 'storefront_url' => null,
                'multicolor_label' => null, 'created_by_admin' => null,
                'seller'   => ['id' => $seller->id, 'name' => $seller->name, 'email' => $seller->email, 'shop_name' => $shop],
                'category' => null, 'subcategory' => null,
            ],
            'quality_warnings' => [],
            'attributes' => (object) [],
            'variants'   => [],
            'images'     => ['gallery' => [], 'color_groups' => []],
            'history'    => [],
            'moderation' => [],
            'limits' => [
                'gallery_max'          => self::GALLERY_MAX,
                'set_max'              => self::SET_MAX,
                'max_colors_per_group' => self::MAX_COLORS_PER_GROUP,
                'max_file_kb'          => 5120,
            ],
            'occasions' => [
                'values'         => Occasions::VALUES,
                'category_slugs' => Occasions::CATEGORY_SLUGS,
            ],
        ];
    }

    // ── Create on behalf of a seller ─────────────────────────────────────────

    /**
     * Admin "Add product": the same document as the editor, saved as a new product of
     * $seller. Same field / attribute / variant / image / slug code as an edit, plus the
     * creation rules every new product follows (ProductListingRules) and the seller's
     * plan limits. Commission is resolved from seller_id at order time, as for any product.
     *
     * $publish: live right away (approved), else saved as a draft waiting in the review queue.
     */
    public function create(User $seller, array $data, array $uploads, User $admin, bool $publish): Product
    {
        $product = new Product();
        $this->validate($product, $data, $uploads, true);

        $gate = app(PlanGate::class);
        foreach ([
            'seller'         => $gate->canAddProduct($seller->id),
            'images.gallery' => $gate->imagesWithinLimit($seller->id, ProductImages::countAfter($data['images'])),
        ] as $field => $deny) {
            if ($deny) throw ValidationException::withMessages([$field => [$deny->getData(true)['message'] ?? 'Plan limit reached.']]);
        }

        $stored = ProductImages::storeUploads($data['images'], $uploads);
        try {
            DB::transaction(function () use ($product, $seller, $admin, $data, $stored, $publish) {
                $product->forceFill([
                    'seller_id'           => $seller->id,
                    'created_by_admin_id' => $admin->id,
                    'is_approved'         => false,
                    'featured'            => false,
                    'views'               => 0,
                ]);
                $this->saveFields($product, $data);
                $this->saveAttributes($product, $data['attributes'] ?? []);
                $this->saveVariants($product, $data['variants'] ?? []);
                ProductImages::apply($product, $data['images'], $stored);

                $product->refresh();
                $variants = $product->variants()->get();
                if ($variants->isNotEmpty()) {
                    $product->stock = (int) $variants->sum('stock');
                    if (!$variants->contains('is_active', true)) $product->is_active = false;
                }
                $product->forceFill(['admin_edited_at' => now(), 'admin_edited_by' => $admin->id]);
                if ($publish) $product->is_approved = true;
                $product->save();

                $this->recordCreation($product, $seller, $admin, $publish, 'Created by admin on behalf of the seller');
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) Storage::disk('public')->delete($path);
            throw $e;
        }

        $this->notifyCreated($product->fresh(), $seller);

        return $product->fresh();
    }

    /** History tab entry + moderation log for a product an admin created. */
    private function recordCreation(Product $product, User $seller, User $admin, bool $publish, string $what, array $extra = []): void
    {
        $shop = optional($seller->sellerApplication)->business_name ?: $seller->name;

        ProductEditLog::create([
            'product_id' => $product->id,
            'admin_id'   => $admin->id,
            'summary'    => Str::limit("{$what} \"{$shop}\" · " . ($publish ? 'published' : 'saved as draft'), 497),
            'changes'    => ['created' => array_merge([
                'seller_id' => $seller->id,
                'seller'    => $shop,
                'status'    => $publish ? 'approved' : 'pending',
            ], $extra)],
        ]);

        ProductModerationLog::record($product, 'created_by_admin', [
            'admin_id'    => $admin->id,
            'from_status' => null,
            'to_status'   => 'pending',
            'note'        => "Created by admin for {$shop}",
        ]);
        if ($publish) {
            ProductModerationLog::record($product, 'approved', [
                'admin_id'    => $admin->id,
                'from_status' => 'pending',
                'to_status'   => 'approved',
                'note'        => 'Published by admin on creation',
            ]);
        }
    }

    private function notifyCreated(Product $product, User $seller): void
    {
        try {
            $seller->notify(new ProductAddedByAdminNotification(
                $product->id, (string) $product->getRawOriginal('name'), (bool) $product->is_approved
            ));
        } catch (\Throwable $e) {
            Log::warning('[AdminProductEditor] seller notification failed: ' . $e->getMessage());
        }
        if (method_exists(\App\Http\Controllers\Api\Seller\BlackPepperController::class, 'clearSellerCache')) {
            \App\Http\Controllers\Api\Seller\BlackPepperController::clearSellerCache($seller->id);
        }
    }

    // ── Split into separate products ─────────────────────────────────────────

    /**
     * "Split into separate products": one new product of the same seller per group of
     * gallery photos, copying the shared fields (category, subcategory, descriptions,
     * price, parcel size, delivery, occasions, info attributes). Variants are not copied.
     * With $move the photos leave the original product (its files stay: the new products use them).
     *
     * @param array<int, array{name: string, stock: int, price?: ?float, image_ids: int[]}> $groups
     * @return Product[]
     */
    public function split(Product $source, array $groups, bool $move, bool $publish, User $admin): array
    {
        $source->loadMissing(['seller.sellerApplication', 'images', 'attributeValues.attribute']);
        $seller = $source->seller;

        $stockRule = $source->isMadeToOrder() ? 'nullable|integer|min:0' : 'required|integer|min:1';

        $validator = validator(['groups' => $groups], [
            'groups'               => 'required|array|min:1|max:10',
            'groups.*.name'        => 'required|string|min:3|max:255',
            'groups.*.stock'       => "{$stockRule}|max:1000000",
            'groups.*.price'       => 'nullable|numeric|gt:0|max:9999999',
            'groups.*.image_ids'   => 'required|array|min:1|max:' . self::GALLERY_MAX,
            'groups.*.image_ids.*' => 'integer|distinct',
        ], [
            'groups.*.stock.min'        => 'Each new product needs at least 1 in stock.',
            'groups.*.image_ids.required' => 'Pick at least one photo for each new product.',
        ]);

        $pathOf = $source->images->keyBy('id')->map(fn($i) => $i->image_path);
        $validator->after(function ($v) use ($groups, $pathOf, $move, $source, $seller) {
            if ($v->errors()->isNotEmpty()) return;
            if (!$seller) { $v->errors()->add('groups', 'This product has no seller.'); return; }
            $used = [];
            foreach ($groups as $i => $g) {
                foreach ($g['image_ids'] as $id) {
                    if (!isset($pathOf[$id])) { $v->errors()->add("groups.$i.image_ids", 'A selected photo does not belong to this product.'); return; }
                    if (isset($used[$pathOf[$id]])) { $v->errors()->add("groups.$i.image_ids", 'A photo can only go to one new product.'); return; }
                    $used[$pathOf[$id]] = true;
                }
            }
            if ($move && $source->images->pluck('image_path')->unique()->diff(array_keys($used))->isEmpty()) {
                $v->errors()->add('groups', 'Keep at least one photo on the original product (or uncheck "Move the photos").');
            }
        });
        $validator->validate();

        $gate = app(PlanGate::class);
        $plan = $gate->planFor($seller->id);
        if ($plan->max_products !== null) {
            $count = Product::where('seller_id', $seller->id)->count();
            if ($count + count($groups) > $plan->max_products) {
                throw ValidationException::withMessages(['groups' => [
                    "The seller's plan ({$plan->name}) allows {$plan->max_products} products; they have {$count}.",
                ]]);
            }
        }

        $infoAttrs = $source->attributeValues->filter(fn($v) => $v->attribute && $v->attribute->slug !== Multicolor::LABEL_ATTRIBUTE);
        if ($source->subcategory_id) {
            $axisIds   = $this->variantAxes(Subcategory::find($source->subcategory_id))->pluck('id')->all();
            $infoAttrs = $infoAttrs->reject(fn($v) => in_array($v->attribute_id, $axisIds, true));
        }

        $created = [];
        DB::transaction(function () use ($source, $seller, $groups, $move, $publish, $admin, $pathOf, $infoAttrs, &$created) {
            foreach ($groups as $g) {
                $product = new Product();
                $product->forceFill([
                    'seller_id'           => $seller->id,
                    'created_by_admin_id' => $admin->id,
                    'category_id'         => $source->category_id,
                    'subcategory_id'      => $source->subcategory_id,
                    'name'                => trim($g['name']),
                    'slug'                => $this->uniqueSlug($g['name'], null),
                    'description'         => $source->getRawOriginal('description'),
                    'short_description'   => $source->getRawOriginal('short_description'),
                    'price'               => isset($g['price']) && $g['price'] !== '' && $g['price'] !== null ? round((float) $g['price'], 3) : $source->price,
                    'stock'               => (int) ($g['stock'] ?? 0),
                    'delivery_fee'        => $source->delivery_fee,
                    'parcel_size'         => $source->parcel_size ?? \App\Support\ParcelSize::DEFAULT,
                    'is_made_to_order'    => (bool) $source->is_made_to_order,
                    'preparation_days'    => $source->preparation_days,
                    'low_stock_threshold' => $source->low_stock_threshold,
                    'is_pack'             => (bool) $source->is_pack,
                    'pack_quantity'       => $source->pack_quantity,
                    'pack_contents'       => $source->pack_contents,
                    'is_active'           => true,
                    'is_approved'         => $publish,
                    'featured'            => false,
                    'views'               => 0,
                    'admin_edited_at'     => now(),
                    'admin_edited_by'     => $admin->id,
                ])->save();
                $product->syncOccasions($source->occasions);

                foreach ($infoAttrs as $av) {
                    ProductAttributeValue::create(['product_id' => $product->id, 'attribute_id' => $av->attribute_id, 'value' => $av->value]);
                }
                foreach (array_values($g['image_ids']) as $n => $id) {
                    ProductImage::create([
                        'product_id' => $product->id, 'image_path' => $pathOf[$id],
                        'order' => $n, 'is_primary' => $n === 0,
                    ]);
                }

                $this->recordCreation($product, $seller, $admin, $publish, "Split from #{$source->id} by admin for", ['split_from' => $source->id]);
                $created[] = $product;
            }

            $paths = collect($groups)->pluck('image_ids')->flatten()->map(fn($id) => $pathOf[$id])->unique()->values();
            if ($move) {
                ProductImage::where('product_id', $source->id)->whereIn('image_path', $paths)->delete();
                if (!ProductImage::where('product_id', $source->id)->where('is_primary', true)->exists()) {
                    ProductImage::where('product_id', $source->id)->orderBy('order')->orderBy('id')->first()?->update(['is_primary' => true]);
                }
            }

            $ids = collect($created)->map(fn($p) => '#' . $p->id)->implode(', ');
            ProductEditLog::create([
                'product_id' => $source->id,
                'admin_id'   => $admin->id,
                'summary'    => Str::limit("Split into {$ids}" . ($move ? ' · ' . $paths->count() . ' photo(s) moved' : ''), 497),
                'changes'    => ['split' => ['into' => collect($created)->pluck('id')->all(), 'moved_photos' => $move ? $paths->count() : 0]],
            ]);
            $source->forceFill(['admin_edited_at' => now(), 'admin_edited_by' => $admin->id])->saveQuietly();
        });

        foreach ($created as $p) $this->notifyCreated($p->fresh(), $seller);

        return array_map(fn($p) => $p->fresh(), $created);
    }

    /** Gallery + color group images (see ProductImages — there are no per-size images). */
    public function imageSets(Product $product): array
    {
        return ProductImages::sets($product);
    }

    // ── Write ────────────────────────────────────────────────────────────────

    /**
     * Validates and saves the whole editor document. Returns the edit log (null when
     * nothing changed). Throws ValidationException with field-keyed messages.
     *
     * @param array<string, UploadedFile> $uploads keyed by the manifest's upload keys
     */
    public function save(Product $product, array $data, array $uploads, User $admin): ?ProductEditLog
    {
        $this->validate($product, $data, $uploads);

        $before = $this->snapshot($product->fresh());

        // Files go to disk before the transaction; removed again if it fails.
        $stored = ProductImages::storeUploads($data['images'], $uploads);

        $orphanPaths = [];
        try {
            DB::transaction(function () use ($product, $data, $stored, &$orphanPaths) {
                $this->saveFields($product, $data);
                $this->saveAttributes($product, $data['attributes'] ?? []);
                $this->saveVariants($product, $data['variants'] ?? []);
                $orphanPaths = ProductImages::apply($product, $data['images'], $stored);

                // Stock / active state follow the variants, as in the seller flow
                $product->refresh();
                $variants = $product->variants()->get();
                if ($variants->isNotEmpty()) {
                    $product->stock = (int) $variants->sum('stock');
                    if (!$variants->contains('is_active', true)) $product->is_active = false;
                    $product->save();
                }
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) Storage::disk('public')->delete($path);
            throw $e;
        }

        // Only delete files nothing points at anymore
        ProductImages::deleteUnusedFiles($orphanPaths);

        $after   = $this->snapshot($product->fresh());
        $changes = $this->diff($before, $after, $data);
        if (empty($changes)) return null;

        $product->forceFill(['admin_edited_at' => now(), 'admin_edited_by' => $admin->id])->saveQuietly();

        return ProductEditLog::create([
            'product_id' => $product->id,
            'admin_id'   => $admin->id,
            'summary'    => Str::limit($this->summarize($changes), 497),
            'changes'    => $changes,
        ]);
    }

    // ── Validation ───────────────────────────────────────────────────────────

    /** $creating: admin "Add product" — the shared creation rules (ProductListingRules) apply too. */
    private function validate(Product $product, array $data, array $uploads, bool $creating = false): void
    {
        // Made to order: stock is optional (empty = 0), for the product and its variants
        $madeToOrder = \App\Support\MadeToOrder::requested($data, $product->exists ? $product : null);
        $stockPresence = $madeToOrder ? 'nullable' : 'required';

        $validator = validator($data, [
            'name'              => 'required|string|max:255',
            'slug'              => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'sku'               => 'nullable|string|max:100',
            'short_description' => 'nullable|string|max:500',
            'description'       => 'nullable|string|max:20000',
            'price'             => 'required|numeric|gt:0|max:9999999',
            'stock'             => "{$stockPresence}|integer|min:0|max:1000000",
            'category_id'       => 'required|integer|exists:categories,id',
            'subcategory_id'    => 'nullable|integer|exists:subcategories,id',
            'is_active'         => 'required|boolean',
            'is_pack'           => 'required|boolean',
            'pack_quantity'     => 'nullable|required_if:is_pack,true|integer|min:2|max:1000',
            'pack_contents'     => 'nullable|string|max:500',
            'parcel_size'       => 'nullable|in:' . implode(',', \App\Support\ParcelSize::ALL),
            'is_made_to_order'  => 'nullable|boolean',
            'preparation_days'  => 'nullable|required_if:is_made_to_order,1,true,on,yes|integer|min:1|max:30',
            'gender'            => 'nullable|in:' . implode(',', array_merge(\App\Services\Gender\GenderResolver::ALL, ['auto'])),
            'occasions'        => 'required|array|min:1',
            'occasions.*'       => 'string|in:' . implode(',', Occasions::keys()),
            'admin_note'        => 'nullable|string|max:5000',
            'attributes'        => 'present|array',
            'variants'          => 'present|array|max:200',
            'variants.*.id'             => 'nullable|integer',
            'variants.*.key'            => 'required|string|max:40|distinct',
            'variants.*.option_ids'     => 'required|array|min:1',
            'variants.*.option_ids.*'   => 'integer',
            'variants.*.stock'          => "{$stockPresence}|integer|min:0|max:1000000",
            'variants.*.price_override' => 'nullable|numeric|gt:0|max:9999999',
            'variants.*.sku'            => 'nullable|string|max:100',
            'variants.*.is_active'      => 'required|boolean',
            'images'                    => 'required|array',
            'images.gallery'            => 'present|array|max:' . self::GALLERY_MAX,
            'images.color_groups'       => 'present|array',
            'images.color_groups.*.color_option_ids'   => 'required|array|min:1|max:' . self::MAX_COLORS_PER_GROUP,
            'images.color_groups.*.color_option_ids.*' => 'integer',
            'images.color_groups.*.items'              => 'present|array|max:' . self::SET_MAX,
            'approve'                   => 'sometimes|boolean',
        ], [
            'slug.regex'      => 'Use lowercase letters, numbers and single hyphens only.',
            'price.gt'        => 'Price must be greater than 0.',
            'pack_quantity.required_if' => 'Enter how many units the multi-pack contains (at least 2).',
            'occasions.required' => 'Select at least one season / occasion.',
            'occasions.min'      => 'Select at least one season / occasion.',
            'images.gallery.max' => 'The gallery can hold at most ' . self::GALLERY_MAX . ' images.',
            'images.color_groups.*.items.max' => 'A color group can hold at most ' . self::SET_MAX . ' images.',
            'variants.*.price_override.gt'    => 'Variant price must be greater than 0.',
        ], [
            'variants.*.stock' => 'variant stock',
            'variants.*.sku'   => 'variant SKU',
        ]);

        $validator->after(function ($v) use ($product, $data, $uploads, $creating, $madeToOrder) {
            if ($v->errors()->isNotEmpty()) return;
            $this->validateCatalog($v, $data);
            $this->validateVariants($v, $data, $product);
            ProductImages::validate($v, $product, $data['images'], $uploads,
                ProductImages::groupKeysFor(array_column($data['variants'], 'option_ids')));

            if (!empty($data['slug']) && Product::withTrashed()->where('slug', $data['slug'])
                ->when($product->exists, fn($q) => $q->where('id', '!=', $product->id))->exists()) {
                $v->errors()->add('slug', 'This slug is already used by another product.');
            }

            // A fixed-amount promotion on this product must stay below every new price
            if (!$creating && $product->exists) {
                $labels = $product->variants()->get()->pluck('label', 'id');
                $lines  = collect($data['variants'])->map(fn($r) => [
                    'label' => !empty($r['id']) ? ($labels[(int) $r['id']] ?? null) : null,
                    'price' => isset($r['price_override']) && $r['price_override'] !== '' && $r['price_override'] !== null
                        ? round((float) $r['price_override'], 3) : null,
                ])->all();
                foreach (app(\App\Services\PromotionService::class)
                             ->fixedDiscountConflicts($product, round((float) $data['price'], 3), $lines) as $message) {
                    $v->errors()->add('price', $message);
                }
            }

            if ($creating) {
                $variants   = collect($data['variants']);
                $totalStock = $variants->isNotEmpty()
                    ? (int) $variants->filter(fn($r) => !empty($r['is_active']))->sum(fn($r) => (int) ($r['stock'] ?? 0))
                    : (int) ($data['stock'] ?? 0);
                $rules = ProductListingRules::creationErrors([
                    'category_id'       => (int) $data['category_id'],
                    'subcategory_id'    => !empty($data['subcategory_id']) ? (int) $data['subcategory_id'] : null,
                    'short_description' => $data['short_description'] ?? null,
                    'total_stock'       => $totalStock,
                    'image_count'       => ProductImages::countAfter($data['images']),
                    'made_to_order'     => $madeToOrder,
                ]);
                // Same keys the editor UI renders (variant stock lives in the Variants tab)
                $keys = ['images' => 'images.gallery', 'stock' => $variants->isNotEmpty() ? 'variants' : 'stock'];
                foreach ($rules as $field => $message) $v->errors()->add($keys[$field] ?? $field, $message);
            }
            $hasImage = !empty($data['images']['gallery'])
                || array_filter(array_column($data['images']['color_groups'], 'items'));
            if (!empty($data['approve']) && !$hasImage) {
                $v->errors()->add('images.gallery', 'Add at least one image before approving.');
            }
        });

        $validator->validate();
    }

    private function validateCatalog($v, array $data): void
    {
        if (empty($data['subcategory_id'])) return;

        $sub = Subcategory::find($data['subcategory_id']);
        if (!$sub || (int) $sub->category_id !== (int) $data['category_id']) {
            $v->errors()->add('subcategory_id', 'This subcategory does not belong to the selected category.');
            return;
        }

        foreach ($this->infoAttributes($sub) as $attr) {
            if (!$attr->pivot->is_required) continue;
            if ($this->isEmptyValue($data['attributes'][$attr->slug] ?? null)) {
                $v->errors()->add("attributes.{$attr->slug}", "{$attr->name} is required.");
            }
        }
    }

    private function validateVariants($v, array $data, ?Product $product = null): void
    {
        $rows = $data['variants'];
        if (empty($rows)) return;

        // Option sets the product already has: legacy variants (e.g. no size, saved by the
        // old builder) stay as they are; only new combinations need every axis.
        $existingSets = [];
        if ($product && $product->exists) {
            foreach ($product->variants()->with('attributeOptions:id')->get() as $ev) {
                $existingSets[$ev->attributeOptions->pluck('id')->map(fn($i) => (int) $i)->sort()->implode('-')] = true;
            }
        }

        $axes = !empty($data['subcategory_id'])
            ? $this->variantAxes(Subcategory::find($data['subcategory_id']))
            : collect();

        // option id → attribute
        $optionAttr = [];
        if ($axes->isNotEmpty()) {
            foreach ($axes as $axis) foreach ($axis->options as $o) $optionAttr[$o->id] = $axis;
        } else {
            $ids = collect($rows)->pluck('option_ids')->flatten()->unique()->all();
            AttributeOption::with('attribute')->whereIn('id', $ids)->get()
                ->each(function ($o) use (&$optionAttr) { $optionAttr[$o->id] = $o->attribute; });
        }

        $combos = [];
        foreach ($rows as $i => $row) {
            $ids = array_map('intval', $row['option_ids']);
            $byAxis = [];
            foreach ($ids as $oid) {
                if (!isset($optionAttr[$oid])) {
                    $v->errors()->add("variants.$i.option_ids", 'Contains an option that is not valid for this subcategory.');
                    continue 2;
                }
                $byAxis[$optionAttr[$oid]->slug][] = $oid;
            }
            $sorted = $ids;
            sort($sorted);
            $isExisting = isset($existingSets[implode('-', $sorted)]);
            foreach ($axes as $axis) {
                $picked = $byAxis[$axis->slug] ?? [];
                $isColor = $this->isColorAxis($axis);
                if (!$picked && $isExisting) {
                    continue;
                } elseif (!$picked) {
                    $v->errors()->add("variants.$i.option_ids", "Choose a {$axis->name}.");
                } elseif (!$isColor && count($picked) > 1) {
                    $v->errors()->add("variants.$i.option_ids", "Only one {$axis->name} per variant.");
                } elseif ($isColor && count($picked) > self::MAX_COLORS_PER_GROUP) {
                    $v->errors()->add("variants.$i.option_ids", 'At most ' . self::MAX_COLORS_PER_GROUP . ' colors per variant.');
                }
            }
            sort($ids);
            $combo = implode('-', $ids);
            if (isset($combos[$combo])) {
                $v->errors()->add("variants.$i.option_ids", 'Duplicate of another variant (same options).');
            }
            $combos[$combo] = true;
        }

        $existing = collect($rows)->pluck('id')->filter();
        if ($existing->isNotEmpty() && $existing->unique()->count() !== $existing->count()) {
            $v->errors()->add('variants', 'The same variant was sent twice.');
        }
    }

    // ── Save steps ───────────────────────────────────────────────────────────

    private function saveFields(Product $product, array $data): void
    {
        $slugBase = trim((string) ($data['slug'] ?? '')) ?: $data['name'];

        $product->fill([
            'name'              => trim($data['name']),
            'slug'              => $this->uniqueSlug($slugBase, $product->id),
            'sku'               => trim((string) ($data['sku'] ?? '')) ?: null,
            'description'       => ($data['description'] ?? null) !== '' ? ($data['description'] ?? null) : null,
            'short_description' => ($data['short_description'] ?? null) !== '' ? ($data['short_description'] ?? null) : null,
            'price'             => round((float) $data['price'], 3),
            'stock'             => (int) ($data['stock'] ?? 0),
            'category_id'       => (int) $data['category_id'],
            'subcategory_id'    => !empty($data['subcategory_id']) ? (int) $data['subcategory_id'] : null,
            'is_active'         => (bool) $data['is_active'],
            'is_pack'           => (bool) $data['is_pack'],
            'pack_quantity'     => $data['is_pack'] ? (int) $data['pack_quantity'] : null,
            'pack_contents'     => $data['is_pack'] ? (trim((string) ($data['pack_contents'] ?? '')) ?: null) : null,
            'parcel_size'       => $data['parcel_size'] ?? ($product->parcel_size ?? \App\Support\ParcelSize::DEFAULT),
            // The admin chose the size: confirmed (it sets the delivery included in the displayed price)
            'parcel_size_confirmed_at' => !empty($data['parcel_size']) ? now() : $product->parcel_size_confirmed_at,
            'admin_note'        => trim((string) ($data['admin_note'] ?? '')) ?: null,
        ] + \App\Support\MadeToOrder::attributes($data, (bool) $product->exists));
        $product->save();
        $product->syncOccasions(Occasions::forCategory($product->category_id, $data['occasions']));

        // The admin's gender wins over the seller's value; empty / "auto" removes the fix.
        if (array_key_exists('gender', $data)) {
            $gender = $data['gender'] ?: null;
            DB::table('products')->where('id', $product->id)
                ->update(['gender_override' => $gender === 'auto' ? null : $gender]);
            app(\App\Services\Gender\GenderResolver::class)->sync($product->id);
            app(\App\Services\Gender\GenderMenu::class)->flush();
        }
    }

    private function saveAttributes(Product $product, array $values): void
    {
        $sub       = $product->subcategory_id ? Subcategory::find($product->subcategory_id) : null;
        $axisIds   = $sub ? $this->variantAxes($sub)->pluck('id')->all() : [];
        $attrs     = Attribute::whereIn('slug', array_keys($values))->get()->keyBy('slug');
        $keptIds   = [];

        foreach ($values as $slug => $value) {
            $attr = $attrs[$slug] ?? null;
            if (!$attr || $this->isEmptyValue($value)) continue;

            if (in_array($attr->type, ['select', 'multiselect', 'color'], true)) {
                $raw = json_encode(array_values(array_map('intval', (array) $value)));
            } elseif ($attr->type === 'boolean') {
                $raw = filter_var($value, FILTER_VALIDATE_BOOLEAN) ? '1' : '0';
            } else {
                $raw = (string) $value;
            }

            ProductAttributeValue::updateOrCreate(
                ['product_id' => $product->id, 'attribute_id' => $attr->id],
                ['value' => $raw]
            );
            $keptIds[] = $attr->id;
        }

        // The form sends every info attribute of the subcategory: anything else is stale
        // (the seller's Multicolore description is not part of the form: kept)
        ProductAttributeValue::where('product_id', $product->id)
            ->whereNotIn('attribute_id', array_filter(array_merge($keptIds, $axisIds, [Multicolor::labelAttributeId()])))
            ->delete();
    }

    private function saveVariants(Product $product, array $rows): void
    {
        $existing = $product->variants()->get()->keyBy('id');
        $keyMap   = [];

        foreach ($rows as $row) {
            $variant = !empty($row['id']) ? $existing->get((int) $row['id']) : null;
            $attrs = [
                'stock'          => (int) ($row['stock'] ?? 0),
                'price_override' => isset($row['price_override']) && $row['price_override'] !== '' && $row['price_override'] !== null
                    ? round((float) $row['price_override'], 3) : null,
                'sku'            => trim((string) ($row['sku'] ?? '')) ?: null,
                'is_active'      => (bool) $row['is_active'],
            ];

            if ($variant) {
                $variant->update($attrs);
            } else {
                $variant = ProductVariant::create($attrs + ['product_id' => $product->id]);
            }
            $variant->attributeOptions()->sync(array_values(array_unique(array_map('intval', $row['option_ids']))));
            $keyMap[(string) $row['key']] = $variant->id;
        }

        $removed = $existing->keys()->diff(array_values($keyMap))->values();
        if ($removed->isNotEmpty()) {
            // Images aren't touched here: the image manifest decides what stays
            // (legacy per-variant rows just lose their variant_id via the FK).
            // A cart line without its variant can't be checked out — drop it
            Cart::whereIn('variant_id', $removed)->delete();
            ProductVariant::whereIn('id', $removed)->delete();
        }
    }

    // ── Approval ─────────────────────────────────────────────────────────────

    /** Approves the product (same state change as the list's Approve button) and notifies the seller. */
    public function approve(Product $product, User $admin): void
    {
        $from = $product->moderationStatus();

        $product->update(['is_approved' => true, 'rejection_reason' => null, 'changes_requested_at' => null]);
        $product = $product->fresh('seller');
        $product->syncActiveStatusFromVariants();

        $adjusted = $this->adjustedSinceSubmission($product);

        ProductModerationLog::record($product, 'approved', [
            'admin_id'    => $admin->id,
            'from_status' => $from,
            'to_status'   => $product->moderationStatus(),
            'note'        => $adjusted ? 'Approved with admin adjustments' : null,
        ]);

        if ($product->seller) {
            try {
                $product->seller->notify(new ProductReviewedNotification(
                    'approved', $product->id, $product->getRawOriginal('name'), null, [], [], $adjusted
                ));
            } catch (\Throwable $e) {
                Log::warning('[AdminProductEditor::approve] Notification failed: ' . $e->getMessage());
            }
        }
    }

    /** True when an admin edited the product after the seller last submitted it. */
    public function adjustedSinceSubmission(Product $product): bool
    {
        if (!$product->admin_edited_at) return false;

        $submitted = ProductModerationLog::where('product_id', $product->id)
            ->whereIn('action', ['submitted', 'resubmitted'])
            ->max('created_at');

        return !$submitted || $product->admin_edited_at->gte($submitted);
    }

    // ── Change log ───────────────────────────────────────────────────────────

    private function snapshot(Product $product): array
    {
        $product->load(['images', 'attributeValues.attribute', 'variants.images']);

        return [
            'fields' => [
                'name'              => $product->getRawOriginal('name'),
                'slug'              => $product->slug,
                'sku'               => $product->sku,
                'short_description' => $product->getRawOriginal('short_description'),
                'description'       => $product->getRawOriginal('description'),
                'price'             => (string) $product->price,
                'stock'             => (int) $product->stock,
                'category_id'       => $product->category_id,
                'subcategory_id'    => $product->subcategory_id,
                'is_active'         => (bool) $product->is_active,
                'is_pack'           => (bool) $product->is_pack,
                'pack_quantity'     => $product->pack_quantity,
                'pack_contents'     => $product->pack_contents,
                'occasions'         => implode(', ', $product->occasions),
                'parcel_size'       => $product->parcel_size ?? \App\Support\ParcelSize::DEFAULT,
                'admin_note'        => $product->admin_note,
            ],
            'attributes' => $product->attributeValues->filter(fn($v) => $v->attribute)
                ->mapWithKeys(fn($v) => [$v->attribute->name => $this->readableValue($v->attribute, $v->value)])->sortKeys()->all(),
            'variants' => $product->variants->mapWithKeys(fn($v) => [$v->id => [
                'label'          => $v->label,
                'stock'          => (int) $v->stock,
                'price_override' => $v->price_override !== null ? (string) $v->price_override : null,
                'sku'            => $v->sku,
                'is_active'      => (bool) $v->is_active,
            ]])->all(),
            'images' => collect($this->imageSets($product))->only(['gallery', 'color_groups'])
                ->map(fn($s) => json_decode(json_encode($s), true))->all(),
        ];
    }

    private function diff(array $before, array $after, array $data): array
    {
        $changes = [];
        $long    = ['description', 'short_description', 'admin_note'];

        foreach ($after['fields'] as $k => $new) {
            $old = $before['fields'][$k] ?? null;
            if ((string) json_encode($old) === (string) json_encode($new)) continue;
            $changes['fields'][$k] = in_array($k, $long, true)
                ? ['from' => Str::limit((string) $old, 120), 'to' => Str::limit((string) $new, 120)]
                : ['from' => $old, 'to' => $new];
        }

        $attrKeys = array_unique(array_merge(array_keys($before['attributes']), array_keys($after['attributes'])));
        foreach ($attrKeys as $slug) {
            $o = $before['attributes'][$slug] ?? null;
            $n = $after['attributes'][$slug] ?? null;
            if ($o !== $n) $changes['attributes'][$slug] = ['from' => $o, 'to' => $n];
        }

        foreach ($after['variants'] as $id => $v) {
            if (!isset($before['variants'][$id])) { $changes['variants']['added'][] = $v['label']; continue; }
            foreach ($v as $f => $val) {
                if ($before['variants'][$id][$f] !== $val) {
                    $changes['variants']['updated'][$v['label']][$f] = ['from' => $before['variants'][$id][$f], 'to' => $val];
                }
            }
        }
        foreach ($before['variants'] as $id => $v) {
            if (!isset($after['variants'][$id])) $changes['variants']['removed'][] = $v['label'];
        }

        $paths = function (array $sets) {
            $out = ['gallery' => array_column($sets['gallery'], 'path')];
            foreach ($sets['color_groups'] as $g) $out['color ' . $g['key']] = array_column($g['images'], 'path');
            return $out;
        };
        $b = $paths($before['images']);
        $a = $paths($after['images']);
        $replaced = collect($data['images']['gallery'])
            ->merge(collect($data['images']['color_groups'])->pluck('items')->flatten(1))
            ->filter(fn($i) => !empty($i['replaces']))->count();

        $allB = collect($b)->flatten()->unique();
        $allA = collect($a)->flatten()->unique();
        $img  = array_filter([
            'added'     => max(0, $allA->diff($allB)->count() - $replaced),
            'removed'   => max(0, $allB->diff($allA)->count() - $replaced),
            'replaced'  => $replaced,
            'reordered' => collect($a)->filter(function ($list, $scope) use ($b) {
                $old = array_values(array_intersect($b[$scope] ?? [], $list));
                $new = array_values(array_intersect($list, $b[$scope] ?? []));
                return $old !== $new;
            })->keys()->values()->all(),
        ]);
        if ($img) $changes['images'] = $img;

        return $changes;
    }

    private function summarize(array $changes): string
    {
        $parts = [];
        if (!empty($changes['fields'])) {
            $parts[] = 'Updated ' . implode(', ', array_map(fn($k) => str_replace('_', ' ', $k), array_keys($changes['fields'])));
        }
        if (!empty($changes['attributes'])) {
            $parts[] = count($changes['attributes']) . ' attribute(s) changed';
        }
        $v = $changes['variants'] ?? [];
        if (!empty($v['added']))   $parts[] = count($v['added']) . ' variant(s) added';
        if (!empty($v['updated'])) $parts[] = count($v['updated']) . ' variant(s) edited';
        if (!empty($v['removed'])) $parts[] = count($v['removed']) . ' variant(s) removed';
        $i = $changes['images'] ?? [];
        foreach (['added', 'removed', 'replaced'] as $k) {
            if (!empty($i[$k])) $parts[] = "{$i[$k]} image(s) {$k}";
        }
        if (!empty($i['reordered'])) $parts[] = 'images reordered';

        return implode(' · ', $parts);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** Option names instead of ids, so the edit log reads "Cotton → Fleece". */
    private function readableValue(Attribute $attr, ?string $raw): ?string
    {
        if (!in_array($attr->type, ['select', 'multiselect', 'color'], true)) {
            return $attr->type === 'boolean' ? ($raw ? 'Yes' : 'No') : $raw;
        }
        $ids = array_map('intval', (array) $attr->decodeValue($raw));
        return AttributeOption::whereIn('id', $ids)->pluck('value')->implode(', ') ?: null;
    }

    private function isColorAxis($attr): bool
    {
        return $attr->slug === 'color' || $attr->type === 'color';
    }

    private function variantAxes(?Subcategory $sub): Collection
    {
        if (!$sub) return collect();
        return $sub->attributes()->wherePivot('is_variant', true)->with('options')->get()
            ->filter(fn($a) => $a->options->isNotEmpty())->values();
    }

    private function infoAttributes(Subcategory $sub): Collection
    {
        return $sub->attributes()->wherePivot('is_variant', false)->get();
    }

    private function isEmptyValue($value): bool
    {
        return $value === null || $value === '' || (is_array($value) && count($value) === 0);
    }

    private function uniqueSlug(string $base, ?int $excludeId): string
    {
        $slug = Str::slug($base) ?: 'product';
        $original = $slug;
        $n = 2;
        while (Product::withTrashed()->where('slug', $slug)->when($excludeId, fn($q) => $q->where('id', '!=', $excludeId))->exists()) {
            $slug = $original . '-' . $n++;
        }
        return $slug;
    }
}
