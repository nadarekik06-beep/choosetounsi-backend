<?php

namespace App\Http\Controllers\Api\Seller;

use App\Exceptions\InsufficientStock;
use App\Http\Controllers\Controller;
use App\Models\SellerOrder;
use App\Services\Orders\ParcelStatus;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\Order;
use App\Models\Complaint;


/**
 * SellerOrderController
 *
 * ── KEY ARCHITECTURAL CHANGE ──
 * All operations now target the `seller_orders` table instead of `orders`.
 *
 * ── COMMISSION UPDATE ──
 * show() now returns per-item commission snapshot fields
 * (commission_percentage, commission_amount, seller_amount, plan_used, has_commission)
 * plus an aggregated `commission` block at the response root.
 * Legacy orders (commission_amount = 0) return has_commission = false
 * and all commission fields as null — UI hides gracefully.
 *
 * ── VARIANT FIX ──
 * show() includes full variant details (label, attributes, image).
 *
 * ── PRIVACY FIX ──
 * Customer email removed from all seller-facing responses.
 */
class SellerOrderController extends Controller
{
    /**
     * Base query: only this seller's sub-orders.
     */
    private function sellerOrderQuery(int $sellerId)
{
    return SellerOrder::where('seller_id', $sellerId)
        ->with([
            'order.user:id,name',
            'items.variant.attributeOptions.attribute',
            'items.variant.images',
            'items' => fn($q) => $q->with([
                'product' => fn($pq) => $pq->withTrashed()->with(['images']),
            ]),
        ]);
}

    /* ── GET /api/seller/orders/stats ── */
    public function stats(Request $request)
{
    $sellerId = auth()->id();
    $base     = SellerOrder::where('seller_id', $sellerId);

    return response()->json(['success' => true, 'data' => [
        'total'            => (clone $base)->count(),
        'pending'          => (clone $base)->where('status', 'pending')->count(),
        'confirmed'        => (clone $base)->where('status', 'confirmed')->count(), // ← was processing
        'completed'        => (clone $base)->where('status', 'completed')->count(),
        'delivered'        => (clone $base)->where('status', 'delivered')->count(),
        'cancelled'        => (clone $base)->where('status', 'cancelled')->count(),
        'out_for_delivery' => (clone $base)->where('status', 'out_for_delivery')->count(),
        'refunded'         => (clone $base)->where('status', 'refunded')->count(),
        'partially_returned' => (clone $base)->where('return_status', 'partial')->whereNotIn('status', ['cancelled', 'refunded'])->count(),
        'revenue'          => (clone $base)
            ->whereIn('status', ['completed', 'delivered'])
            ->sum(DB::raw('subtotal - discount_amount')),
    ]]);
}

