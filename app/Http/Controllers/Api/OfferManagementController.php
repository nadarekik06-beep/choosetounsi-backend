<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\QuantityOffer;
use App\Models\User;
use App\Notifications\Offers\AdminChangedSellerOffer;
use App\Services\Offers\OfferManager;
use App\Services\Offers\QuantityOfferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Quantity offers, managed by the seller (own products only) or by an admin
 * (any seller). Same validation and same amounts for both.
 */
abstract class OfferManagementController extends Controller
{
    public function __construct(protected QuantityOfferService $offers, protected OfferManager $manager) {}

    /** The only seller this request may touch, null = any (admin). */
    abstract protected function ownerId(Request $request): ?int;

    abstract protected function role(): string;

    public function index(Request $request)
    {
        $now = now();
        $query = QuantityOffer::with(['tiers', 'product.primaryImage', 'seller:id,name'])
            ->when($this->ownerId($request), fn ($q, $id) => $q->where('seller_id', $id))
            ->when(!$this->ownerId($request) && $request->filled('seller_id'), fn ($q) => $q->where('seller_id', (int) $request->seller_id))
            ->when($request->filled('search'), fn ($q) => $q->whereHas('product', fn ($p) => $p->where('name', 'like', '%' . $request->search . '%')));

        match ($request->input('status')) {
            'active'    => $query->liveAt($now),
            'paused'    => $query->where('is_active', false)->whereNull('disabled_by_admin_at'),
            'disabled'  => $query->whereNotNull('disabled_by_admin_at'),
            'ended'     => $query->where('ends_at', '<=', $now),
            'scheduled' => $query->where('starts_at', '>', $now),
            default     => null,
        };
        $page = $query->orderByDesc('id')->paginate(min(100, max(1, (int) $request->input('per_page', 20))));
        $page->setCollection(collect($this->manager->rows($page->getCollection())));

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function show(Request $request, int $id)
    {
        return $this->respond($this->find($request, $id));
    }

    /** Read only: what the form shows for one product (normal price, shortcuts, current prices). */
    public function form(Request $request)
    {
        $product = $this->product($request);
        $offer = $request->filled('offer_id') ? $this->find($request, (int) $request->offer_id) : null;
        abort_if($offer && $offer->product_id !== $product->id, 404);

        return response()->json(['success' => true, 'data' => $this->manager->formData($product, $offer)]);
    }

    /** Read only: the tiers of a draft, with commission and "you receive". */
    public function preview(Request $request)
    {
        $product = $this->product($request);
        return response()->json(['success' => true, 'data' => $this->manager->preview($product, $this->input($request))]);
    }

    public function store(Request $request)
    {
        $offer = $this->offers->save($this->product($request), $this->input($request), $this->role(), $request->user()->id);
        $this->notify($offer, true);
        return $this->respond($offer, 201);
    }

    public function update(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $product = Product::findOrFail($offer->product_id);
        // Dates and the switch keep their value when the form does not send them
        $data = $this->input($request) + [
            'starts_at' => $offer->starts_at, 'ends_at' => $offer->ends_at, 'is_active' => $offer->is_active,
        ];
        $offer = $this->offers->save($product, $data, $this->role(), $request->user()->id, $offer);
        $this->notify($offer, false);
        return $this->respond($offer);
    }

    /** Pause / resume. */
    public function toggle(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        if (!$offer->is_active) {
            $this->offers->assertNoOverlap($offer->product_id, $offer->id, $offer->starts_at, $offer->ends_at);
        }
        $offer->update(['is_active' => !$offer->is_active]);
        $this->notify($offer, false);
        return $this->respond($offer);
    }

    public function destroy(Request $request, int $id)
    {
        $offer = $this->find($request, $id);
        $this->notify($offer, false);
        $offer->delete();   // orders keep their own frozen copy
        return response()->json(['success' => true]);
    }

    protected function find(Request $request, int $id): QuantityOffer
    {
        return QuantityOffer::with(['tiers', 'product.primaryImage', 'seller:id,name'])
            ->when($this->ownerId($request), fn ($q, $owner) => $q->where('seller_id', $owner))
            ->findOrFail($id);
    }

    /** The product asked for, which must belong to the seller concerned. */
    private function product(Request $request): Product
    {
        $request->validate(['product_id' => 'required|integer', 'seller_id' => 'nullable|integer']);
        $owner = $this->ownerId($request);
        $sellerId = $owner ?? (int) $request->validate(['seller_id' => 'required|integer'])['seller_id'];
        if (!User::whereKey($sellerId)->where('role', 'seller')->exists()) {
            abort(422, 'Unknown seller.');
        }
        $product = Product::whereKey((int) $request->product_id)->where('seller_id', $sellerId)->first();
        if (!$product) {
            abort(response()->json(['success' => false, 'message' => __('seller.common.products_not_owned')], 403));
        }
        return $product;
    }

    private function input(Request $request): array
    {
        $request->validate([
            'preset' => 'required|string', 'percent' => 'nullable|numeric', 'tiers' => 'nullable|array|max:' . (QuantityOffer::MAX_QUANTITY - 1),
            'tiers.*.quantity' => 'required|integer|distinct|between:2,' . QuantityOffer::MAX_QUANTITY, 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date',
            'is_active' => 'nullable',
        ]);
        return array_filter($request->only(['preset', 'percent', 'tiers']), fn ($v) => $v !== null)
            + ($request->has('starts_at') ? ['starts_at' => $request->input('starts_at')] : [])
            + ($request->has('ends_at') ? ['ends_at' => $request->input('ends_at')] : [])
            + ($request->has('is_active') ? ['is_active' => $request->input('is_active')] : []);
    }

    private function notify(QuantityOffer $offer, bool $created): void
    {
        if ($this->role() !== 'admin') return;
        try {
            $offer->seller?->notify(new AdminChangedSellerOffer('offer', $created, (string) $offer->product?->name));
        } catch (\Throwable $e) {
            Log::warning('[Offers] seller notification failed: ' . $e->getMessage());
        }
    }

    protected function respond(QuantityOffer $offer, int $status = 200)
    {
        $offer->load('tiers', 'product.primaryImage', 'seller:id,name');
        return response()->json(['success' => true, 'data' => $this->manager->rows([$offer])[0]], $status);
    }
}
