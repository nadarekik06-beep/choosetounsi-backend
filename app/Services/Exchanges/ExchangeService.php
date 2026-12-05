<?php

namespace App\Services\Exchanges;

use App\Exceptions\InsufficientStock;
use App\Helpers\PlatformUser;
use App\Jobs\Intigo\SendExchangeParcel;
use App\Models\Complaint;
use App\Models\ComplaintCost;
use App\Models\ComplaintItem;
use App\Models\ExchangeRequest;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\SellerAdjustment;
use App\Models\User;
use App\Notifications\Exchanges\AdminExchangeNotification;
use App\Notifications\Exchanges\SellerExchangeNotification;
use App\Notifications\Exchanges\SellerExchangeSlipNotification;
use App\Services\CommissionService;
use App\Services\Delivery\DeliverySettings;
use App\Services\Orders\OrderStock;
use App\Services\Returns\ReturnService;
use App\Services\StockAlertService;
use App\Support\Millimes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/**
 * The one place a smart exchange moves.
 *
 *   requested ─admin─► admin_approved ─seller "prepared"─► exchange_preparing
 *       ─parcel booked─► exchange_in_transit ─Intigo 5000─► exchanged
 *       ─old item back─► exchange_returned ─admin─► exchange_completed
 *   requested → rejected | cancelled          (approved/preparing → cancelled too)
 *   exchange_in_transit → exchange_failed → admin: retry (admin_approved) | cancel
 *
 * Every move goes through transition(): allowed on the locked row, written to
 * the history, with its stock and money effects, in one DB transaction;
 * notifications only after it.
 *
 * Stock: the new item is held from the approval; given back on rejection,
 * cancellation or failure. The old item goes back on the shelf only when it is
 * back at the seller, and not by itself when it is defective.
 *
 * Money (only when the exchange is done): the seller is credited the price
 * difference on their own price minus the commission on it; the client fee is
 * platform revenue and the Intigo cost a platform expense, charged to the
 * seller when they were at fault and the client's fee was waived.
 */
class ExchangeService
{
    public const FLOW = 2;

    public function __construct(private ExchangeCatalog $catalog, private ExchangeSettings $settings) {}

    // ── Quote and creation ──────────────────────────────────────────────────

    /** Every figure of a choice, as it would be frozen now. */
    public function figures(array $ctx, array $choice, ?ExchangeRequest $keep = null): array
    {
        $settings = $this->settings->all();
        $qty    = $ctx['quantity'];
        $paidM  = $ctx['reference']['paid_m'];
        $newM   = $choice['option']['price_m'];
        $diffM  = max(0, $newM - $paidM) * $qty;
        $fault  = $ctx['reason_type'] === ExchangeRequest::REASON_SELLER_FAULT;

        // Fees: the snapshot of an existing request stays; a new one takes today's settings
        $defaultM = Millimes::of($keep ? $keep->default_fee : $settings['client_fee']);
        $costM    = Millimes::of($keep ? $keep->intigo_cost : $settings['intigo_cost']);
        $waived   = $keep ? (bool) $keep->fee_waived : ($fault && $settings['waive_fee_seller_fault']);
        $feeM     = $keep ? Millimes::of($keep->client_fee) : ($waived ? 0 : $defaultM);

        // The seller's part of the difference: on their own price, never above what the client adds
        $sellerM = min($diffM, max(0, $choice['seller_m'] - $ctx['reference']['seller_m']) * $qty);
        $rate = 0.0; $source = null; $overrideId = null; $commissionM = 0;
        $platformSeller = $ctx['seller_id'] === null || PlatformUser::isPlatform($ctx['seller_id']);
        if ($sellerM > 0 && !$platformSeller) {
            $resolved = app(CommissionService::class)->rateFor((int) $choice['product']->id, $ctx['seller_id'], $choice['commission_tier']);
            $rate = (float) $resolved['rate'];
            $source = $resolved['source'];
            $overrideId = $resolved['override_id'];
            $commissionM = Millimes::percent($sellerM, $rate);
        }

        $m = fn (int $v) => Millimes::toDecimal($v);
        return [
            'price_basis'          => $ctx['reference']['basis'],
            'paid_unit_price'      => $m($paidM),
            'new_unit_price'       => $m($newM),
            'price_difference'     => $m($diffM),
            'default_fee'          => $m($defaultM),
            'client_fee'           => $m($feeM),
            'intigo_cost'          => $m($costM),
            'fee_waived'           => $waived,
            'seller_difference'    => $m($platformSeller ? 0 : $sellerM),
            'commission_rate'      => $rate,
            'commission_amount'    => $m($commissionM),
            'commission_source'    => $source,
            'commission_override_id' => $overrideId,
            'seller_credit'        => $m($platformSeller ? 0 : $sellerM - $commissionM),
        ];
    }

