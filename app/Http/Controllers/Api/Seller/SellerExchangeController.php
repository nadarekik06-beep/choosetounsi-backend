<?php

namespace App\Http\Controllers\Api\Seller;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use App\Services\Exchanges\ExchangePresenter;
use App\Services\Exchanges\ExchangeService;
use App\Services\Orders\DeliveryDocumentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The seller's own exchanges (owner only).
 *
 *   GET  /api/seller/exchanges[?stage=]     list + counts
 *   GET  /api/seller/exchanges/{id}         item to prepare, item coming back, timeline
 *   POST /api/seller/exchanges/{id}/prepared  after the admin approval only
 *   POST /api/seller/exchanges/{id}/problem   e.g. the new item is no longer available
 *   POST /api/seller/exchanges/{id}/returned  the old item is back
 *   GET  /api/seller/exchanges/{id}/slip      the exchange slip PDF without any client details,
 *                                             or the slip the admin attached AND chose to share
 *
 * Privacy: nothing here carries the client's name, phone or address.
 */
class SellerExchangeController extends Controller
{
    public function __construct(private ExchangeService $exchanges) {}

    private function mine(Request $request)
    {
        return Complaint::forSeller($request->user()->id)->where('exchange_flow', ExchangeService::FLOW);
    }

    public function index(Request $request)
    {
        $request->validate(['stage' => 'nullable|string|max:30']);
        $query = $this->mine($request)->with(['exchange', 'order']);
        if ($request->filled('stage') && ($status = ExchangePresenter::statusOf($request->stage))) {
            $query->where('status', $status);
        }
        $page = $query->orderByDesc('id')->paginate(20);
        $page->getCollection()->transform(fn ($c) => ExchangePresenter::seller($c));

        $counts = $this->mine($request)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        return response()->json(['success' => true, 'data' => $page, 'counts' => [
            'total'       => (int) $counts->sum(),
            'to_prepare'  => (int) ($counts[Complaint::STATUS_ADMIN_APPROVED] ?? 0),
            'to_confirm'  => (int) ($counts[Complaint::STATUS_EXCHANGED] ?? 0),
            'waiting'     => (int) ($counts[Complaint::STATUS_REQUESTED] ?? 0),
        ]]);
    }

    public function show(Request $request, $id)
    {
        return $this->respond($this->mine($request)->findOrFail($id));
    }

    public function prepared(Request $request, $id)
    {
        $c = $this->exchanges->sellerPrepared($this->mine($request)->findOrFail($id), $request->user());
        return $this->respond($c, __('exchange.messages.prepared'));
    }

    public function problem(Request $request, $id)
    {
        $data = $request->validate(['note' => 'required|string|min:5|max:500']);
        $c = $this->exchanges->sellerProblem($this->mine($request)->findOrFail($id), $request->user(), $data['note']);
        return $this->respond($c, __('exchange.messages.problem_sent'));
    }

    public function returned(Request $request, $id)
    {
        $data = $request->validate(['condition' => 'nullable|in:resaleable,damaged', 'note' => 'nullable|string|max:500']);
        $complaint = $this->mine($request)->findOrFail($id);
        // A defective item is never put back on the shelf here; otherwise the seller's word on its condition
        $restock = isset($data['condition']) ? $data['condition'] === 'resaleable' : null;
        $c = $this->exchanges->oldItemReturned($complaint, $request->user(), 'seller', $restock, $data['note'] ?? null);
        return $this->respond($c, __('exchange.messages.returned'));
    }

    public function slip(Request $request, DeliveryDocumentService $documents, $id)
    {
        $c = $this->mine($request)->findOrFail($id);
        abort_unless(ExchangePresenter::seller($c)['slip_available'], 422, __('exchange.messages.no_slip'));

        $path = $c->exchange->slip_shared ? $c->exchange->slip_path : null;
        if ($path && Storage::disk('private')->exists($path)) {
            return Storage::disk('private')->response($path, "CT-{$c->reference}." . pathinfo($path, PATHINFO_EXTENSION));
        }
        return response($documents->returnSlipPdf($c, true), 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"CT-{$c->reference}-exchange-slip.pdf\"",
        ]);
    }

    private function respond(Complaint $c, ?string $message = null)
    {
        $c = $c->fresh(['exchange', 'order']);
        return response()->json(['success' => true, 'message' => $message, 'data' => ExchangePresenter::seller($c, true)]);
    }
}
