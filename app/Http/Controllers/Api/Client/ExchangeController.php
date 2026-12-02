<?php

namespace App\Http\Controllers\Api\Client;

use App\Http\Controllers\Controller;
use App\Http\Requests\Exchanges\ChoiceRequest;
use App\Http\Requests\Exchanges\QuoteRequest;
use App\Http\Requests\Exchanges\StoreExchangeRequest;
use App\Http\Resources\Buyer\BuyerComplaintResource;
use App\Models\Complaint;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Services\Exchanges\ExchangeCatalog;
use App\Services\Exchanges\ExchangeException;
use App\Services\Exchanges\ExchangePresenter;
use App\Services\Exchanges\ExchangeService;
use App\Services\Exchanges\ExchangeSettings;
use App\Services\Returns\ReturnPolicy;
use App\Services\Returns\ReturnPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * The client's side of a smart exchange (guest: same paths under /guest, see
 * GuestExchangeController). Following and cancelling use the complaint
 * endpoints: an exchange is a complaint.
 *
 *   GET  /api/client/exchanges/items?order_id=   the order's lines: exchangeable or why not
 *   GET  /api/client/exchanges/suggestions       what a line can become
 *   POST /api/client/exchanges/quote             the summary: difference, fee, total
 *   POST /api/client/exchanges                   confirm (multipart)
 */
class ExchangeController extends Controller
{
    public function __construct(
        protected ExchangeCatalog $catalog,
        protected ExchangeService $exchanges,
        protected ExchangeSettings $settings,
    ) {}

    public function items(Request $request)
    {
        $request->validate(['order_id' => 'required|integer']);
        $order = $this->order($request, (int) $request->query('order_id', $request->input('order_id')));
        $settings = $this->settings->all();
        $policy = app(ReturnPolicy::class);

        $lines = OrderItem::where('order_id', $order->id)->with(['sellerOrder', 'product', 'variant'])->orderBy('id')->get();
        $markers = ExchangePresenter::markers($lines->pluck('id')->all());

        $items = $lines->map(function (OrderItem $line) use ($markers) {
            $check = $this->catalog->eligibility($line);
            $ctx = $this->catalog->contextFor($line, 1, 'changed_mind');
            return [
                'order_item_id'  => $line->id,
                'name'           => $line->product_name,
                'variant'        => $line->displayVariantLabel(),
                'image_url'      => $line->displayImageUrl(),
                'quantity'       => (int) $line->quantity,
                'paid_unit_price' => $ctx['reference']['paid_m'] / 1000,
                'eligible'       => $check['eligible'],
                'reason'         => $check['code'] ? __("exchange.errors.{$check['code']}") : null,
                'reason_code'    => $check['code'],
                'max_quantity'   => $check['max_quantity'],
                'window_ends_at' => optional($check['window_ends_at'])->toIso8601String(),
                'exchange'       => $markers[$line->id] ?? null,
            ];
        })->values();

        return response()->json(['success' => true, 'data' => [
            'enabled'      => $settings['enabled'],
            'order_id'     => $order->id,
            'order_number' => $order->order_number,
            'window_hours' => $settings['window_hours'],
            'exchange_fee' => $settings['client_fee'],
            'waive_fee_seller_fault' => $settings['waive_fee_seller_fault'],
            'reasons'      => [
                'client'       => array_values(array_intersect(ExchangeCatalog::OFFERED, ExchangeCatalog::CLIENT_REASONS)),
                'seller_fault' => array_values(array_intersect(ExchangeCatalog::OFFERED, ExchangeCatalog::SELLER_FAULT_REASONS)),
            ],
            'min_photos'   => $policy->enabled() ? ReturnPolicy::MIN_PHOTOS : 1,
            'max_photos'   => $policy->enabled() ? ReturnPolicy::MAX_PHOTOS : 5,
            'items'        => $items,
        ]]);
    }

    public function suggestions(ChoiceRequest $request)
    {
        $d = $request->validated();
        $ctx = $this->catalog->context($this->order($request, (int) $d['order_id']), (int) $d['order_item_id'], (int) $d['quantity'], $d['complaint_type']);
        $line = $ctx['line'];

        $data = $this->catalog->suggestions($ctx, $d['search'] ?? null, isset($d['category_id']) ? (int) $d['category_id'] : null, (int) ($d['page'] ?? 1));
        $settings = $this->settings->all();
        $waived = $ctx['reason_type'] === 'seller_fault' && $settings['waive_fee_seller_fault'];

        return response()->json(['success' => true, 'data' => $data + [
            'item' => [
                'order_item_id' => $line->id, 'name' => $line->product_name, 'variant' => $line->displayVariantLabel(),
                'image_url' => $line->displayImageUrl(), 'paid_unit_price' => $ctx['reference']['paid_m'] / 1000,
                'quantity' => $ctx['quantity'],
            ],
            'exchange_fee' => $waived ? 0.0 : $settings['client_fee'],
            'fee_waived'   => $waived,
            // What else the client can do when nothing fits (the refund keeps its own rules)
            'refund_possible' => $this->refundPossible($line, $d['complaint_type']),
        ]]);
    }

    public function quote(QuoteRequest $request)
    {
        $d = $request->validated();
        $quote = $this->exchanges->quote(
            $this->order($request, (int) $d['order_id']), (int) $d['order_item_id'], (int) $d['quantity'], $d['complaint_type'],
            (int) $d['new_product_id'], !empty($d['new_variant_id']) ? (int) $d['new_variant_id'] : null
        );

        return response()->json(['success' => true, 'data' => $quote]);
    }

    public function store(StoreExchangeRequest $request)
    {
        $d = $request->validated();
        $order = $this->order($request, (int) $d['order_id']);
        $c = $this->exchanges->create($this->client($request), $order, $d, array_values($request->file('images')));

        $c->load(['order:id,order_number,total_amount,status,return_status,payment_method,created_at', 'events', 'exchange']);
        Complaint::withItemSnapshots($c);

        return response()->json([
            'success' => true,
            'message' => __('exchange.messages.submitted'),
            'data'    => (new BuyerComplaintResource(ReturnPresenter::forClient($c)))->resolve($request),
        ], 201);
    }

    protected function order(Request $request, int $id): Order
    {
        $order = $this->ownedOrders($request)->whereKey($id)->first();
        if (!$order) {
            throw new ExchangeException(__('messages.complaint.order_not_found'), 'item_not_found');
        }
        return $order;
    }

    protected function ownedOrders(Request $request): Builder
    {
        return Order::where('user_id', $request->user()->id);
    }

    protected function client(Request $request): ?User
    {
        return $request->user();
    }

    /** Under the exchange-first policy a refund is only open for some reasons; else always. */
    private function refundPossible(OrderItem $line, string $type): bool
    {
        $policy = app(ReturnPolicy::class);
        if (!$policy->enabled()) {
            return true;
        }
        $line->loadMissing(['product.variants.attributeOptions.attribute']);
        $reason = $type === 'not_as_described' ? 'wrong_product' : ($type === 'prefer_other_color' ? 'doesnt_fit' : $type);
        return (bool) ($policy->optionsForLines(collect([$line]))[$reason]['refund_allowed'] ?? false);
    }
}