    /** The summary box shown before confirming (client figures only). */
    public function quote(Order $order, int $orderItemId, int $quantity, string $complaintType, int $productId, ?int $variantId): array
    {
        $ctx    = $this->catalog->context($order, $orderItemId, $quantity, $complaintType);
        $choice = $this->catalog->resolve($ctx, $productId, $variantId);
        $f      = $this->figures($ctx, $choice);
        $line   = $ctx['line'];
        $total  = Millimes::of($f['price_difference']) + Millimes::of($f['client_fee']);

        return [
            'quantity' => $quantity,
            'old' => [
                'name' => $line->product_name, 'variant' => $line->displayVariantLabel(),
                'image_url' => $line->displayImageUrl(), 'unit_price' => (float) $f['paid_unit_price'],
            ],
            'new' => [
                'product_id' => $productId, 'variant_id' => $variantId,
                'name' => $choice['product']->name, 'variant' => $choice['variant']?->label,
                'image_url' => $choice['image_url'], 'unit_price' => (float) $f['new_unit_price'],
                'same_item' => $choice['option']['same_item'],
                'preparation_days' => $choice['product']->is_made_to_order ? (int) $choice['product']->preparation_days : null,
            ],
            'price_difference' => (float) $f['price_difference'],
            'exchange_fee'     => (float) $f['client_fee'],
            'fee_waived'       => (bool) $f['fee_waived'],
            'total_to_pay'     => Millimes::toFloat($total),
        ];
    }

