<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\DealsCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DealsController extends Controller
{
    public function __construct(private DealsCatalog $deals) {}

    /**
     * GET /api/offers/products?seller_id=   (public)
     * A store's products with a quantity offer the client can use now.
     */
    public function offerProducts(Request $request, \App\Services\Offers\OfferListing $listing): JsonResponse
    {
        $data = $request->validate(['seller_id' => 'required|integer|min:1']);
        return response()->json([
            'success' => true,
            'data'    => $this->deals->offerProducts($listing->cards((int) $data['seller_id'])),
        ]);
    }

    /**
     * GET /api/deals   (public; a bearer token adds the shopper's interests)
     *
     * { success, data: {
     *     products: [card + deal{promotion_id, is_flash_sale, ends_at, flash_stock, flash_remaining}|null
     *                     + coupon{discount_type, discount_value, min_order_amount}|null
     *                     + quantity_offer{offer_id, quantity, total, savings, from}|null],
     *     packs:    [pack card],
     *     interest_category_ids: [int]   // [] for guests / no history
     * } }
     */
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data'    => [
                'products'              => $this->deals->withQuantityOffers($this->deals->products()),
                'packs'                 => $this->deals->packs(),
                'interest_category_ids' => $this->deals->interestCategoryIds($request->user('sanctum')),
            ],
        ]);
    }
}
