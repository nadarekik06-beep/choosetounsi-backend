<?php

namespace App\Services\Catalog;

use App\Services\Gender\GenderMenu;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Photo of every category and subcategory tile, with no manual work:
 *
 *   1. admin override (categories.image / subcategories.image), only if the file really exists
 *   2. best-selling product (units delivered, returns subtracted)
 *   3. most viewed product
 *   4. newest product
 *
 * Available products (stock > 0, or made to order) are ranked before sold-out ones: a sold-out
 * product only fills a tile when the category has nothing else.
 * Only products that are active, approved, not deleted and whose main image file exists are
 * used (a missing file moves on to the next candidate: no broken tiles). No product → no
 * image: the storefront shows its tinted icon.
 *
 * The full map is built with a handful of queries and cached for 26 h. It is rebuilt by
 * `php artisan category-images:refresh` (daily, scheduler) and lazily after a product
 * visibility / image change or an admin category edit (the cache key carries both versions).
 */
class CategoryImages
{
    private const TTL        = 93600; // 26 h: the daily refresh always lands before expiry
    private const CANDIDATES = 8;     // products tried per category before giving up

    public function __construct(private GenderMenu $menu) {}

    /** @return array{categories: array<int,array>, subcategories: array<int,array>}  id => [path, source, auto] */
    public function all(): array
    {
        return Cache::remember($this->key(), self::TTL, fn () => $this->build());
    }

    /** Rebuild now (scheduler / artisan command). */
    public function refresh(): array
    {
        Cache::forget($this->key());
        $data = $this->build();
        Cache::put($this->key(), $data, self::TTL);
        return $data;
    }

    /** Public URL of a stored path (storage path or absolute URL). */
    public function url(?string $path): ?string
    {
        return $path ? $this->menu->url($path) : null;
    }

    /** [url|null, source|null] for one category. */
    public function forCategory(int $id): array
    {
        return $this->resolved($this->all()['categories'][$id] ?? null);
    }

    public function forSubcategory(int $id): array
    {
        return $this->resolved($this->all()['subcategories'][$id] ?? null);
    }

    /** Admin form: the custom image and the automatic one, side by side. */
    public function preview(string $kind, int $id): array
    {
        $e = $this->all()[$kind][$id] ?? null;
        return [
            'custom_image_url' => ($e && $e['source'] === 'admin') ? $this->url($e['path']) : null,
            'auto_image_url'   => $this->url($e['auto'] ?? null),
        ];
    }

    /**
     * Automatic photo of some subcategories, optionally for one gender only (Femme / Homme bars).
     * @param  int[]        $ids
     * @param  string[]|null $genders products.gender values to accept
     * @return array<int,string>  subcategory id => storage path
     */
    public function pickSubcategories(array $ids, ?array $genders = null): array
    {
        return $ids ? $this->pick('subcategory_id', $ids, $genders) : [];
    }

    // ── internals ───────────────────────────────────────────────────────────

    private function key(): string
    {
        return 'category_images:m' . $this->menu->version() . ':p' . SubcategoryBar::version();
    }

    private function resolved(?array $e): array
    {
        return $e ? [$this->url($e['path']), $e['source']] : [null, null];
    }

    private function build(): array
    {
        $autoCat = $this->pick('category_id');
        $autoSub = $this->pick('subcategory_id');

        $out = ['categories' => [], 'subcategories' => []];
        foreach ([['categories', 'categories', $autoCat], ['subcategories', 'subcategories', $autoSub]] as [$kind, $table, $auto]) {
            foreach (DB::table($table)->where('is_active', true)->get(['id', 'image']) as $row) {
                $override = $this->usable($row->image) ? $row->image : null;
                $path     = $override ?? ($auto[$row->id] ?? null);
                if ($path) {
                    $out[$kind][(int) $row->id] = [
                        'path'   => $path,
                        'source' => $override ? 'admin' : 'product',
                        'auto'   => $auto[$row->id] ?? null,
                    ];
                }
            }
        }
        return $out;
    }

    /** A stored file that exists (or an absolute URL, which cannot be checked cheaply). */
    private function usable(?string $path): bool
    {
        if (!$path) return false;
        if (preg_match('#^https?://#', $path)) return true;
        return Storage::disk('public')->exists($path);
    }

    /**
     * Best product photo per category / subcategory.
     * @return array<int,string> group id => image path
     */
    private function pick(string $col, ?array $ids = null, ?array $genders = null): array
    {
        $sold = DB::table('order_items as oi')
            ->join('seller_orders as so', 'so.id', '=', 'oi.seller_order_id')
            ->whereIn('so.status', ['delivered', 'completed'])
            ->groupBy('oi.product_id')
            ->select('oi.product_id', DB::raw('SUM(GREATEST(oi.quantity - COALESCE(oi.returned_quantity, 0), 0)) as sold'));

        $q = DB::table('products as p')
            ->leftJoinSub($sold, 's', 's.product_id', '=', 'p.id')
            ->whereNull('p.deleted_at')
            ->where('p.is_approved', true)->where('p.is_active', true)
            ->whereNotNull("p.$col")
            ->whereExists(fn ($e) => $e->select(DB::raw(1))->from('product_images as pi')->whereColumn('pi.product_id', 'p.id'))
            // available products first (stock, or made to order = stock 0 on purpose); sold-out ones
            // only come up when nothing else is left, then the usual ranking inside each tier
            ->orderByRaw('(p.stock > 0 OR p.is_made_to_order = 1) DESC')
            ->orderByDesc('sold')->orderByDesc('p.views')->orderByDesc('p.id')
            ->select('p.id', "p.$col as grp");
        $q->addSelect(DB::raw('COALESCE(s.sold, 0) as sold'));
        if ($ids)     $q->whereIn("p.$col", $ids);
        if ($genders) $q->whereIn('p.gender', $genders);

        // Top candidates per group, in rank order
        $byGroup = [];
        foreach ($q->cursor() as $r) {
            $g = (int) $r->grp;
            if (count($byGroup[$g] ?? []) < self::CANDIDATES) $byGroup[$g][] = (int) $r->id;
        }
        if (!$byGroup) return [];

        // Main image of each candidate: the primary one, else the first by order
        $productIds = array_merge(...array_values($byGroup));
        $main = [];
        foreach (array_chunk($productIds, 500) as $chunk) {
            $rows = DB::table('product_images')->whereIn('product_id', $chunk)
                ->orderByDesc('is_primary')->orderBy('order')->orderBy('id')
                ->get(['product_id', 'image_path']);
            foreach ($rows as $im) $main[$im->product_id] ??= $im->image_path;
        }

        $out = [];
        foreach ($byGroup as $g => $candidates) {
            foreach ($candidates as $pid) {
                if (isset($main[$pid]) && $this->usable($main[$pid])) { $out[$g] = $main[$pid]; break; }
            }
        }
        return $out;
    }
}