    /**
     * File the request. Every rule is checked again here, with the order lines
     * and the replacement's stock row locked.
     *
     * @param array{order_item_id:int, quantity:int, complaint_type:string, new_product_id:int, new_variant_id:?int, description:string, expected_total:?float} $data
     * @param UploadedFile[] $images
     */
    public function create(?User $client, Order $order, array $data, array $images): Complaint
    {
        $paths = array_map(fn (UploadedFile $f) => $f->store('complaints', 'public'), $images);

        try {
            $complaint = DB::transaction(function () use ($client, $order, $data, $paths) {
                $lines = OrderItem::where('order_id', $order->id)->lockForUpdate()->get();
                $ctx = $this->catalog->context($order, (int) $data['order_item_id'], (int) $data['quantity'], $data['complaint_type']);
                $variantId = !empty($data['new_variant_id']) ? (int) $data['new_variant_id'] : null;
                $choice = $this->catalog->resolve($ctx, (int) $data['new_product_id'], $variantId, true);
                $f = $this->figures($ctx, $choice);

                $totalM = Millimes::of($f['price_difference']) + Millimes::of($f['client_fee']);
                if (isset($data['expected_total']) && Millimes::of($data['expected_total']) !== $totalM) {
                    throw new ExchangeException(__('exchange.errors.price_changed'), 'price_changed');
                }

                /** @var OrderItem $line */
                $line = $ctx['line'];
                $qty  = $ctx['quantity'];
                $share = $this->returns()->share($line, $qty);
                $shopLines = $lines->where('seller_order_id', $line->seller_order_id);

                $complaint = Complaint::create([
                    'user_id'               => $client?->id ?? $order->user_id,
                    'order_id'              => $order->id,
                    'seller_id'             => $ctx['seller_id'],
                    'order_item_ids'        => [(int) $line->id],
                    'complaint_type'        => $data['complaint_type'],
                    'resolution_type'       => Complaint::RESOLUTION_EXCHANGE,
                    'description'           => $data['description'],
                    'image_path'            => $paths[0] ?? null,
                    'image_paths'           => $paths,
                    'status'                => Complaint::STATUS_REQUESTED,
                    'shipping_payer'        => $ctx['reason_type'] === ExchangeRequest::REASON_SELLER_FAULT ? 'seller' : 'client',
                    'return_scope'          => $shopLines->count() === 1 && $qty >= (int) $line->quantity ? 'full' : 'partial',
                    'fee_size'              => $choice['parcel_size'],
                    'return_shipping_fee'   => 0,
                    'exchange_fee'          => $f['client_fee'],
                    'items_amount'          => round($ctx['reference']['paid_m'] * $qty / 1000, 3),
                    'refund_amount'         => 0,
                    'item_unused_confirmed' => true,
                ]);
                $complaint->forceFill([
                    'reference'     => 'EXC-' . str_pad((string) $complaint->id, 6, '0', STR_PAD_LEFT),
                    'exchange_flow' => self::FLOW,
                ])->save();

                ComplaintItem::create([
                    'complaint_id' => $complaint->id, 'order_item_id' => $line->id, 'quantity' => $qty,
                    'replacement_variant_id' => $choice['variant']?->id,
                    'replacement_label'      => mb_substr($choice['label'], 0, 191),
                ] + $share);

                ExchangeRequest::create([
                    'complaint_id'    => $complaint->id,
                    'order_id'        => $order->id,
                    'order_item_id'   => $line->id,
                    'seller_id'       => $ctx['seller_id'],
                    'seller_order_id' => $line->seller_order_id,
                    'quantity'        => $qty,
                    'reason_type'     => $ctx['reason_type'],
                    'old_product_id'  => $line->product_id,
                    'old_variant_id'  => $line->variant_id,
                    'old_label'       => mb_substr(trim($line->product_name . ($line->displayVariantLabel() ? ' — ' . $line->displayVariantLabel() : '')), 0, 255),
                    'old_image_url'   => $line->displayImageUrl(),
                ] + $this->choiceColumns($choice) + $f);

                $this->returns()->event($complaint, Complaint::STATUS_REQUESTED, $client, 'client', $data['description'], ['from' => null, 'to' => Complaint::STATUS_REQUESTED]);

                return $complaint->fresh();
            });
        } catch (\Throwable $e) {
            Storage::disk('public')->delete($paths);
            throw $e;
        }

        $this->buyer($complaint, 'received');
        $this->seller($complaint, 'requested');
        $this->admin($complaint, 'requested');

        return $complaint;
    }

    private function choiceColumns(array $choice): array
    {
        return [
            'new_product_id'       => $choice['product']->id,
            'new_variant_id'       => $choice['variant']?->id,
            'same_item'            => $choice['option']['same_item'],
            'new_label'            => mb_substr($choice['label'], 0, 255),
            'new_image_url'        => $choice['image_url'],
            'new_preparation_days' => $choice['product']->is_made_to_order ? (int) $choice['product']->preparation_days : null,
            'parcel_size'          => $choice['parcel_size'],
        ];
    }

    // ── The one transition ──────────────────────────────────────────────────