    /* ── GET /api/seller/orders ── */
    public function index(Request $request)
    {
        $sellerId = auth()->id();
        $query    = $this->sellerOrderQuery($sellerId);

        if ($request->filled('status')) {
            $request->status === 'partially_returned'
                ? $query->where('return_status', 'partial')->whereNotIn('status', ['cancelled', 'refunded'])
                : $query->where('status', $request->status);
        }
        if ($request->filled('payment_status')) {
            $query->where('payment_status', $request->payment_status);
        }
        if ($request->filled('from_date')) {
            $query->whereDate('created_at', '>=', $request->from_date);
        }
        if ($request->filled('to_date')) {
            $query->whereDate('created_at', '<=', $request->to_date);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->whereHas('order', function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                  ->orWhereHas('user', fn($u) =>
                      $u->where('name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                  );
            });
        }

        $sellerOrders = $query->latest()->paginate((int) $request->query('per_page', 12));
        $sellerOrders->getCollection()->transform(fn($so) => $this->formatSellerOrder($so));

        return response()->json(['success' => true, 'data' => $sellerOrders]);
    }

    /* ── GET /api/seller/orders/{id} ── */
    public function show(Request $request, $id)
    {
        $sellerId    = auth()->id();
        $sellerOrder = $this->sellerOrderQuery($sellerId)->findOrFail($id);
        // ── Map items with full variant + commission details ───────────────
$markers = \App\Services\Exchanges\ExchangePresenter::markers($sellerOrder->items->pluck('id')->all());
$mappedItems = $sellerOrder->items->map(function ($item) use ($markers) {
            $productName = $item->product_name
                ?? $item->product?->name
                ?? "Product #{$item->product_id}";

            // ── As bought: the order line's purchase snapshot ─────────────
            // (image, attributes, label — later product edits don't change it)
            $snapshot          = $item->purchaseSnapshot();
            $variantAttributes = $snapshot['variant_attributes'];
            $variantLabel      = $snapshot['variant_label'];
            $resolvedImage     = $snapshot['image_url'];

            // ── Commission snapshot fields ────────────────────────────────
            // NEVER recalculate — always read stored values.
            // commission_amount = 0 means legacy order → has_commission = false.
            // Platform-funded promotions (AUDIT M-8): the seller is charged commission on the
            // ORIGINAL price and the platform adds back the discount; commission_amount stored
            // is the platform's net take, so the charged commission = stored + funded.
            $funded           = round((float) ($item->platform_funded_amount ?? 0), 3);
            $commissionAmount = round((float) ($item->commission_amount ?? 0) + $funded, 3);
            // Legacy rule unchanged; a line priced by a product special commission always counts (it can be 0 %).
            $isSpecial        = $item->commission_override_id !== null;
            $hasCommission    = (float) ($item->commission_percentage ?? 0) > 0 || $commissionAmount > 0 || $isSpecial;

            return [
                // ── Core fields ───────────────────────────────────────────
                'id'                    => $item->id,
                'exchange'              => $markers[$item->id] ?? null,
                'product_id'            => $item->product_id,
                'product_name'          => $productName,
                // "Sur commande": display only (the seller is not chased before the preparation time)
                // The time frozen on the line at checkout; older orders read the product
                'is_made_to_order'      => $item->preparation_days !== null || (bool) $item->product?->is_made_to_order,
                'preparation_days'      => $item->preparation_days ?? ($item->product?->is_made_to_order ? $item->product->preparation_days : null),
                'quantity'              => (int)   $item->quantity,          // kept (after refunded returns)
                'ordered_quantity'      => $item->ordered_quantity,
                'returned_quantity'     => (int) $item->returned_quantity,
                'returned_amount'       => round((float) $item->returned_amount, 3),
                'unit_price'            => (float) $item->unit_price,
                'total'                 => (float) $item->total,
                'discount_amount'       => round((float) $item->discount_amount, 3),
                'net_total'             => round((float) ($item->net_total ?? $item->total), 3),

                // ── Variant fields ────────────────────────────────────────
                'variant_id'            => $item->variant_id,
                'variant_label'         => $variantLabel,
                'variant_attributes'    => $variantAttributes,
                'variant_image_url'     => $resolvedImage,

                // ── Commission fields (null for legacy orders) ────────────
                'has_commission'        => $hasCommission,
                'commission_percentage' => $hasCommission ? (float) $item->commission_percentage : null,
                'commission_amount'     => $hasCommission ? round($commissionAmount, 3)            : null,
                'seller_amount'         => $hasCommission ? round((float) $item->seller_amount, 3) : null,
                'plan_used'             => $hasCommission ? $item->plan_used                       : null,
                // Admin special offer on this product when the order was placed (the admin's note is never sent)
                'special_offer'         => $isSpecial,

                // ── Discount snapshot (AUDIT M-4 / M-7 / M-8) ─────────────
                'discount_type'           => $item->discount_type,            // promotion | flash_sale | pack | coupon | none | null (older orders)
                'applied_discount_amount' => round((float) ($item->applied_discount_amount ?? 0), 3),
                'original_unit_price'     => $item->original_unit_price !== null ? (float) $item->original_unit_price : null,
                'commission_tier_price'   => $item->commission_tier_price !== null ? (float) $item->commission_tier_price : null,
                'funded_by'               => $item->funded_by,                // seller | platform | null
                'platform_funded_amount'  => $funded,                         // added to the seller's payout
                'pack_id'                 => $item->pack_id,
                // Quantity offer frozen at checkout (the line total is already after it)
                'offer_label'             => $snapshot['offer_label'] ?? null,
                'offer_discount'          => $snapshot['offer_discount'] ?? null,
                'is_returned'           => $item->return_state === 'returned',
                'item_status'           => $item->return_state,   // returned | partially_returned | null
            ];
        });

        // ── Commission order-level totals ─────────────────────────────────
        // Aggregate only from items that have commission data.
        // For legacy orders: has_commission = false, amounts = null.
        // Refunded returns already took their units / commission off the lines
        $commissionItems = $sellerOrder->items->filter(fn($i) => (float) ($i->commission_percentage ?? 0) > 0 || (float) ($i->commission_amount ?? 0) > 0 || $i->commission_override_id !== null);
$totalFunded      = round($sellerOrder->items->sum(fn($i) => (float) ($i->platform_funded_amount ?? 0)), 3);
$hasAnyCommission = $commissionItems->isNotEmpty();

// seller_subtotal is already adjusted by MarkOrderRefunded (returned items subtracted)
$totalGross            = round((float) $sellerOrder->subtotal, 3);
$totalDiscount         = round((float) ($sellerOrder->discount_amount ?? 0), 3);
$totalNet              = round($totalGross - $totalDiscount, 3); // what the customer paid for this seller's items
// Commission charged to the seller (on the original price for platform-funded lines)
$totalCommissionAmount = $hasAnyCommission
    ? round($commissionItems->sum(fn($i) => (float) $i->commission_amount + (float) ($i->platform_funded_amount ?? 0)), 3)
    : null;
$totalSellerNet        = $hasAnyCommission
    ? round($commissionItems->sum(fn($i) => (float) $i->seller_amount), 3)
    : null;

// Free-shipping orders: the agency cost the seller pays, off their earnings.
$shippingCharge  = round((float) ($sellerOrder->seller_shipping_charge ?? 0), 3);
$netAfterShipping = $totalSellerNet !== null ? round($totalSellerNet - $shippingCharge, 3) : null;

        $order       = $sellerOrder->order;
        // Guest orders (no account): the name typed at checkout
        $customer    = ($order->user || $order->is_guest) ? ['name' => $order->buyerName(), 'is_guest' => (bool) $order->is_guest] : null;
        $isCancelled = $sellerOrder->status === 'cancelled';

        return response()->json([
            'success' => true,
            'data'    => [
                // Allow-list: the client is a name and a governorate (never phone, e-mail or street
                // address), and the order's delivery figures are the platform's, never a seller's
                'order' => array_merge(\Illuminate\Support\Arr::only($order->toArray(), [
                    'id', 'order_number', 'user_id', 'is_guest', 'user', 'created_at', 'updated_at',
                ]), [
                    'status'          => $sellerOrder->status,
                    'display_status'  => $sellerOrder->display_status,
                    // The only statuses this seller may set next (build the buttons from it)
                    'allowed_next'    => ParcelStatus::allowedNext($sellerOrder, 'seller'),
                    // Confirmed parcels: "Mark as prepared" stops the WhatsApp reminders
                    'prepared_at'     => $sellerOrder->prepared_at,
                    'can_mark_prepared' => ParcelStatus::canMarkPrepared($sellerOrder),
                    // Waiting for the admin's call to the client: nothing to prepare yet
                    'awaiting_admin_confirmation' => $sellerOrder->status === 'pending',
                    // Intigo parcel reference (write it on the package) and request state
                    'delivery'        => self::deliveryInfo($sellerOrder),
                    'return_status'   => $sellerOrder->return_status,
                    'payment_status'  => $sellerOrder->payment_status,
                    'payment_method'  => $order->payment_method,
                    'wilaya'          => $order->wilaya ?? $order->shipping_address ?? null,
                    'customer'        => $customer,
                    'seller_order_id' => $sellerOrder->id,
                    // The buyer's whole-order total is not the seller's business
                    // (other shops, shipping); their part is seller_total below.
                    'total_amount'    => $isCancelled ? 0.0 : $totalNet,
                    'is_cancelled'    => $isCancelled,
                ]),
                'items'           => $mappedItems->values(),
                'seller_subtotal' => $totalGross,
                'discount_amount' => $totalDiscount,
                'coupon_code'     => $sellerOrder->coupon_code,
                'coupon_type'     => $sellerOrder->coupon_type,
                'coupon_value'    => $sellerOrder->coupon_value !== null ? (float) $sellerOrder->coupon_value : null,
                'seller_total'    => $isCancelled ? 0.0 : $totalNet,
                'original_total'  => $totalNet,
                'is_cancelled'    => $isCancelled,

                // ── Commission summary block ───────────────────────────────
                // Frontend reads detail.commission.has_commission to decide
                // whether to render the CommissionSummaryCard.
                'commission' => $isCancelled ? [
                    // Cancelled: nothing earned, no commission, no payout
                    'has_commission'          => $hasAnyCommission,
                    'is_cancelled'            => true,
                    'total_gross'             => 0.0,
                    'total_discount'          => 0.0,
                    'total_net'               => 0.0,
                    'total_commission_amount' => $hasAnyCommission ? 0.0 : null,
                    'total_seller_net'        => $hasAnyCommission ? 0.0 : null,
                    'shipping_paid_by_seller' => 0.0,
                    'net_after_shipping'      => $hasAnyCommission ? 0.0 : null,
                    'total_platform_funded'   => 0.0,
                ] : [
                    'has_commission'          => $hasAnyCommission,
                    'total_gross'             => $totalGross,
                    'total_discount'          => $totalDiscount,
                    'total_net'               => $totalNet,   // commission base
                    'total_commission_amount' => $totalCommissionAmount,
                    'total_seller_net'        => $totalSellerNet,
                    'shipping_paid_by_seller' => $shippingCharge,     // 0 unless free shipping
                    'net_after_shipping'      => $netAfterShipping,   // sale + platform-funded − commission − shipping
                    // Discount of Choose'Tounsi-funded promotions paid to the seller (AUDIT M-8)
                    'total_platform_funded'   => $totalFunded,
                ],
            ],
        ]);
    }

public function updateStatus(Request $request, $id)
{
    // A seller confirms the parcel, hands it to the courier, or cancels it
    // before the courier has it. Shipped, delivered and refused come from the
    // admin (later the agency API); re-opening a cancel is admin-only.
    // The allowed moves for each parcel are in its payload (allowed_next).
    $request->validate([
        'status' => 'required|in:' . implode(',', ParcelStatus::SELLER_TARGETS),
    ], [
        'status.in' => __('seller.order.status_admin_only'),
    ]);

    $sellerId    = auth()->id();
    $sellerOrder = SellerOrder::where('seller_id', $sellerId)->findOrFail($id);

    // Double click: already there, nothing to do
    if ($sellerOrder->status === $request->status) {
        return response()->json([
            'success' => true,
            'message' => __('seller.order.status_updated'),
            'data'    => $sellerOrder->unsetRelation('order')->setAttribute('allowed_next', ParcelStatus::allowedNext($sellerOrder, 'seller'))->forSeller(),
        ]);
    }

    if (!in_array($request->status, ParcelStatus::allowedNext($sellerOrder, 'seller'), true)) {
        return response()->json([
            'success' => false,
            'message' => __('seller.order.status_locked'),
        ], 422);
    }

    try {
        $sellerOrder = app(ParcelStatus::class)->transition($sellerOrder, $request->status, [
            'by' => $sellerId, 'source' => 'seller',
        ]);
    } catch (\App\Services\Orders\IllegalTransition $e) {
        return response()->json([
            'success' => false,
            'message' => __('seller.order.status_locked'),
        ], 422);
    }

    return response()->json([
        'success' => true,
        'message' => __('seller.order.status_updated'),
        'data'    => $sellerOrder->unsetRelation('order')->setAttribute('allowed_next', ParcelStatus::allowedNext($sellerOrder, 'seller'))->forSeller(),
    ]);
}
    /* ── POST /api/seller/orders/{id}/prepared ── */
    // The parcel is packed and waiting for the courier: WhatsApp reminders stop
    // and the Intigo parcel is requested (a job: Intigo can never fail or slow
    // this click). Not a status: the parcel stays 'confirmed' until Intigo
    // reports the pickup.
    public function markPrepared(Request $request, $id)
    {
        $sellerOrder = SellerOrder::where('seller_id', auth()->id())->findOrFail($id);

        if ($sellerOrder->prepared_at === null) {
            // Only once the admin confirmed the order (the click sends the Intigo parcel)
            if ($sellerOrder->status === 'pending') {
                return response()->json(['success' => false, 'code' => 'awaiting_admin_confirmation', 'message' => __('seller.order_awaiting_admin_confirmation')], 403);
            }
            if (!ParcelStatus::canMarkPrepared($sellerOrder)) {
                return response()->json(['success' => false, 'code' => 'not_preparable', 'message' => __('seller.order_not_preparable')], 422);
            }
            app(\App\Services\Orders\WhatsApp\SellerReminderService::class)->markPrepared($sellerOrder, auth()->id());

            // Admins: bell + e-mail (once per parcel), whatever happens with Intigo
            $sellerName = auth()->user()->name ?? ('#' . auth()->id());
            app(\App\Services\Intigo\IntigoAlerts::class)->inform($sellerOrder, 'prepared',
                'Parcel prepared by the seller',
                "Seller {$sellerName} marked the parcel as prepared. The Intigo parcel is being requested (see the order).",
                true);

            try {
                if (!$sellerOrder->intigo_nid) {
                    DB::table('seller_orders')->where('id', $sellerOrder->id)->whereNull('intigo_nid')
                        ->update(['intigo_sync_status' => 'pending', 'intigo_error' => null]);
                    \App\Jobs\Intigo\SendIntigoParcel::dispatchSafely($sellerOrder->id);
                }
            } catch (\Throwable $e) {
                // "Prepared" is saved whatever happens; intigo:sync-statuses re-queues pending sends
                \Illuminate\Support\Facades\Log::error("[SellerOrder::markPrepared] Intigo send not queued for {$sellerOrder->id}: " . $e->getMessage());
            }
            $sellerOrder->refresh();
        }

        return response()->json([
            'success' => true,
            'message' => __('seller.order_prepared'),
            'data'    => ['id' => $sellerOrder->id, 'prepared_at' => $sellerOrder->prepared_at, 'delivery' => self::deliveryInfo($sellerOrder)],
        ]);
    }

    /**
     * The parcel's delivery request, for the seller: the Intigo reference to
     * write on the parcel and where the request stands. Never the error
     * details (the admin handles them).
     */
    public static function deliveryInfo(SellerOrder $so): array
    {
        $state = match (true) {
            (bool) $so->intigo_nid && $so->intigo_sync_status !== 'cancelled' => 'sent',
            $so->intigo_sync_status === 'pending' => 'pending',
            $so->intigo_sync_status === 'failed'  => 'failed',
            $so->intigo_sync_status === 'cancelled' => 'cancelled',
            default => null,
        };
        return [
            'state'        => $state,          // sent | pending | failed | cancelled | null (not requested yet)
            'nid'          => $state === 'sent' ? $so->intigo_nid : null,
            'status_code'  => $so->intigo_status_code,
            'status_label' => $so->intigo_status_label,
            'status_at'    => optional($so->intigo_status_at)->toIso8601String(),
            'timeline'     => $state === 'sent' ? \App\Services\Intigo\IntigoStatusSync::timeline($so) : [],
            'parcel_size'  => $so->parcel_size,
            // Bordereau: printable once the admin uploaded it (or Intigo's, flag on); first / last print by the seller
            'bordereau'    => [
                'enabled'            => \App\Services\Intigo\BordereauService::enabledForSellers(),   // Intigo API source (manual uploads ignore it)
                'available'          => \App\Services\Intigo\BordereauService::availableToSeller($so),
                'source'             => \App\Services\Intigo\BordereauService::availableToSeller($so) ? ($so->bordereau_source ?: 'intigo') : null,
                'uploaded_at'        => \App\Services\Intigo\BordereauService::hasManual($so) ? $so->bordereau_uploaded_at : null,
                // The admin replaced an earlier file ("Updated" until the seller opens it)
                'is_update'          => \App\Services\Intigo\BordereauService::hasManual($so)
                    && \Illuminate\Support\Facades\DB::table('bordereau_uploads')->where('seller_order_id', $so->id)->count() > 1,
                'first_printed_at'   => $so->bordereau_first_downloaded_at,
                'last_printed_at'    => $so->bordereau_last_downloaded_at,
                'print_count'        => (int) $so->bordereau_download_count,
            ],
        ];
    }

    /* ── PATCH /api/seller/orders/{id}/payment ── */
public function updatePayment(Request $request, $id)
{
    $request->validate([
        'payment_status' => 'required|in:refunded',
    ]);

    $sellerId    = auth()->id();
    $sellerOrder = SellerOrder::where('seller_id', $sellerId)->findOrFail($id);

    // Block: admin has already confirmed payment — seller cannot override
    if ($sellerOrder->payment_status === 'paid') {
        return response()->json([
            'success' => false,
            'message' => __('seller.order.payment_locked'),
        ], 403);
    }

    // Block: refund only makes sense on delivered/completed orders
    if (!in_array($sellerOrder->status, ['delivered', 'completed'])) {
        return response()->json([
            'success' => false,
            'message' => __('seller.order.refund_after_delivery'),
        ], 422);
    }

    $sellerOrder->update(['payment_status' => 'refunded']);

    // ── REFUND NOTIFICATION ───────────────────────────────────────────────
    $sellerOrder->loadMissing('order');
    $orderNumber = $sellerOrder->order?->order_number ?? "#{$sellerOrder->id}";

    $seller = \App\Models\User::find($sellerId);
    if ($seller) {
        $seller->notify(
            new \App\Notifications\RefundStatusNotification(
                'refunded',
                $sellerOrder,
                $orderNumber
            )
        );
    }

    return response()->json([
        'success' => true,
        'message' => __('seller.order.refunded'),
        // Without the loaded order: its totals are the buyer's, delivery included
        'data'    => $sellerOrder->unsetRelation('order')->forSeller(),
    ]);
}

    // ── Private helpers ──────────────────────────────────────────────────────

    /**
     * Transform a SellerOrder into the flat shape the seller orders list expects.
     * PRIVACY: email intentionally omitted.
     */
    private function formatSellerOrder(SellerOrder $so): array
    {
        $order = $so->order;
        return [
            'id'              => $so->id,
            'order_number'    => $order?->order_number,
            'status'          => $so->status,
            'display_status'  => $so->display_status,
            'allowed_next'    => ParcelStatus::allowedNext($so, 'seller'),
            'prepared_at'     => $so->prepared_at,
            'delivery'        => self::deliveryInfo($so),
            'payment_status'  => $so->payment_status,
            'payment_method'  => $order?->payment_method,
            // Cancelled: 0 due / earned; original_total keeps the history
            'total_amount'    => $so->status === 'cancelled' ? 0.0 : round((float) $so->subtotal - (float) ($so->discount_amount ?? 0), 3),
            'original_total'  => round((float) $so->subtotal - (float) ($so->discount_amount ?? 0), 3),
            'is_cancelled'    => $so->status === 'cancelled',
            'subtotal'        => (float) $so->subtotal,
            'discount_amount' => round((float) ($so->discount_amount ?? 0), 3),
            'coupon_code'     => $so->coupon_code,
            'wilaya'          => $order?->wilaya ?? $order?->shipping_address ?? null,
            'created_at'      => $so->created_at,
            'updated_at'      => $so->updated_at,
            'user_id'         => $order?->user_id,
            'user'            => $order?->user ? [
                'id'   => $order->user->id,
                'name' => $order->user->name,
                // 'email' => INTENTIONALLY OMITTED — privacy policy
            ] : null,
            // Guest checkout (no account): badge + the name typed at checkout
            'is_guest'        => (bool) $order?->is_guest,
            'customer_name'   => $order?->buyerName(),
            'parent_order_id' => $order?->id,
            'items_count'     => $so->items->count(),   // this seller's items only (already loaded)
        ];
    }
}