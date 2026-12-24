<?php

namespace App\Observers;

use App\Models\Product;
use App\Models\ProductVariant;
use App\Models\QuantityOffer;
use App\Models\QuantityOfferTier;
use App\Models\User;
use App\Notifications\Offers\OfferPriceCheck;
use App\Support\Millimes;
use Illuminate\Support\Facades\Log;

/**
 * A typed offer price does not follow the product's price: when the normal
 * price changes, ask the seller to check. The offer itself is not touched
 * (a quantity that is no longer cheaper is already hidden from buyers).
 * Percentage offers follow the price by themselves.
 */
class OfferPriceObserver
{
    public function updated($model): void
    {
        $column = $model instanceof ProductVariant ? 'price_override' : 'price';
        if (!$model->wasChanged($column) || $this->same($model->getOriginal($column), $model->{$column})) {
            return;
        }
        $this->warn($model instanceof ProductVariant ? (int) $model->product_id : (int) $model->id);
    }

    public function created($model): void
    {
        if ($model instanceof ProductVariant && $model->price_override !== null) {
            $this->warn((int) $model->product_id);
        }
    }

    private function same($a, $b): bool
    {
        return $a === null || $b === null ? $a === $b : Millimes::of($a) === Millimes::of($b);
    }

    private function warn(int $productId): void
    {
        try {
            $offer = QuantityOffer::where('product_id', $productId)->whereNull('disabled_by_admin_at')
                ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', now()))
                ->whereHas('tiers', fn ($q) => $q->where('type', QuantityOfferTier::TOTAL))
                ->first();
            $seller = $offer ? User::find($offer->seller_id) : null;
            if (!$seller) {
                return;
            }
            // One unread notice per product is enough, however many variants changed
            $pending = $seller->unreadNotifications()->where('type', OfferPriceCheck::class)->get()
                ->contains(fn ($n) => (int) ($n->data['product_id'] ?? 0) === $productId);
            if (!$pending) {
                $seller->notify(new OfferPriceCheck($productId, (string) Product::whereKey($productId)->value('name')));
            }
        } catch (\Throwable $e) {
            Log::warning('[Offers] price check notification failed: ' . $e->getMessage());
        }
    }
}