    /**
     * @param array $extra complaint columns written with the move
     * @param array $meta  kept on the history row (with from / to)
     * @param array $opts  restock: put the returned item back (default: unless defective)
     */
    private function transition(Complaint $complaint, string $to, ?User $actor, string $role, ?string $note = null, array $extra = [], array $meta = [], array $opts = []): Complaint
    {
        $stock = [];
        $fresh = DB::transaction(function () use ($complaint, $to, $actor, $role, $note, $extra, $meta, $opts, &$stock) {
            $c = Complaint::whereKey($complaint->id)->lockForUpdate()->firstOrFail();
            $x = ExchangeRequest::where('complaint_id', $c->id)->lockForUpdate()->firstOrFail();
            if (!$c->canTransitionTo($to)) {
                throw new ExchangeException(__('messages.complaint.invalid_transition', [
                    'from' => __("statuses.return.{$c->status}"), 'to' => __("statuses.return.{$to}"),
                ]), 'transition');
            }
            $from = $c->status;
            $c->forceFill(['status' => $to] + $extra)->save();
            $this->returns()->event($c, $to, $actor, $role, $note, ['from' => $from, 'to' => $to] + $meta);

            switch ($to) {
                case Complaint::STATUS_ADMIN_APPROVED:
                    $stock[] = $this->reserve($x);
                    break;
                case Complaint::STATUS_REJECTED:
                case Complaint::STATUS_CANCELLED:
                case Complaint::STATUS_EXCHANGE_FAILED:
                    $stock[] = $this->release($x);
                    break;
                case Complaint::STATUS_EXCHANGED:
                    $this->settle($c, $x, $actor);
                    break;
                case Complaint::STATUS_EXCHANGE_RETURNED:
                    $restock = $opts['restock'] ?? ($c->complaint_type !== 'damaged_product');
                    if ($restock) {
                        $stock[] = $this->restockOld($c, $x);
                    } else {
                        $this->returns()->event($c, 'old_item_not_restocked', $actor, $role, null);
                    }
                    break;
            }

            return $c->fresh();
        });

        $this->afterStock(array_filter($stock));

        return $fresh;
    }

    /** Takes the new units off the shelf (once). */
    private function reserve(ExchangeRequest $x): ?array
    {
        if ($x->stockHeld()) {
            return null;
        }
        // Made to order: the new unit is produced for this exchange, nothing to hold
        if (Product::withTrashed()->find($x->new_product_id)?->isMadeToOrder()) {
            return null;
        }
        try {
            app(OrderStock::class)->reserve($x->new_variant_id ? (int) $x->new_variant_id : null, (int) $x->new_product_id, $x->quantity, $x->new_label);
        } catch (InsufficientStock $e) {
            throw new ExchangeException(__('exchange.errors.stock_at_approval', ['item' => $x->new_label, 'left' => $e->available]), 'out_of_stock');
        }
        $x->update(['stock_reserved_at' => now(), 'stock_released_at' => null]);
        ComplaintItem::where('complaint_id', $x->complaint_id)->update(['replacement_reserved_at' => now(), 'replacement_released_at' => null]);

        return ['sold', (int) $x->new_product_id, $x->new_variant_id ? (int) $x->new_variant_id : null];
    }

    private function release(ExchangeRequest $x): ?array
    {
        if (!$x->stockHeld()) {
            return null;
        }
        $x->new_variant_id
            ? DB::table('product_variants')->where('id', $x->new_variant_id)->increment('stock', $x->quantity)
            : DB::table('products')->where('id', $x->new_product_id)->increment('stock', $x->quantity);
        $x->update(['stock_released_at' => now()]);
        ComplaintItem::where('complaint_id', $x->complaint_id)->update(['replacement_released_at' => now()]);
        $this->returns()->event($x->complaint, 'replacement_released', null, 'system', null);

        return ['restocked', (int) $x->new_product_id, $x->new_variant_id ? (int) $x->new_variant_id : null];
    }

