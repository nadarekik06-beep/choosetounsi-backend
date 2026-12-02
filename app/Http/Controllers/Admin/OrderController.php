<?php

namespace App\Http\Controllers\Admin;

use App\Helpers\PlatformUser;
use App\Exceptions\InsufficientStock;
use App\Http\Controllers\Controller;
use App\Http\Resources\Admin\OrderExportResource;
use App\Http\Resources\Admin\SellerPickupResource;
use App\Http\Resources\Admin\ShippingAddressResource;
use App\Models\Order;
use App\Models\OrderExport;
use App\Models\SellerApplication;
use App\Services\Orders\DeliveryDocumentService;
use App\Services\Orders\IllegalTransition;
use App\Services\Orders\OrderStock;
use App\Services\Orders\ParcelStatus;
use App\Services\Orders\BuyerOrderNotifier;
use App\Services\Orders\SellerOrderNotifier;
use App\Support\SellerPickup;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class OrderController extends Controller
{
    /**
     * GET /api/admin/orders
     */
    public function index(Request $request)
    {
        $query = Order::with([
            'user:id,name,email',
            'sellerOrders:id,order_id,seller_id,status,subtotal,coupon_code,discount_amount,delivery_fee,delivery_mode,delivery_fee_charged,delivery_cost,prepared_at,intigo_nid,intigo_sync_status,intigo_error,bordereau_first_downloaded_at,bordereau_last_downloaded_at,bordereau_download_count,bordereau_source,bordereau_path,bordereau_upload_id,bordereau_uploaded_at,bordereau_uploaded_by,bordereau_original_name,bordereau_seller_notified_at,bordereau_notify_error',
            'sellerOrders.seller:id,name',
            'sellerOrders.seller.sellerApplication', 'sellerOrders.seller.pickupAddress.zone', // pickup completeness → export readiness
        ])
            ->withMax(['exports as slips_exported_at' => fn($q) => $q->whereIn('type', OrderExport::SLIP_TYPES)], 'created_at');

        // Confirmed orders whose slips were never exported: the courier hand-off queue.
        if ($request->boolean('needs_slips')) {
            $query->where('status', 'confirmed')
                  ->whereDoesntHave('exports', fn($q) => $q->whereIn('type', OrderExport::SLIP_TYPES));
        }

        // A parcel the seller prepared, sent to Intigo, whose bordereau was never printed: chase the seller
        if ($request->query('bordereau') === 'not_printed') {
            $query->whereHas('sellerOrders', fn($q) => $q
                ->where('status', 'confirmed')
                ->whereNotNull('prepared_at')
                ->whereNotNull('intigo_nid')
                ->where(fn($q2) => $q2->whereNull('intigo_sync_status')->orWhere('intigo_sync_status', '!=', 'cancelled'))
                ->whereNull('bordereau_first_downloaded_at'));
        }
        // Prepared by the seller, no bordereau attached yet: upload it
        if ($request->query('bordereau') === 'missing') {
            $query->whereHas('sellerOrders', fn($q) => $q
                ->where('status', 'confirmed')
                ->whereNotNull('prepared_at')
                ->whereNull('bordereau_source'));
        }
        // Uploaded, the seller never opened it: chase the seller
        if ($request->query('bordereau') === 'uploaded_not_printed') {
            $query->whereHas('sellerOrders', fn($q) => $q
                ->whereIn('status', \App\Services\Intigo\BordereauUploads::STATUSES)
                ->where('bordereau_source', 'manual')
                ->whereNull('bordereau_first_downloaded_at'));
        }

        if ($s = $request->query('status')) {
            $s === 'partially_returned'
                ? $query->where('return_status', 'partial')->whereNotIn('status', ['cancelled', 'refunded'])
                : $query->where('status', $s);
        }
        if ($s = $request->query('search')) {
            $query->where(function ($q) use ($s) {
                $q->where('order_number', 'like', "%$s%")
                  ->orWhere('recipient_name', 'like', "%$s%")
                  ->orWhere('phone', 'like', "%$s%")
                  ->orWhere('guest_email', 'like', "%$s%")
                  ->orWhereHas('user', fn($q2) =>
                      $q2->where('name', 'like', "%$s%")
                         ->orWhere('email', 'like', "%$s%")
                  );
            });
        }
        if ($d = $request->query('date_from')) {
            $query->whereDate('created_at', '>=', $d);
        }
        if ($d = $request->query('date_to')) {
            $query->whereDate('created_at', '<=', $d);
        }
        if ($m = $request->query('payment_method')) {
            $query->where('payment_method', $m);
        }
        // Guest checkout: placed without an account / by a registered buyer
        $buyerType = $request->query('buyer_type');
        if ($buyerType === 'guest') {
            $query->where('is_guest', true);
        } elseif ($buyerType === 'registered') {
            $query->where('is_guest', false);
        }

        $sellerType     = $request->query('seller_type');
        $platformUserId = PlatformUser::id();

        if ($sellerType === 'platform' && $platformUserId) {
            $query->whereHas('sellerOrders', fn($q) =>
                $q->where('seller_id', $platformUserId)
            );
        } elseif ($sellerType === 'sellers' && $platformUserId) {
            $query->whereDoesntHave('sellerOrders', fn($q) =>
                $q->where('seller_id', $platformUserId)
            );
        }

        $orders = $query->orderByDesc('created_at')
            ->paginate((int) $request->query('per_page', 15));

        $documents = app(DeliveryDocumentService::class);

        $orders->getCollection()->transform(function ($order) use ($platformUserId, $documents) {
            // Same figure as the detail drawer: what the customer pays
            // (cancelled → 0 due, original amounts kept in original_amounts)
            $order->applyMoneySummary();

            $order->has_platform_items = $platformUserId
                ? $order->sellerOrders->contains('seller_id', $platformUserId)
                : false;

            // Lets the list disable bulk export with a reason, without opening each order.
            $order->setAttribute('address_status', ShippingAddressResource::make($order)->resolve()['status']);
            $order->setAttribute('export_issues', $documents->exportIssues($order));

            // List badges: "Prepared by seller" (prepared_at, the parcel stays confirmed) and Intigo send state
            $order->setAttribute('parcels_summary', $order->sellerOrders->map(fn ($so) => [
                'id'          => $so->id,
                'status'      => $so->status,
                'prepared_at' => $so->prepared_at,
                'intigo_nid'  => $so->intigo_nid,
                'intigo'      => \App\Http\Controllers\Admin\IntigoController::sendState($so),
                'bordereau'   => \App\Http\Controllers\Admin\IntigoController::bordereauSummary($so),
            ])->values());

            $order->unsetRelation('sellerOrders');
            $order->makeVisible('guest_email'); // admins see the guest's e-mail
            return $order;
        });

        return response()->json(['success' => true, 'data' => $orders]);
    }

    /**
     * GET /api/admin/orders/{id}
     */
    public function show($id)
    {
        $order = Order::with([
            'user:id,name,email',
            'items',
            'items.product:id,name,slug,is_platform_product,is_made_to_order,preparation_days',
            'items.product.primaryImage',
            'items.variant:id,product_id,sku',
            'items.variant.images',
            'items.variant.attributeOptions.attribute:id,slug,name,name_fr,name_ar,type',
            'sellerOrders' => fn($q) => $q->orderBy('id'),
            'sellerOrders.seller:id,name,email,phone,whatsapp_number,preferred_language,intigo_pickup_index,intigo_pickup_label',
            'sellerOrders.seller.sellerApplication', 'sellerOrders.seller.pickupAddress.zone',
            'exports' => fn($q) => $q->latest('created_at'),
            'exports.exporter:id,name',
        ])->findOrFail($id);

        $order->items->each(function ($item) {
            $item->resolved_image_url = $this->resolveItemImage($item);

            if ($item->variant && $item->variant->relationLoaded('attributeOptions')) {
                $item->variant_options = $item->variant->attributeOptions
                    ->mapWithKeys(fn($o) => [
                        $o->attribute->slug => [
                            'value'     => $o->value,
                            'color_hex' => $o->color_hex,
                        ],
                    ]);
            } else {
                $item->variant_options = [];
            }

            $item->is_platform_item = (bool) optional($item->product)->is_platform_product;
        });

        // Refunded returns took their units off the line (returned_quantity keeps them)
        $order->items->each(function ($item) {
            $item->item_status = $item->return_state;   // returned | partially_returned | null
            $item->is_returned = $item->return_state === 'returned';
        });

        // Live figures are already net of refunded returns; cancelled sub-orders
        // earn nothing (no revenue, commission or payout).
        // Cancelled and refused parcels earn nothing (no revenue, commission or payout)
        $cancelledIds     = $order->sellerOrders->whereIn('status', \App\Models\SellerOrder::NOT_SHIPPED)->pluck('id')->all();
        $orderCancelled   = $order->status === 'cancelled';
        $nonReturnedItems = $order->items->reject(fn($i) => $orderCancelled || in_array((int) $i->seller_order_id, $cancelledIds, true));

        // Revenue split on item prices AFTER the seller's coupon (commission base).
        // gross_total = items before discount, net_total = what the customer paid for items.
        $commissionSummary = [
            'gross_total'      => round($nonReturnedItems->sum('total'),                                  3),
            'total_discount'   => round($nonReturnedItems->sum(fn($i) => (float) $i->discount_amount),    3),
            'net_total'        => round($nonReturnedItems->sum(fn($i) => (float) ($i->net_total ?? $i->total)), 3),
            'total_commission' => round($nonReturnedItems->sum('commission_amount'), 3),
            'total_seller'     => round($nonReturnedItems->sum('seller_amount'),     3),
        ];
        // Effective rate over the order's net items, from the stored snapshots (the admin screen only displays it)
        $commissionSummary['effective_rate'] = $commissionSummary['net_total'] > 0
            ? round($commissionSummary['total_commission'] / $commissionSummary['net_total'] * 100, 1)
            : 0.0;

        // Shipping: the agency always bills the order; on free-shipping orders
        // the seller pays it out of their earnings.
        $activeSellerOrders = $order->sellerOrders->whereNotIn('status', \App\Models\SellerOrder::NOT_SHIPPED);
        $sellerShipping     = round($activeSellerOrders->sum(fn($so) => (float) ($so->seller_shipping_charge ?? 0)), 3);
        $commissionSummary += [
            'shipping_cost'    => $order->getAttribute('shipping_cost') !== null ? round((float) $order->getAttribute('shipping_cost'), 3) : null,
            'shipping_paid_by' => $order->getAttribute('shipping_paid_by'),
            'seller_shipping'  => $sellerShipping,
            'total_seller_net' => round($commissionSummary['total_seller'] - $sellerShipping, 3),
        ];
        $order->setAttribute('commission_summary', $commissionSummary);

        // subtotal − discount + shipping, live from non-cancelled seller_orders
        // (cancelled → 0 due, original amounts kept in original_amounts)
        $order->applyMoneySummary();

        $platformUserId = PlatformUser::id();
        $order->has_platform_items = $platformUserId
            ? $order->sellerOrders->contains('seller_id', $platformUserId)
            : false;

        $this->attachDeliveryData($order);

        // "Exchanged" marker on the original lines, with the link to the exchange
        \App\Services\Exchanges\ExchangePresenter::mark($order->items);

        // Per parcel: the statuses the admin may set next (the UI's buttons)
        $order->sellerOrders->each(fn ($so) => $so->setAttribute('allowed_next', ParcelStatus::allowedNext($so)));

        // Per parcel: Intigo (nid, send status, carrier status, size, retry / cancel)
        $order->sellerOrders->each(fn ($so) => $so->setAttribute('intigo', \App\Http\Controllers\Admin\IntigoController::parcelPayload($so)));

        // Per parcel: WhatsApp notice to send the seller + history (sent when, by whom)
        $order->sellerOrders->load(['reminders.sentBy:id,name', 'items:id,seller_order_id,quantity']);
        $whatsapp = app(\App\Services\Orders\WhatsApp\SellerReminderPayload::class);
        $order->sellerOrders->each(function ($so) use ($whatsapp) {
            $so->setAttribute('whatsapp', $whatsapp->forParcel($so));
            // Loaded only to build the messages: the drawer doesn't need them twice
            $so->unsetRelation('reminders')->unsetRelation('items')->unsetRelation('order');
            $so->seller?->unsetRelation('sellerApplication');
        });

        // Guest checkout: e-mail + the buyer's public tracking link (admins only)
        $order->makeVisible('guest_email');
        $order->setAttribute('tracking_url', $order->trackingPath() ? frontend_url($order->trackingPath()) : null);

        return response()->json(['success' => true, 'data' => $order]);
    }

    /**
     * Shipping address card, per-sub-order pickup + slip money, export
     * readiness and history for the order drawer. Admin-only data.
     */
    private function attachDeliveryData(Order $order): void
    {
        $documents = app(DeliveryDocumentService::class);
        $activeIds = $documents->activeSellerOrders($order)->pluck('id')->all();

        $order->setAttribute('shipping_address', ShippingAddressResource::make($order)->resolve());

        foreach ($order->sellerOrders as $so) {
            $pickup     = SellerPickup::for($so->seller, $so->seller_id);
            $shippable  = in_array($so->id, $activeIds, true);
            $so->setAttribute('pickup', SellerPickupResource::make($pickup)->resolve());
            $so->setAttribute('reference', $documents->reference($order, $so));
            $so->setAttribute('is_shippable', $shippable);
            $so->setAttribute('slip_money', $shippable ? $documents->money($order, $so) : null);
            $so->exposeDeliveryMode();
            $so->seller?->unsetRelation('sellerApplication'); // pickup above is all the drawer needs
        }

        $issues = $documents->exportIssues($order);
        $order->setAttribute('export_readiness', ['ready' => $issues === [], 'issues' => $issues]);
        $order->setAttribute('export_history', OrderExportResource::collection($order->exports)->resolve());
        $order->setAttribute('slips_exported_at', optional($order->exports->whereIn('type', OrderExport::SLIP_TYPES)->first()?->created_at)->toIso8601String());
        $order->unsetRelation('exports');
    }

    /**
     * PATCH /api/admin/orders/{id}/status
     */
    /**
     * A D17 / card payment just recorded as paid: the sellers can now hear
     * about the order. (COD "paid" is cash collected at delivery — those
     * sellers were told at checkout.)
     */
    private function notifyOnlinePayment(int $orderId): void
    {
        $order = Order::find($orderId);
        if ($order && in_array($order->payment_method, SellerOrderNotifier::ONLINE_METHODS, true)) {
            app(SellerOrderNotifier::class)->orderPlaced($order);
            app(BuyerOrderNotifier::class)->orderPlaced($order);
        }
    }

    private function insufficientStock(InsufficientStock $e)
    {
        return response()->json([
            'success' => false,
            'message' => "Not enough stock to re-open this order: {$e->label} has {$e->available} left.",
        ], 422);
    }

    public function updateStatus(Request $request, $id)
    {
        $request->validate([
            // 'completed' is retired (legacy rows still read as delivered);
            // refused / returned_to_seller are per parcel: /admin/seller-orders/{id}/…
            'status' => 'required|string|in:pending,confirmed,handed_to_courier,out_for_delivery,cancelled,delivered,refunded',
            'scope'  => 'nullable|string|in:all,platform,sellers',
        ]);

        try {
            $scope          = $request->input('scope', 'all');
            $platformUserId = PlatformUser::id();
            $status         = $request->status;
            $order          = Order::findOrFail($id);

            // Legacy order without parcels: only its own status
            if (!DB::table('seller_orders')->where('order_id', $id)->exists()) {
                DB::table('orders')->where('id', $id)->update(['status' => $status, 'updated_at' => now()]);
                return response()->json(['success' => true, 'message' => 'Status updated.', 'data' => $order->refresh()]);
            }

            // Every allowed move, stock, payouts and history: ParcelStatus.
            // Closed parcels (refused, returned, refunded, cancelled) are skipped.
            $affectedIds = DB::transaction(function () use ($id, $order, $status, $scope, $platformUserId, $request) {
                $ids = app(ParcelStatus::class)->transitionOrder((int) $id, $status, ['by' => $request->user(), 'source' => 'admin'],
                    match (true) {
                        $scope === 'platform' && $platformUserId => fn ($q) => $q->where('seller_id', $platformUserId),
                        $scope === 'sellers' && $platformUserId  => fn ($q) => $q->where('seller_id', '!=', $platformUserId),
                        default                                  => null,
                    });

                // One e-mail + bell entry per affected seller sub-order (after commit, never twice)
                if ($status === 'cancelled') {
                    app(SellerOrderNotifier::class)->orderCancelled($order, $ids);
                } elseif ($status === 'confirmed') {
                    app(SellerOrderNotifier::class)->orderConfirmed($order, $ids);
                    if ($ids) {
                        DB::table('orders')->where('id', $id)->whereNull('confirmed_at')->update(['confirmed_at' => now()]);
                    }
                }
                return $ids;
            });

            $order->refresh();

            return response()->json([
                'success' => true,
                'message' => $affectedIds ? 'Status updated.' : 'Nothing to change.',
                'data'    => $order,
            ]);

        } catch (IllegalTransition $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (InsufficientStock $e) {
            return $this->insufficientStock($e);
        } catch (\Throwable $e) {
            Log::error('[AdminOrder::updateStatus] ' . $e->getMessage(), [
                'order_id' => $id,
                'status'   => $request->status,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * PATCH /api/admin/orders/{id}/confirm-order
     *
     * Admin calls the client, writes a note, then confirms or cancels.
     * pending → confirmed  (or cancelled)
     */
    /**
 * PATCH /api/admin/orders/{id}/confirm-order
 */
public function confirmOrder(Request $request, $id)
{
    $request->validate([
        'action'     => 'required|in:confirmed,cancelled',
        'admin_note' => 'nullable|string|max:1000',
    ]);

    try {
        $order = Order::findOrFail($id);

        if (!in_array($order->status, ['pending'])) {
            return response()->json([
                'success' => false,
                'message' => 'Only pending orders can be confirmed or cancelled via this endpoint.',
            ], 422);
        }

        $newStatus  = $request->action;
        $updateData = [
            'status'     => $newStatus,
            'admin_note' => $request->admin_note ?? $order->admin_note,
            'updated_at' => now(),
        ];

        if ($newStatus === 'confirmed') {
            $updateData['confirmed_at'] = now();
        }

        $applied = DB::transaction(function () use ($id, $order, $newStatus, $updateData) {
            // Re-check under lock: a double click / second admin must not cancel twice
            if (Order::whereKey($id)->lockForUpdate()->value('status') !== 'pending') {
                return false;
            }
            DB::table('seller_orders')->where('order_id', $id)->lockForUpdate()->get(['id']);

            // Every live parcel moves (a parcel the shop already cancelled stays
            // cancelled); stock, payouts and history: ParcelStatus.
            $ids = app(ParcelStatus::class)->transitionOrder((int) $id, $newStatus, [
                'by' => request()->user(), 'source' => 'admin', 'note' => $updateData['admin_note'] ?? null,
            ], $newStatus === 'confirmed' ? fn ($q) => $q->where('status', '!=', 'cancelled') : null);

            // Parcels decide the order status; the note / confirmation time are the order's own
            DB::table('orders')->where('id', $id)->update(array_diff_key($updateData, ['status' => 1]));
            if (!$ids) {
                DB::table('orders')->where('id', $id)->update(['status' => $newStatus]);
            }

            // Each seller gets one e-mail + bell entry for their sub-order
            // (sent after the commit, never twice).
            if ($newStatus === 'cancelled') {
                app(SellerOrderNotifier::class)->orderCancelled($order);
            } else {
                app(SellerOrderNotifier::class)->orderConfirmed($order);
            }
            return true;
        });

        if (!$applied) {
            return response()->json([
                'success' => false,
                'message' => 'Only pending orders can be confirmed or cancelled via this endpoint.',
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $newStatus === 'confirmed'
                ? 'Order confirmed. Sellers have been notified.'
                : 'Order cancelled.',
            'data'    => Order::findOrFail($id),
        ]);

    } catch (\Throwable $e) {
        Log::error('[AdminOrder::confirmOrder] ' . $e->getMessage(), ['order_id' => $id]);
        return response()->json([
            'success' => false,
            'message' => 'Failed: ' . $e->getMessage(),
        ], 500);
    }
}
    /**
     * PATCH /api/admin/orders/{id}/note
     *
     * Save or update the admin note without changing status.
     */
    public function saveNote(Request $request, $id)
    {
        $request->validate([
            'admin_note' => 'required|string|max:1000',
        ]);

        try {
            DB::table('orders')
                ->where('id', $id)
                ->update(['admin_note' => $request->admin_note, 'updated_at' => now()]);

            return response()->json([
                'success' => true,
                'message' => 'Note saved.',
                'data'    => Order::findOrFail($id),
            ]);

        } catch (\Throwable $e) {
            Log::error('[AdminOrder::saveNote] ' . $e->getMessage(), ['order_id' => $id]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * PATCH /api/admin/orders/{id}/payment-status
     */
    public function updatePaymentStatus(Request $request, $id)
    {
        $request->validate([
            'payment_status' => 'required|string|in:unpaid,paid,refunded',
        ]);

        try {
            DB::table('orders')
                ->where('id', $id)
                ->update([
                    'payment_status' => $request->payment_status,
                    'updated_at'     => now(),
                ]);

            DB::table('seller_orders')
                ->where('order_id', $id)
                ->update([
                    'payment_status' => $request->payment_status,
                    'updated_at'     => now(),
                ]);

            if ($request->payment_status === 'paid') {
                $this->notifyOnlinePayment((int) $id);
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment status updated.',
                'data'    => Order::findOrFail($id),
            ]);

        } catch (\Throwable $e) {
            Log::error('[AdminOrder::updatePaymentStatus] ' . $e->getMessage(), ['order_id' => $id]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to update payment status: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * PATCH /api/admin/orders/{id}/confirm-payment
     */
    public function confirmPayment(Request $request, $id)
    {
        $request->validate([
            'd17_reference' => 'nullable|string|max:100',
        ]);

        try {
            $order = Order::findOrFail($id);

            if (!in_array($order->payment_method, ['cod', 'd17'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only COD and D17 orders require manual payment confirmation.',
                ], 422);
            }

            $updateData = [
                'payment_status' => 'paid',
                'updated_at'     => now(),
            ];

            if ($request->d17_reference) {
                $updateData['d17_reference'] = $request->d17_reference;
            }

            DB::table('orders')->where('id', $id)->update($updateData);

            DB::table('seller_orders')
                ->where('order_id', $id)
                ->update(['payment_status' => 'paid', 'updated_at' => now()]);

            $this->notifyOnlinePayment((int) $id);

            return response()->json([
                'success' => true,
                'message' => 'Payment confirmed.',
                'data'    => Order::findOrFail($id),
            ]);

        } catch (\Throwable $e) {
            Log::error('[AdminOrder::confirmPayment] ' . $e->getMessage(), ['order_id' => $id]);
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * GET /api/admin/orders/stats
     */
    public function stats(Request $request)
    {
        $platformUserId = PlatformUser::id();
        $base           = Order::query();

        $platformOrdersCount = $platformUserId
            ? Order::whereHas('sellerOrders', fn($q) =>
                $q->where('seller_id', $platformUserId)
              )->count()
            : 0;

        try {
            $itemCols      = DB::select("SHOW COLUMNS FROM order_items");
            $itemColNames  = array_map(fn($c) => $c->Field, $itemCols);
            $hasCommission = in_array('commission_amount', $itemColNames);
        } catch (\Exception $e) {
            $hasCommission = false;
        }

        $platformCommission = 0;
        $sellerPayouts      = 0;

        if ($hasCommission) {
            try {
                $platformCommission = DB::table('order_items as oi')
                    ->join('orders as o', 'o.id', '=', 'oi.order_id')
                    ->where('o.payment_status', 'paid')
                    ->sum('oi.commission_amount');

                $sellerPayouts = DB::table('order_items as oi')
                    ->join('orders as o', 'o.id', '=', 'oi.order_id')
                    ->where('o.payment_status', 'paid')
                    ->sum('oi.seller_amount');
            } catch (\Exception $e) {
                $platformCommission = 0;
                $sellerPayouts      = 0;
            }
        }

        $grossRevenue = (clone $base)->where('payment_status', 'paid')->sum('total_amount');

        return response()->json(['success' => true, 'data' => [
            'total'               => Order::count(),
            'pending'             => (clone $base)->where('status', 'pending')->count(),
            'confirmed'           => (clone $base)->where('status', 'confirmed')->count(),
            'completed'           => (clone $base)->where('status', 'completed')->count(),
            'delivered'           => (clone $base)->where('status', 'delivered')->count(),
            'cancelled'           => (clone $base)->where('status', 'cancelled')->count(),
            'out_for_delivery'    => (clone $base)->where('status', 'out_for_delivery')->count(),
            'revenue'             => round((float) $platformCommission, 3),
            'gross_revenue'       => round((float) $grossRevenue, 3),
            'platform_commission' => round((float) $platformCommission, 3),
            'seller_payouts'      => round((float) $sellerPayouts, 3),
            'platform_orders'     => $platformOrdersCount,
        ]]);
    }

    // ── Private ────────────────────────────────────────────────────────────

    /** As bought: purchase snapshot, else the bought variant's image — never another variant's. */
    private function resolveItemImage($item): ?string
    {
        return $item->displayImageUrl();
    }
}