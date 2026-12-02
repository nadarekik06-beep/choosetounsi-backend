<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use App\Services\Returns\ReturnPresenter;
use App\Services\Returns\ReturnService;
use App\Support\SellerClientView;
use Illuminate\Http\Request;

/**
 * Returns on the seller's sales (owner only: forSeller scope everywhere).
 *
 *   GET   /api/seller/complaints[/stats|/{id}]
 *   PATCH /api/seller/complaints/{id}/note      note to the client (status unchanged)
 *   PATCH /api/seller/complaints/{id}/approve   accept → the admin validates
 *   PATCH /api/seller/complaints/{id}/reject    refuse with a reason → the client may escalate
 *   PATCH /api/seller/complaints/{id}/receive   parcel back: condition per item (restock)
 */
class SellerComplaintController extends Controller
{
    public function __construct(private ReturnService $returns) {}

    public function stats(Request $request)
    {
        $sellerId = $request->user()->id;
        // Smart exchanges have their own page (/seller/exchanges)
        $counts = Complaint::forSeller($sellerId)->whereNull('exchange_flow')->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $n = fn(array $s) => (int) collect($s)->sum(fn($k) => $counts[$k] ?? 0);

        return response()->json([
            'success' => true,
            'data' => [
                'total'          => (int) $counts->sum(),
                'by_status'      => $counts,
                // To answer, or a parcel to confirm (return picked up, old item of an exchange)
                // (+ v2: received returns still to inspect)
                'needs_action'   => $n([Complaint::STATUS_REQUESTED, Complaint::STATUS_PICKED_UP, Complaint::STATUS_EXCHANGED])
                    + Complaint::forSeller($sellerId)->where('policy_version', 2)->where('status', Complaint::STATUS_RETURNED_TO_SELLER)->whereNull('inspection_result')->count(),
                'requested'      => $n([Complaint::STATUS_REQUESTED]),
                'in_progress'    => $n([Complaint::STATUS_SELLER_ACCEPTED, Complaint::STATUS_ESCALATED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_PICKUP_SCHEDULED, Complaint::STATUS_PICKED_UP, Complaint::STATUS_RETURNED_TO_SELLER,
                    Complaint::STATUS_EXCHANGE_IN_TRANSIT, Complaint::STATUS_EXCHANGED, Complaint::STATUS_EXCHANGE_FAILED]),
                'refunded'       => $n([Complaint::STATUS_REFUNDED]),
                'exchanged'      => $n([Complaint::STATUS_EXCHANGE_COMPLETED]),
                'old_item_to_confirm' => $n([Complaint::STATUS_EXCHANGED]),
                'refused'        => $n([Complaint::STATUS_SELLER_REJECTED, Complaint::STATUS_REJECTED]),
            ],
        ]);
    }

    public function index(Request $request)
    {
        $query = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')
            ->with(['order:id,order_number,total_amount,status,return_status']);

        if ($request->filled('status'))    $query->whereIn('status', explode(',', $request->status));
        if ($request->filled('from_date')) $query->whereDate('created_at', '>=', $request->from_date);
        if ($request->filled('to_date'))   $query->whereDate('created_at', '<=', $request->to_date);

        $complaints = $query->orderByDesc('created_at')->paginate((int) $request->query('per_page', 12));
        Complaint::withItemSnapshots($complaints);
        $complaints->getCollection()->each(fn ($c) => SellerClientView::apply($c));

        return response()->json(['success' => true, 'data' => $complaints]);
    }

    public function show(Request $request, $id)
    {
        // Smart exchanges only through /seller/exchanges: this payload carries the buyer's contact
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')
            ->with(['refundTask'])
            ->findOrFail($id);

        Complaint::withItemSnapshots($complaint);
        // Returns policy v2: new reception flow (received → inspect) vs the old one-step reception
        $complaint->setAttribute('inspection_flow', $this->returns->inspectionFlow($complaint));

        return response()->json(['success' => true, 'data' => SellerClientView::apply(ReturnPresenter::forSeller($complaint))]);
    }