    private function restockOld(Complaint $c, ExchangeRequest $x): ?array
    {
        if ($x->old_item_restocked_at || !$x->old_product_id) {
            return null;
        }
        // Sold made to order: its stock was never taken, so the returned unit adds none
        if (OrderStock::neverTaken($x->order_item_id ? (int) $x->order_item_id : null)) {
            $x->update(['old_item_restocked_at' => now()]);
            ComplaintItem::where('complaint_id', $c->id)->update(['restocked_quantity' => 0, 'restocked_at' => now()]);
            return null;
        }
        $variant = $x->old_variant_id && DB::table('product_variants')->where('id', $x->old_variant_id)->exists() ? (int) $x->old_variant_id : null;
        if ($x->old_variant_id && !$variant) {
            return null;   // the variant no longer exists: nothing to put back on
        }
        $variant
            ? DB::table('product_variants')->where('id', $variant)->increment('stock', $x->quantity)
            : DB::table('products')->where('id', $x->old_product_id)->increment('stock', $x->quantity);
        $x->update(['old_item_restocked_at' => now()]);
        ComplaintItem::where('complaint_id', $c->id)->update([
            'condition' => Complaint::CONDITION_RESALEABLE, 'restocked_quantity' => $x->quantity, 'restocked_at' => now(),
        ]);

        return ['restocked', (int) $x->old_product_id, $variant];
    }

    private function afterStock(array $moves): void
    {
        $alerts = app(StockAlertService::class);
        foreach ($moves as [$kind, $productId, $variantId]) {
            $kind === 'sold'
                ? $alerts->recordSales([['product_id' => $productId, 'variant_id' => $variantId]])
                : $alerts->restocked($productId, $variantId);
        }
    }

    /** Books the exchange once: carrier cost, fee, the seller's charge and credit. */
    private function settle(Complaint $c, ExchangeRequest $x, ?User $actor): void
    {
        if ($x->credited_at) {
            return;
        }
        $charge = $x->sellerCharge();
        ComplaintCost::firstOrCreate(
            ['complaint_id' => $c->id, 'kind' => ComplaintCost::KIND_EXCHANGE, 'intigo_nid' => $c->intigo_exchange_nid],
            [
                'size' => $x->parcel_size, 'intigo_cost' => $x->intigo_cost, 'recovered_client' => $x->client_fee,
                'recovered_seller' => $charge, 'payer' => $charge > 0 ? 'seller' : 'client', 'booked_at' => now(),
            ]
        );
        $platformSeller = $x->seller_id === null || PlatformUser::isPlatform((int) $x->seller_id);
        if (!$platformSeller) {
            if ($charge > 0) {
                $this->adjustment($c, $x, SellerAdjustment::TYPE_EXCHANGE_SHIPPING, -$charge, "Exchange parcel {$c->reference} (" . $c->getTypeLabel() . ')', $actor);
            }
            if (Millimes::of($x->seller_credit) > 0) {
                $this->adjustment($c, $x, SellerAdjustment::TYPE_EXCHANGE_DIFFERENCE, (float) $x->seller_credit,
                    "Exchange {$c->reference}: price difference " . $x->seller_difference . ' DT minus commission ' . $x->commission_amount . ' DT', $actor);
            }
        }
        $x->update(['credited_at' => now()]);
    }

    private function adjustment(Complaint $c, ExchangeRequest $x, string $type, float $amount, string $description, ?User $actor): void
    {
        SellerAdjustment::firstOrCreate(
            ['complaint_id' => $c->id, 'type' => $type],
            [
                'seller_id' => $x->seller_id, 'seller_order_id' => $x->seller_order_id, 'amount' => round($amount, 3),
                'description' => $description, 'created_by' => $actor?->id,
            ]
        );
    }

    // ── Client and admin decisions ──────────────────────────────────────────

    public function approve(Complaint $c, User $admin, ?string $note): Complaint
    {
        $this->assertStatus($c, [Complaint::STATUS_REQUESTED]);
        $x = $c->exchange()->firstOrFail();
        $this->assertStillSellable($x);

        $c = $this->transition($c, Complaint::STATUS_ADMIN_APPROVED, $admin, 'admin', $note, [
            'admin_decided_by' => $admin->id, 'admin_decided_at' => now(), 'admin_note' => $note,
        ]);
        $this->buyer($c, 'approved');
        $this->seller($c, 'approved');

        return $c;
    }

