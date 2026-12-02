<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Complaint;
use App\Models\ExchangeRequest;
use App\Services\Exchanges\ExchangeCatalog;
use App\Services\Exchanges\ExchangePresenter;
use App\Services\Exchanges\ExchangeService;
use App\Services\Exchanges\ExchangeSettings;
use App\Services\Intigo\ExchangeSender;
use App\Services\Returns\ReturnService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Admin side of the smart exchanges (role:admin route group). {id} is the
 * complaint id. The PDF slip is the complaint's: /admin/complaints/{id}/return-slip.
 */
class AdminExchangeController extends Controller
{
    public function __construct(private ExchangeService $exchanges, private ReturnService $returns) {}

    private function find($id): Complaint
    {
        return Complaint::where('exchange_flow', ExchangeService::FLOW)->findOrFail($id);
    }

    public function stats()
    {
        $counts = Complaint::where('exchange_flow', ExchangeService::FLOW)->selectRaw('status, COUNT(*) as n')->groupBy('status')->pluck('n', 'status');
        $byStage = [];
        foreach ($counts as $status => $n) {
            $byStage[ExchangePresenter::stage($status)] = (int) $n;
        }
        return response()->json(['success' => true, 'data' => [
            'total'    => (int) $counts->sum(),
            'by_stage' => (object) $byStage,
            'overdue'  => count($this->overdueIds()),
            'to_send'  => Complaint::where('exchange_flow', ExchangeService::FLOW)->where('status', Complaint::STATUS_EXCHANGE_PREPARING)
                ->whereIn('exchange_sync_status', [Complaint::EXCHANGE_MANUAL, Complaint::EXCHANGE_SEND_FAILED, Complaint::EXCHANGE_NEEDS_CHECK])->count(),
            'seller_problems' => ExchangeRequest::whereNotNull('seller_problem_at')
                ->whereHas('complaint', fn ($q) => $q->whereIn('status', [Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING]))->count(),
        ]]);
    }

    /** @return int[] */
    private function overdueIds(): array
    {
        return Complaint::where('exchange_flow', ExchangeService::FLOW)
            ->whereIn('status', array_keys(config('exchanges.overdue_hours')))
            ->with('events')->get()
            ->filter(fn ($c) => ExchangePresenter::overdue($c, ExchangePresenter::since($c, $c->events)))
            ->pluck('id')->all();
    }

