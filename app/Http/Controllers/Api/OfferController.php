<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Offers\OfferBlocks;
use Illuminate\Http\Request;

/** Public: the offer cards of one product for the pieces chosen on the product page. */
class OfferController extends Controller
{
    public function __construct(private OfferBlocks $blocks) {}

    /** POST /api/products/{id}/offer { variant_id?, pieces?: [{variant_id, quantity}] } */
    public function show(Request $request, int $id)
    {
        $data = $request->validate([
            'variant_id'          => 'nullable|integer',
            'quantity'            => 'nullable|integer|min:1|max:100',
            'pieces'              => 'nullable|array|max:100',
            'pieces.*.variant_id' => 'nullable|integer',
            'pieces.*.quantity'   => 'required|integer|min:1|max:100',
        ]);
        $product = Product::where('id', $id)->available()->first();
        if (!$product) {
            return response()->json(['success' => false, 'message' => __('messages.not_found.product')], 404);
        }
        $current = [];
        foreach ($data['pieces'] ?? [['variant_id' => $data['variant_id'] ?? null, 'quantity' => $data['quantity'] ?? 1]] as $piece) {
            $key = (int) ($piece['variant_id'] ?? 0);
            $current[$key] = min(100, ($current[$key] ?? 0) + (int) $piece['quantity']);
        }

        return response()->json([
            'success' => true,
            'data'    => $this->blocks->forProduct($product, $current, isset($data['variant_id']) ? (int) $data['variant_id'] : null),
        ]);
    }
}