    private function assertStillSellable(ExchangeRequest $x): void
    {
        $product = \App\Models\Product::find($x->new_product_id);
        $variantOk = !$x->new_variant_id || DB::table('product_variants')->where('id', $x->new_variant_id)->where('is_active', true)->exists();
        if (!$product || !$product->is_active || !$product->is_approved || !$variantOk || !$this->catalog->sellerIsActive($x->seller_id ? (int) $x->seller_id : null)) {
            throw new ExchangeException(__('exchange.errors.unavailable_at_approval', ['item' => $x->new_label]), 'unavailable');
        }
    }

    public function reject(Complaint $c, User $admin, string $reason): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_REJECTED, $admin, 'admin', $reason, [
            'rejection_reason' => $reason, 'admin_decided_by' => $admin->id, 'admin_decided_at' => now(), 'resolved_at' => now(),
        ]);
        $this->buyer($c, 'rejected');
        $this->seller($c, 'rejected');

        return $c;
    }

    public function adminCancel(Complaint $c, User $admin, string $reason): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_CANCELLED, $admin, 'admin', $reason, [
            'admin_note' => $reason, 'rejection_reason' => $reason, 'resolved_at' => now(),
        ]);
        $this->buyer($c, 'cancelled');
        $this->seller($c, 'cancelled');

        return $c;
    }

    public function clientCancel(Complaint $c, ?User $client): Complaint
    {
        if ($c->status !== Complaint::STATUS_REQUESTED) {
            throw new ExchangeException(__('messages.complaint.cannot_cancel'), 'transition');
        }
        $c = $this->transition($c, Complaint::STATUS_CANCELLED, $client, 'client', null, ['resolved_at' => now()]);
        $this->buyer($c, 'cancelled');
        $this->seller($c, 'cancelled');
        $this->admin($c, 'cancelled_by_client');

        return $c;
    }

    /** The admin waives or changes the client fee, before approving. */
    public function updateFee(Complaint $c, User $admin, string $fee, string $note): Complaint
    {
        $feeM = Millimes::of($fee);
        $c = DB::transaction(function () use ($c, $admin, $feeM, $note) {
            $c = Complaint::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($c, [Complaint::STATUS_REQUESTED]);
            $x = ExchangeRequest::where('complaint_id', $c->id)->lockForUpdate()->firstOrFail();
            $from = (string) $x->client_fee;
            $x->update(['client_fee' => Millimes::toDecimal($feeM), 'fee_waived' => $feeM === 0 && $x->sellerAtFault(), 'fee_note' => $note]);
            $c->update(['exchange_fee' => Millimes::toDecimal($feeM)]);
            $this->returns()->event($c, 'exchange_fee_changed', $admin, 'admin', $note, ['from' => $from, 'to' => Millimes::toDecimal($feeM)]);
            return $c->fresh();
        });
        $this->buyer($c, 'fee_changed');

        return $c;
    }

    /** Another eligible item from the same list, checked again; the fees stay as they are. */
    public function changeReplacement(Complaint $c, User $admin, int $productId, ?int $variantId, ?string $note): Complaint
    {
        $stock = [];
        $c = DB::transaction(function () use ($c, $admin, $productId, $variantId, $note, &$stock) {
            $c = Complaint::whereKey($c->id)->lockForUpdate()->firstOrFail();
            $this->assertStatus($c, [Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED]);
            $x = ExchangeRequest::where('complaint_id', $c->id)->lockForUpdate()->firstOrFail();
            $held = $x->stockHeld();
            $stock[] = $this->release($x);

            $ctx = $this->catalog->contextFor($x->orderItem()->firstOrFail(), $x->quantity, $c->complaint_type);
            $choice = $this->catalog->resolve($ctx, $productId, $variantId, true);
            $f = $this->figures($ctx, $choice, $x);
            $from = $x->new_label;
            $x->update($this->choiceColumns($choice) + $f);
            $c->update(['fee_size' => $choice['parcel_size']]);
            ComplaintItem::where('complaint_id', $c->id)->update([
                'replacement_variant_id' => $choice['variant']?->id, 'replacement_label' => mb_substr($choice['label'], 0, 191),
            ]);
            $this->returns()->event($c, 'exchange_replacement_changed', $admin, 'admin', $note, ['from' => $from, 'to' => $choice['label']]);
            // An approved exchange holds the new choice (a made-to-order one held nothing before)
            if ($held || $c->status === Complaint::STATUS_ADMIN_APPROVED) {
                $stock[] = $this->reserve($x->fresh());
            }
            return $c->fresh();
        });
        $this->afterStock(array_filter($stock));
        $this->buyer($c, 'replacement_changed');
        if ($c->status === Complaint::STATUS_ADMIN_APPROVED) {
            $this->seller($c, 'approved');
        }

        return $c;
    }

    // ── Seller ──────────────────────────────────────────────────────────────

    /** "Mark exchange parcel as prepared": the parcel is then booked off the request. */
    public function sellerPrepared(Complaint $c, User $seller): Complaint
    {
        if ($c->status === Complaint::STATUS_REQUESTED) {
            throw new ExchangeException(__('exchange.errors.awaiting_admin'), 'awaiting_admin');
        }
        $this->assertStatus($c, [Complaint::STATUS_ADMIN_APPROVED]);
        $c = $this->transition($c, Complaint::STATUS_EXCHANGE_PREPARING, $seller, 'seller', null, [
            'exchange_sync_status' => null, 'exchange_sync_error' => null,
        ]);
        ExchangeRequest::where('complaint_id', $c->id)->update(['prepared_at' => now()]);
        SendExchangeParcel::dispatchSafely($c->id);

        return $c->fresh();
    }

    public function sellerProblem(Complaint $c, User $seller, string $note): Complaint
    {
        $this->assertStatus($c, [Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING]);
        ExchangeRequest::where('complaint_id', $c->id)->update(['seller_problem_at' => now(), 'seller_problem_note' => $note]);
        $this->returns()->event($c, 'exchange_seller_problem', $seller, 'seller', $note);
        $this->admin($c, 'seller_problem');

        return $c->fresh();
    }

    /** The shared slip is there for the seller to print: the normal-order bordereau notice. */
    public function notifySlip(Complaint $c, bool $updated): void
    {
        try {
            if ($c->seller_id && !PlatformUser::isPlatform((int) $c->seller_id) && ($seller = User::find($c->seller_id))) {
                $seller->notify(new SellerExchangeSlipNotification($c, (string) $c->exchange->slip_path, $updated));
            }
        } catch (\Throwable $e) {
            Log::error('[Exchange] slip notification failed: ' . $e->getMessage());
        }
    }

    // ── Parcel ──────────────────────────────────────────────────────────────

    /** The exchange parcel exists at the delivery company (API, or pasted by the admin). */
    public function shipped(Complaint $c, ?User $actor, string $role, string $nid, string $source): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_EXCHANGE_IN_TRANSIT, $actor, $role, null, [
            'intigo_exchange_nid'          => $nid,
            'exchange_sync_status'         => $source === 'api' ? Complaint::EXCHANGE_SENT : Complaint::EXCHANGE_MANUAL,
            'exchange_sync_error'          => null,
            'intigo_exchange_status_code'  => null,
            'intigo_exchange_status_label' => null,
            'intigo_exchange_status_at'    => null,
            'exchange_shipped_at'          => now(),
            'exchange_failed_at'           => null,
        ], ['nid' => $nid, 'source' => $source, 'cod' => $c->exchangeCod()]);
        $this->buyer($c, 'exchange_in_transit');
        $this->seller($c, 'shipped');

        return $c;
    }

    /** New item delivered, cash collected, old item picked up. Safe to call twice. */
    public function delivered(Complaint $c, ?User $actor, string $role, ?string $note = null): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_EXCHANGED, $actor, $role, $note, ['exchanged_at' => now()]);
        $this->buyer($c, 'exchanged');
        $this->seller($c, 'exchanged');

        return $c;
    }

    public function failed(Complaint $c, ?User $actor, string $role, ?string $note = null): Complaint
    {
        $c = DB::transaction(function () use ($c, $actor, $role, $note) {
            $c = $this->transition($c, Complaint::STATUS_EXCHANGE_FAILED, $actor, $role, $note, ['exchange_failed_at' => now()]);
            // The delivery company bills the undelivered parcel; nothing is recovered, nothing credited
            $refused = Millimes::toFloat(app(DeliverySettings::class)->refusedFee($c->fee_size));
            ComplaintCost::firstOrCreate(
                ['complaint_id' => $c->id, 'kind' => ComplaintCost::KIND_EXCHANGE_FAILED, 'intigo_nid' => $c->intigo_exchange_nid],
                ['size' => $c->fee_size, 'intigo_cost' => $refused, 'recovered_client' => 0, 'recovered_seller' => 0, 'payer' => null, 'booked_at' => now()]
            );
            return $c;
        });
        $this->buyer($c, 'exchange_failed');
        $this->seller($c, 'failed');
        $this->admin($c, 'failed');

        return $c;
    }

    /** After a failure: hold the new item again and let the seller prepare a new parcel. */
    public function retryFailed(Complaint $c, User $admin, ?string $note): Complaint
    {
        $this->assertStatus($c, [Complaint::STATUS_EXCHANGE_FAILED]);
        $this->assertStillSellable($c->exchange()->firstOrFail());
        $c = $this->transition($c, Complaint::STATUS_ADMIN_APPROVED, $admin, 'admin', $note, [
            'exchange_sync_status' => null, 'exchange_sync_error' => null, 'exchange_failed_at' => null,
        ]);
        $this->buyer($c, 'approved_again');
        $this->seller($c, 'approved');

        return $c;
    }

    // ── Old item and closing ────────────────────────────────────────────────

    /** The old item is back at the seller. $restock null: unless it is defective. */
    public function oldItemReturned(Complaint $c, User $actor, string $role, ?bool $restock = null, ?string $note = null): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_EXCHANGE_RETURNED, $actor, $role, $note, [
            'old_item_received_at' => now(), 'received_at' => now(), 'received_by' => $actor->id,
        ], [], $restock === null ? [] : ['restock' => $restock]);
        $this->seller($c, 'returned');
        if ($role === 'seller') {
            $this->admin($c, 'old_item_returned');
        }

        return $c;
    }

    public function complete(Complaint $c, User $admin, ?string $note = null): Complaint
    {
        $c = $this->transition($c, Complaint::STATUS_EXCHANGE_COMPLETED, $admin, 'admin', $note, ['resolved_at' => now()]);
        $this->buyer($c, 'exchange_completed');

        return $c;
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function assertStatus(Complaint $c, array $allowed): void
    {
        if (!$c->isSmartExchange() || !in_array($c->status, $allowed, true)) {
            throw new ExchangeException(__('exchange.errors.wrong_step', ['status' => __("statuses.return.{$c->status}")]), 'transition');
        }
    }

    private function returns(): ReturnService
    {
        return app(ReturnService::class);
    }

    private function buyer(Complaint $c, string $event): void
    {
        $this->returns()->notifyBuyer($c, $event);
    }

    private function seller(Complaint $c, string $event): void
    {
        try {
            if ($c->seller_id && !PlatformUser::isPlatform((int) $c->seller_id) && ($seller = User::find($c->seller_id))) {
                $seller->notify(new SellerExchangeNotification($c->fresh(), $event));
            }
        } catch (\Throwable $e) {
            Log::error("[Exchange] seller notification {$event} failed: " . $e->getMessage());
        }
    }

    public function admin(Complaint $c, string $event): void
    {
        try {
            Notification::send($this->admins(), new AdminExchangeNotification($c->fresh(), $event));
        } catch (\Throwable $e) {
            Log::error("[Exchange] admin notification {$event} failed: " . $e->getMessage());
        }
    }

    private function admins(): Collection
    {
        return User::where('role', 'admin')->where('is_active', true)->get();
    }
}
