<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Api\OfferManagementController;
use App\Http\Controllers\Api\Seller\SellerPackController;
use App\Models\Pack;
use App\Models\User;
use App\Notifications\Offers\AdminChangedSellerOffer;
use App\Services\ShopOverview;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * "Packs & offres" for the admin: offers of any seller, and packs created or
 * edited for a seller through the seller's own pack code (same rules).
 */
class AdminOfferController extends OfferManagementController
{
    protected function ownerId(Request $request): ?int
    {
        return null;
    }

    protected function role(): string
    {
        return 'admin';
    }

    /** Switch an offer off for good, or give it back to the seller. */
    public function disable(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        if ($offer->disabled_by_admin_at) {
            if ($offer->is_active) {
                $this->offers->assertNoOverlap($offer->product_id, $offer->id, $offer->starts_at, $offer->ends_at);
            }
            $offer->update(['disabled_by_admin_at' => null]);
        } else {
            $offer->update(['disabled_by_admin_at' => now()]);
        }
        try {
            $offer->seller?->notify(new AdminChangedSellerOffer('offer', false, (string) $offer->product?->name));
        } catch (\Throwable $e) {
            Log::warning('[Offers] seller notification failed: ' . $e->getMessage());
        }
        return $this->respond($offer);
    }

    public function sellers(Request $request)
    {
        $search = (string) $request->input('search', '');
        $sellers = User::where('role', 'seller')
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%")
                ->orWhereIn('id', \Illuminate\Support\Facades\DB::table('seller_applications')->where('business_name', 'like', "%{$search}%")->select('user_id'))))
            ->orderBy('name')->limit(50)->get(['id', 'name', 'email']);
        $shops = ShopOverview::storeNames($sellers->pluck('id')->all());

        return response()->json(['success' => true, 'data' => $sellers->map(fn ($s) => [
            'id' => $s->id, 'name' => $shops[$s->id] ?? $s->name, 'email' => $s->email,
        ])]);
    }

    public function sellerProducts(Request $request, int $sellerId)
    {
        return app(SellerPackController::class)->sellerProducts($this->asSeller($request, $sellerId));
    }

    public function previewPack(Request $request, int $sellerId)
    {
        return app(SellerPackController::class)->preview($this->asSeller($request, $sellerId));
    }

    public function storePack(Request $request, int $sellerId)
    {
        $response = app(SellerPackController::class)->store($this->asSeller($request, $sellerId));
        return $this->afterPack($response, $request, true);
    }

    public function updatePack(Request $request, int $id)
    {
        $sellerId = (int) Pack::findOrFail($id)->seller_id;
        $response = app(SellerPackController::class)->update($this->asSeller($request, $sellerId), $id);
        return $this->afterPack($response, $request, false);
    }

    /** The same request, seen by the pack code as the seller's. */
    private function asSeller(Request $request, int $sellerId): Request
    {
        $seller = User::whereKey($sellerId)->where('role', 'seller')->firstOrFail();
        $copy = clone $request;
        $copy->setUserResolver(fn () => $seller);
        return $copy;
    }

    private function afterPack($response, Request $request, bool $created)
    {
        if (!$response->isSuccessful()) {
            return $response;
        }
        $pack = Pack::with('seller')->findOrFail($response->getData()->data->id);
        if ($created) {
            $pack->forceFill(['created_by_role' => 'admin', 'created_by_id' => $request->user()->id])->save();
        }
        try {
            $pack->seller?->notify(new AdminChangedSellerOffer('pack', $created, $pack->name));
        } catch (\Throwable $e) {
            Log::warning('[Offers] seller notification failed: ' . $e->getMessage());
        }
        return $response;
    }
}
