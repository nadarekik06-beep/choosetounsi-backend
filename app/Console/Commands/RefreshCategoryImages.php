<?php

namespace App\Console\Commands;

use App\Services\Catalog\CategoryImages;
use Illuminate\Console\Command;

/** Rebuilds the cached category / subcategory photos (daily from the scheduler, or by hand after a deploy). */
class RefreshCategoryImages extends Command
{
    protected $signature   = 'category-images:refresh';
    protected $description = 'Rebuild the automatic category and subcategory photos (best-selling → most viewed → newest product)';

    public function handle(CategoryImages $images): int
    {
        // The storefront lists are cached 10 min: bump their version first so the new photos show at once
        // (the photo cache key carries that version, so refresh AFTER the bump)
        app(\App\Services\Gender\GenderMenu::class)->flush();
        $data = $images->refresh();

        foreach (['categories', 'subcategories'] as $kind) {
            $rows   = collect($data[$kind]);
            $this->line(sprintf('%-14s %d with a photo (%d admin, %d product)', $kind,
                $rows->count(), $rows->where('source', 'admin')->count(), $rows->where('source', 'product')->count()));
        }
        return self::SUCCESS;
    }
}