    public function addNote(Request $request, $id)
    {
        $request->validate(['seller_note' => 'required|string|min:10|max:1000']);

        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);
        if (!$complaint->sellerCanAct()) {
            return response()->json(['success' => false, 'message' => __('seller.complaint.locked')], 422);
        }

        $complaint->update(['seller_note' => $request->seller_note, 'reviewed_at' => now()]);
        $this->returns->event($complaint, 'seller_note', $request->user(), 'seller', $request->seller_note);

        // Client: "the shop answered, your request is being examined"
        $this->returns->notifyBuyer($complaint, 'seller_replied');

        return response()->json(['success' => true, 'message' => __('seller.complaint.note_submitted'), 'data' => SellerClientView::apply($complaint->fresh())]);
    }

    public function approve(Request $request, $id)
    {
        $request->validate(['seller_note' => 'nullable|string|max:1000']);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->sellerAccept($complaint, $request->user(), $request->seller_note);

        $message = $c->isExchange() && !$c->isLegacyExchange() ? __('seller.complaint.approved_exchange') : __('seller.complaint.approved');
        return response()->json(['success' => true, 'message' => $message, 'data' => SellerClientView::apply($c)]);
    }

    public function reject(Request $request, $id)
    {
        $request->validate([
            'rejection_reason' => 'required|string|min:10|max:1000',
            'seller_note'      => 'nullable|string|max:1000',
        ]);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->sellerReject($complaint, $request->user(), $request->rejection_reason, $request->seller_note);

        return response()->json(['success' => true, 'message' => __('seller.complaint.rejected'), 'data' => SellerClientView::apply($c)]);
    }

    /** The shop cannot do this exchange (v2): the client is told and may switch to a refund. */
    public function exchangeImpossible(Request $request, $id)
    {
        $request->validate(['reason' => 'required|string|min:10|max:500']);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->sellerMarkExchangeImpossible($complaint, $request->user(), $request->reason);

        return response()->json(['success' => true, 'message' => __('returns_policy.exchange_impossible_flagged'), 'data' => SellerClientView::apply($c)]);
    }

    /** « Colis retour reçu » (v2): starts the inspection clock. */
    public function received(Request $request, $id)
    {
        $request->validate(['note' => 'nullable|string|max:1000']);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->received($complaint, $request->user(), 'seller', $request->note);

        return response()->json(['success' => true, 'message' => __('seller.complaint.received'), 'data' => SellerClientView::apply($c)]);
    }

    /** Conforme / Non conforme (v2). Non conforme needs a comment and at least one photo. */
    public function inspect(Request $request, $id)
    {
        $request->validate([
            'result'   => 'required|in:conform,nonconform',
            'comment'  => 'nullable|string|max:1000',
            'photos'   => 'nullable|array|max:5',
            'photos.*' => 'image|mimes:jpeg,png,jpg,webp|max:5120',
        ]);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->inspect($complaint, $request->user(), 'seller', $request->result, $request->comment, array_values($request->file('photos') ?? []));

        return response()->json(['success' => true, 'message' => __('seller.complaint.received'), 'data' => SellerClientView::apply($c)]);
    }

    public function receive(Request $request, $id)
    {
        $request->validate([
            'conditions'   => 'required|array|min:1',
            'conditions.*' => 'required|in:resaleable,damaged',
            'note'         => 'nullable|string|max:1000',
        ]);
        $complaint = Complaint::forSeller($request->user()->id)->whereNull('exchange_flow')->findOrFail($id);

        $c = $this->returns->receive($complaint, $request->user(), 'seller', $request->conditions, $request->note);

        return response()->json(['success' => true, 'message' => __('seller.complaint.received'), 'data' => SellerClientView::apply($c)]);
    }
}