    public function index(Request $request)
    {
        $request->validate(['stage' => 'nullable|string|max:30', 'q' => 'nullable|string|max:80', 'seller_fault' => 'nullable|boolean', 'overdue' => 'nullable|boolean', 'per_page' => 'nullable|integer|min:1|max:100']);
        $query = Complaint::where('exchange_flow', ExchangeService::FLOW)
            ->with(['exchange', 'events', 'order', 'user:id,name,email', 'seller:id,name', 'seller.sellerApplication']);

        if ($request->filled('stage') && ($status = ExchangePresenter::statusOf($request->stage))) {
            $query->where('status', $status);
        }
        if ($request->boolean('seller_fault')) {
            $query->whereHas('exchange', fn ($x) => $x->where('reason_type', ExchangeRequest::REASON_SELLER_FAULT));
        }
        if ($request->boolean('overdue')) {
            $query->whereIn('id', $this->overdueIds());
        }
        if ($request->filled('q')) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim($request->q)) . '%';
            $query->where(fn ($w) => $w->where('reference', 'like', $like)
                ->orWhereHas('order', fn ($o) => $o->where('order_number', 'like', $like)->orWhere('guest_name', 'like', $like)
                    ->orWhere('recipient_name', 'like', $like)->orWhere('phone', 'like', $like))
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)->orWhere('email', 'like', $like))
                ->orWhereHas('seller', fn ($u) => $u->where('name', 'like', $like))
                ->orWhereHas('seller.sellerApplication', fn ($a) => $a->where('business_name', 'like', $like)));
        }

        $page = $query->orderByDesc('id')->paginate((int) $request->query('per_page', 20));
        $page->getCollection()->transform(fn ($c) => ExchangePresenter::adminRow($c));

        return response()->json(['success' => true, 'data' => $page]);
    }

    public function show($id)
    {
        return $this->respond($this->find($id));
    }

    public function approve(Request $request, $id)
    {
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        return $this->respond($this->exchanges->approve($this->find($id), $request->user(), $d['note'] ?? null), 'Exchange approved, the new item is reserved. The seller was asked to prepare it.');
    }

    public function reject(Request $request, $id)
    {
        $d = $request->validate(['reason' => 'required|string|min:5|max:500']);
        return $this->respond($this->exchanges->reject($this->find($id), $request->user(), $d['reason']), 'Exchange rejected.');
    }

    public function cancel(Request $request, $id)
    {
        $d = $request->validate(['reason' => 'required|string|min:5|max:500']);
        return $this->respond($this->exchanges->adminCancel($this->find($id), $request->user(), $d['reason']), 'Exchange cancelled.');
    }

    public function fee(Request $request, $id)
    {
        $d = $request->validate(['client_fee' => ['required', 'numeric', 'min:0', 'max:500'], 'note' => 'required|string|min:3|max:500']);
        return $this->respond($this->exchanges->updateFee($this->find($id), $request->user(), (string) $d['client_fee'], $d['note']), 'Client fee updated.');
    }

    /** The same eligible list the client saw, for changing the replacement. */
    public function suggestions(Request $request, ExchangeCatalog $catalog, $id)
    {
        $request->validate(['search' => 'nullable|string|max:80', 'category_id' => 'nullable|integer', 'page' => 'nullable|integer|min:1']);
        $c = $this->find($id);
        $ctx = $catalog->contextFor($c->exchange->orderItem, $c->exchange->quantity, $c->complaint_type);
        return response()->json(['success' => true, 'data' => $catalog->suggestions($ctx, $request->query('search'), $request->query('category_id') ? (int) $request->query('category_id') : null, (int) $request->query('page', 1))]);
    }

    public function replacement(Request $request, $id)
    {
        $d = $request->validate(['new_product_id' => 'required|integer', 'new_variant_id' => 'nullable|integer', 'note' => 'nullable|string|max:500']);
        $c = $this->exchanges->changeReplacement($this->find($id), $request->user(), (int) $d['new_product_id'],
            !empty($d['new_variant_id']) ? (int) $d['new_variant_id'] : null, $d['note'] ?? null);
        return $this->respond($c, 'Replacement changed.');
    }

    /** Book the parcel again (after a fix). */
    public function retry(Request $request, ExchangeSender $sender, $id)
    {
        $c = $this->find($id);
        abort_unless($c->status === Complaint::STATUS_EXCHANGE_PREPARING, 422, 'Only a prepared exchange waits for its parcel.');
        $r = $sender->book($c, $request->user());
        $ok = $r['result'] === Complaint::EXCHANGE_SENT;

        return response()->json(['success' => $ok, 'result' => $r['result'], 'message' => $r['message'], 'data' => ExchangePresenter::admin($c->fresh())], $ok ? 200 : 422);
    }

    /** Booked by hand (or checked in Intigo): paste its tracking number. */
    public function nid(Request $request, $id)
    {
        $d = $request->validate(['nid' => 'required|string|max:32']);
        $c = $this->find($id);
        $c = $this->returns->exchangeShipped($c, $request->user(), 'admin', $d['nid'], 'manual');
        return $this->respond($c, 'Parcel linked.');
    }

    public function delivered(Request $request, $id)
    {
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        return $this->respond($this->exchanges->delivered($this->find($id), $request->user(), 'admin', $d['note'] ?? null), 'Marked exchanged.');
    }

    public function failed(Request $request, $id)
    {
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        return $this->respond($this->exchanges->failed($this->find($id), $request->user(), 'admin', $d['note'] ?? null), 'Marked failed; the reserved stock is back.');
    }

    public function retryFailed(Request $request, $id)
    {
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        return $this->respond($this->exchanges->retryFailed($this->find($id), $request->user(), $d['note'] ?? null), 'Reopened: the seller prepares a new parcel.');
    }

    public function returned(Request $request, $id)
    {
        $d = $request->validate(['restock' => 'nullable|boolean', 'note' => 'nullable|string|max:500']);
        $c = $this->exchanges->oldItemReturned($this->find($id), $request->user(), 'admin',
            array_key_exists('restock', $d) && $d['restock'] !== null ? (bool) $d['restock'] : null, $d['note'] ?? null);
        return $this->respond($c, 'Old item marked as back at the seller.');
    }

    public function complete(Request $request, $id)
    {
        $d = $request->validate(['note' => 'nullable|string|max:500']);
        return $this->respond($this->exchanges->complete($this->find($id), $request->user(), $d['note'] ?? null), 'Exchange completed.');
    }

    /** The delivery company's slip, attached by hand: the seller downloads it. */
    public function uploadSlip(Request $request, $id)
    {
        $request->validate(['file' => 'required|file|mimes:pdf,jpg,jpeg,png,webp|max:5120', 'share_with_seller' => 'nullable|boolean']);
        $c = $this->find($id);
        abort_unless(ExchangePresenter::adminActions($c)['upload_slip'], 422, 'A slip can only be attached while the exchange parcel is being handled.');
        $x = $c->exchange;
        $old = $x->slip_path;
        $hadShared = $old !== null && $x->slip_shared;
        // The seller ships the parcel with it, like a normal order's bordereau: shared unless unticked
        $share = $request->boolean('share_with_seller', true);
        $x->update(['slip_path' => $request->file('file')->store('exchange-slips', 'private'), 'slip_uploaded_at' => now(),
            'slip_shared' => $share]);
        if ($old) Storage::disk('private')->delete($old);
        $this->returns->event($c, 'exchange_slip_uploaded', $request->user(), 'admin', null);
        if ($share) {
            $this->exchanges->notifySlip($c->fresh(['exchange']), $hadShared);
        }
        return $this->respond($c, 'Slip attached.');
    }

    public function downloadSlip($id)
    {
        $path = $this->find($id)->exchange->slip_path;
        abort_unless($path && Storage::disk('private')->exists($path), 404);
        return Storage::disk('private')->response($path);
    }

    public function whatsappSent(Request $request, $id)
    {
        $c = $this->find($id);
        $c->exchange->update(['whatsapp_sent_at' => now(), 'whatsapp_count' => $c->exchange->whatsapp_count + 1]);
        $this->returns->event($c, 'exchange_whatsapp_sent', $request->user(), 'admin', null);
        return $this->respond($c);
    }

    public function settings(ExchangeSettings $settings)
    {
        return response()->json(['success' => true, 'data' => $settings->all()]);
    }

    public function updateSettings(Request $request, ExchangeSettings $settings)
    {
        $data = $request->validate([
            'enabled'                => 'sometimes|boolean',
            'client_fee'             => 'sometimes|numeric|min:0|max:500',
            'intigo_cost'            => 'sometimes|numeric|min:0|max:500',
            'waive_fee_seller_fault' => 'sometimes|boolean',
            'window_hours'           => 'sometimes|integer|min:1|max:720',
        ]);
        return response()->json(['success' => true, 'message' => 'Exchange settings saved. Existing requests keep their amounts.', 'data' => $settings->update($data, $request->user()->id)]);
    }

    private function respond(Complaint $c, ?string $message = null)
    {
        return response()->json(['success' => true, 'message' => $message, 'data' => ExchangePresenter::admin($c->fresh())]);
    }
}
