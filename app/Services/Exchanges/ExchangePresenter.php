<?php

namespace App\Services\Exchanges;

use App\Models\Complaint;
use App\Models\ComplaintCost;
use App\Models\ExchangeRequest;
use App\Models\SellerAdjustment;
use App\Services\Intigo\ExchangeSender;
use App\Services\Orders\DeliveryDocumentService;
use App\Services\Orders\WhatsApp\SellerWhatsAppNotifier;
use App\Services\Returns\ReturnPresenter;
use App\Services\Payments\WhatsApp;
use App\Support\SellerPickup;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * What each audience sees of an exchange. Every screen speaks in "stages", the
 * one status set of the platform:
 *
 *   requested · approved · rejected · cancelled · preparing · shipped ·
 *   exchanged · returned_to_seller · completed · exchange_failed
 *
 * The client never sees commission, the delivery company's price or internal
 * notes; the seller never sees the platform's fees.
 */
class ExchangePresenter
{
    private const STAGES = [
        Complaint::STATUS_REQUESTED           => 'requested',
        Complaint::STATUS_ADMIN_APPROVED      => 'approved',
        Complaint::STATUS_REJECTED            => 'rejected',
        Complaint::STATUS_CANCELLED           => 'cancelled',
        Complaint::STATUS_EXCHANGE_PREPARING  => 'preparing',
        Complaint::STATUS_EXCHANGE_IN_TRANSIT => 'shipped',
        Complaint::STATUS_EXCHANGED           => 'exchanged',
        Complaint::STATUS_EXCHANGE_RETURNED   => 'returned_to_seller',
        Complaint::STATUS_EXCHANGE_COMPLETED  => 'completed',
        Complaint::STATUS_EXCHANGE_FAILED     => 'exchange_failed',
        // Exchanges filed before the smart flow (markers on order pages)
        Complaint::STATUS_SELLER_ACCEPTED     => 'requested',
        Complaint::STATUS_SELLER_REJECTED     => 'requested',
        Complaint::STATUS_ESCALATED           => 'requested',
        Complaint::STATUS_CLOSED              => 'completed',
    ];

    /** Stages whose old item has really been swapped. */
    private const SWAPPED = ['exchanged', 'returned_to_seller', 'completed'];

    /** History rows the seller may read. */
    private const SELLER_HIDDEN_EVENTS = ['exchange_fee_changed', 'exchange_whatsapp_sent'];

    public static function stage(string $status): string
    {
        return self::STAGES[$status] ?? $status;
    }

    public static function statusOf(string $stage): ?string
    {
        $status = array_search($stage, self::STAGES, true);
        return $status === false ? null : $status;
    }

    /** Requested → Confirmed → Being prepared → On the way → Exchanged. */
    public static function tracker(Complaint $c, $events): array
    {
        $path = [
            Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING,
            Complaint::STATUS_EXCHANGE_IN_TRANSIT, Complaint::STATUS_EXCHANGED,
        ];
        $at = fn (string $status) => optional($events->where('status', $status)->last())->created_at;
        $done = in_array($c->status, [Complaint::STATUS_EXCHANGED, Complaint::STATUS_EXCHANGE_RETURNED, Complaint::STATUS_EXCHANGE_COMPLETED], true);
        $failed = $c->status === Complaint::STATUS_EXCHANGE_FAILED;
        $stopped = in_array($c->status, [Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED], true);

        $current = $done || $failed ? 4 : array_search($c->status, $path, true);
        if ($current === false) {
            $current = -1;
            foreach ($path as $i => $step) {
                if ($events->firstWhere('status', $step)) $current = $i;
            }
        }

        $steps = [];
        foreach ($path as $i => $step) {
            if ($stopped && $i > $current) continue;
            $status = $failed && $i === 4 ? Complaint::STATUS_EXCHANGE_FAILED : $step;
            $steps[] = [
                'key' => $step, 'status' => $status, 'at' => $at($status),
                'done' => $stopped || $done || $i < $current,
                'current' => !$done && !$stopped && $i === $current,
                'skipped' => false,
            ];
        }
        if ($stopped) {
            $steps[] = ['key' => $c->status, 'status' => $c->status, 'at' => $at($c->status) ?? $c->resolved_at, 'done' => true, 'current' => true, 'skipped' => false];
        }
        return $steps;
    }

    // ── Client ──────────────────────────────────────────────────────────────

    public static function client(Complaint $c): ?array
    {
        $x = $c->exchange;
        if (!$x) {
            return null;
        }
        $events = $c->relationLoaded('events') ? $c->events : $c->events()->get();
        return [
            'stage'      => self::stage($c->status),
            'quantity'   => $x->quantity,
            'old'        => ['name' => $x->old_label, 'image_url' => $x->old_image_url, 'unit_price' => (float) $x->paid_unit_price],
            'new'        => [
                'name' => $x->new_label, 'image_url' => $x->new_image_url, 'unit_price' => (float) $x->new_unit_price,
                'same_item' => $x->same_item, 'preparation_days' => $x->new_preparation_days,
            ],
            'price_difference' => (float) $x->price_difference,
            'exchange_fee'     => (float) $x->client_fee,
            'fee_waived'       => (float) $x->client_fee === 0.0,
            'total_to_pay'     => $x->cod(),
            'rejection_reason' => in_array($c->status, [Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED], true) ? $c->rejection_reason : null,
            'can_cancel'       => $c->status === Complaint::STATUS_REQUESTED,
            'tracker'          => self::tracker($c, $events),
        ];
    }

    // ── Seller ──────────────────────────────────────────────────────────────

    public static function seller(Complaint $c, bool $detail = false): array
    {
        // Allow-list: no client name, phone, address or area. The delivery is Choose'Tounsi's business.
        $x = $c->exchange;
        $order = $c->order;
        $approvedOnce = $c->admin_decided_at !== null && !in_array($c->status, [Complaint::STATUS_REQUESTED, Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED], true);
        $data = [
            'id'            => $c->id,
            'reference'     => $c->reference,
            'status'        => $c->status,
            'stage'         => self::stage($c->status),
            'order_id'      => $c->order_id,
            'order_number'  => $order?->order_number,
            'seller_order_id' => $x->seller_order_id,
            'created_at'    => $c->created_at,
            'quantity'      => $x->quantity,
            'complaint_type' => $c->complaint_type,
            'reason_label'  => $c->getTypeLabel(),
            'reason_type'   => $x->reason_type,
            'new_item'      => ['label' => $x->new_label, 'image_url' => $x->new_image_url, 'same_item' => $x->same_item, 'preparation_days' => $x->new_preparation_days],
            'old_item'      => ['label' => $x->old_label, 'image_url' => $x->old_image_url],
            'can_prepare'        => $c->status === Complaint::STATUS_ADMIN_APPROVED,
            'awaiting_admin'     => $c->status === Complaint::STATUS_REQUESTED,
            'can_confirm_return' => $c->status === Complaint::STATUS_EXCHANGED,
            'can_report_problem' => in_array($c->status, [Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING], true),
            // A slip the admin attached by hand is only handed over when they chose to share it
            'slip_available'     => $approvedOnce,
            'tracking'           => $c->intigo_exchange_nid,
            'parcel_pending'     => $c->status === Complaint::STATUS_EXCHANGE_PREPARING,
        ];
        if (!$detail) {
            return $data;
        }
        $events = $c->events()->get();
        return $data + [
            'description'      => $c->description,
            'image_urls'       => $c->image_urls,
            'rejection_reason' => $c->rejection_reason,
            'problem_note'     => $x->seller_problem_note,
            'carrier_status'   => $c->intigo_exchange_status_label,
            'money'            => [
                'price_difference' => (float) $x->seller_difference,
                'commission_rate'  => (float) $x->commission_rate,
                'commission'       => (float) $x->commission_amount,
                'credit'           => (float) $x->seller_credit,
                'charge'           => $x->sellerCharge(),
                'booked'           => $x->credited_at !== null,
            ],
            'timeline'         => $events->reject(fn ($e) => in_array($e->status, self::SELLER_HIDDEN_EVENTS, true))
                ->map(fn ($e) => [
                    'status' => $e->status, 'at' => $e->created_at, 'by' => $e->actor_role,
                    'note'   => in_array($e->status, [Complaint::STATUS_REQUESTED, Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED, 'exchange_seller_problem'], true) ? $e->note : null,
                ])->values(),
        ];
    }

    // ── Admin ───────────────────────────────────────────────────────────────

    public static function overdue(Complaint $c, $since): bool
    {
        $hours = config("exchanges.overdue_hours.{$c->status}");
        return $hours && $since && \Illuminate\Support\Carbon::parse($since)->lt(now()->subHours($hours));
    }

    /** When the exchange entered its current status. */
    public static function since(Complaint $c, $events)
    {
        return optional($events->where('status', $c->status)->last())->created_at ?? $c->created_at;
    }

    public static function adminRow(Complaint $c): array
    {
        $x = $c->exchange;
        $since = self::since($c, $c->events);
        return [
            'id'           => $c->id,
            'reference'    => $c->reference,
            'status'       => $c->status,
            'stage'        => self::stage($c->status),
            'created_at'   => $c->created_at,
            'since'        => $since,
            'overdue'      => self::overdue($c, $since),
            'seller_fault' => $x->sellerAtFault(),
            'seller_problem' => $x->seller_problem_at !== null,
            'sync_status'  => $c->exchange_sync_status,
            'order_id'     => $c->order_id,
            'order_number' => $c->order?->order_number,
            'client'       => $c->buyerInfo(true),
            'seller'       => ['id' => $c->seller_id, 'name' => $c->seller?->sellerApplication?->business_name ?? $c->seller?->name],
            'old_label'    => $x->old_label,
            'new_label'    => $x->new_label,
            'new_image_url' => $x->new_image_url,
            'quantity'     => $x->quantity,
            'total_to_pay' => $x->cod(),
        ];
    }

    public static function admin(Complaint $c): array
    {
        $c->loadMissing(['order.user', 'user', 'seller.sellerApplication', 'seller.pickupAddress.zone', 'exchange', 'events.actor:id,name,role']);
        $x = $c->exchange;
        Complaint::withItemSnapshots($c);
        $stock = $x->new_variant_id
            ? DB::table('product_variants')->where('id', $x->new_variant_id)->value('stock')
            : DB::table('products')->where('id', $x->new_product_id)->value('stock');
        $documents = app(DeliveryDocumentService::class);
        $preview = $c->status === Complaint::STATUS_EXCHANGE_PREPARING ? app(ExchangeSender::class)->preview($c) : null;

        return self::adminRow($c) + [
            'complaint_type' => $c->complaint_type,
            'reason_label'   => $c->getTypeLabel(),
            'description'    => $c->description,
            'image_urls'     => $c->image_urls,
            'admin_note'     => $c->admin_note,
            'rejection_reason' => $c->rejection_reason,
            'original_item'  => $c->getAttribute('complained_items')[0] ?? null,
            'exchange'       => $x->toArray() + [
                'cod' => $x->cod(), 'seller_charge' => $x->sellerCharge(), 'stock_held' => $x->stockHeld(),
                // Made to order: produced for the exchange, so no stock is held or needed
                'replacement_made_to_order' => (bool) \App\Models\Product::withTrashed()->find($x->new_product_id)?->isMadeToOrder(),
                'live_stock' => $stock === null ? null : (int) $stock, 'has_slip' => $x->slip_path !== null,
                'slip_shared' => (bool) $x->slip_shared,
            ],
            'client_address' => $documents->recipient($c->order),
            'seller_pickup'  => SellerPickup::for($c->seller, $c->seller_id),
            'parcel'         => [
                'tracking' => $c->intigo_exchange_nid, 'sync_status' => $c->exchange_sync_status, 'sync_error' => $c->exchange_sync_error,
                'carrier_code' => $c->intigo_exchange_status_code, 'carrier_status' => $c->intigo_exchange_status_label,
                'carrier_at' => $c->intigo_exchange_status_at, 'problems' => $preview['problems'] ?? [],
            ],
            'timeline'   => $c->events->map(fn ($e) => [
                'status' => $e->status, 'at' => $e->created_at, 'by' => $e->actor?->name, 'role' => $e->actor_role,
                'note' => $e->note, 'from' => $e->meta['from'] ?? null, 'to' => $e->meta['to'] ?? null, 'meta' => $e->meta,
            ])->values(),
            'costs'       => ComplaintCost::where('complaint_id', $c->id)->get(),
            'adjustments' => SellerAdjustment::where('complaint_id', $c->id)->get(),
            'whatsapp'    => self::whatsapp($c),
            'actions'     => self::adminActions($c),
        ];
    }

    public static function adminActions(Complaint $c): array
    {
        $s = $c->status;
        $in = fn (array $list) => in_array($s, $list, true);
        return [
            'approve'            => $s === Complaint::STATUS_REQUESTED,
            'reject'             => $in([Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED]),
            'cancel'             => $in([Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING, Complaint::STATUS_EXCHANGE_FAILED]),
            'update_fee'         => $s === Complaint::STATUS_REQUESTED,
            'change_replacement' => $in([Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED]),
            'retry_send'         => $s === Complaint::STATUS_EXCHANGE_PREPARING && !in_array($c->exchange_sync_status, [Complaint::EXCHANGE_SENDING, Complaint::EXCHANGE_NEEDS_CHECK], true),
            'enter_nid'          => $s === Complaint::STATUS_EXCHANGE_PREPARING,
            'delivered'          => $s === Complaint::STATUS_EXCHANGE_IN_TRANSIT,
            'failed'             => $s === Complaint::STATUS_EXCHANGE_IN_TRANSIT,
            'retry_failed'       => $s === Complaint::STATUS_EXCHANGE_FAILED,
            'mark_returned'      => $s === Complaint::STATUS_EXCHANGED,
            'complete'           => $s === Complaint::STATUS_EXCHANGE_RETURNED,
            'upload_slip'        => $in([Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGE_PREPARING, Complaint::STATUS_EXCHANGE_IN_TRANSIT]),
        ];
    }

    /** "Notify the seller": a wa.me link with the message ready, and whether a reminder is due. */
    public static function whatsapp(Complaint $c): ?array
    {
        if (!in_array($c->status, [Complaint::STATUS_REQUESTED, Complaint::STATUS_ADMIN_APPROVED, Complaint::STATUS_EXCHANGED], true) || !$c->seller) {
            return null;
        }
        $x = $c->exchange;
        [$phone] = SellerWhatsAppNotifier::recipient($c->seller);
        $ar = ($c->seller->preferred_language ?? 'fr') === 'ar';
        $p = [
            'shop'  => $c->seller->sellerApplication?->business_name ?? $c->seller->name,
            'ref'   => $c->reference,
            'order' => (string) $c->order?->order_number,
            'item'  => $x->new_label,
            'old'   => $x->old_label,
            'qty'   => $x->quantity,
            'url'   => rtrim((string) config('app.frontend_url'), '/') . '/seller/exchanges?id=' . $c->id,
        ];
        $template = match ($c->status) {
            Complaint::STATUS_REQUESTED => $ar
                ? "مرحبا {shop}، وصلنا طلب تبديل {ref} (الطلب {order}) : {old} ← {item} × {qty}. في انتظار تأكيدنا. {url}"
                : "Bonjour {shop}, un échange est demandé ({ref}, commande {order}) : {old} → {item} × {qty}. Attendez notre confirmation avant de préparer. {url}",
            Complaint::STATUS_EXCHANGED => $ar
                ? "مرحبا {shop}، التبديل {ref} (الطلب {order}) تم توصيله. المنتج القديم {old} في طريقه إليك : أكّد استلامه. {url}"
                : "Bonjour {shop}, l'échange {ref} (commande {order}) est livré. L'ancien article {old} revient vers vous : confirmez sa réception. {url}",
            default => $ar
                ? "مرحبا {shop}، تم تأكيد التبديل {ref} (الطلب {order}). حضّر : {item} × {qty}، ثم سجّل الطرد كجاهز. {url}"
                : "Bonjour {shop}, l'échange {ref} (commande {order}) est confirmé. Merci de préparer : {item} × {qty}. Le livreur reprendra : {old}. Marquez le colis comme préparé : {url}",
        };
        $text = WhatsApp::render($template, $p);
        $since = self::since($c, $c->events);
        $first = (int) config('exchanges.whatsapp.first_after_hours', 4);
        $repeat = (int) config('exchanges.whatsapp.repeat_hours', 24);
        $due = $c->status === Complaint::STATUS_ADMIN_APPROVED && $since
            && \Illuminate\Support\Carbon::parse($since)->lt(now()->subHours($first))
            && (!$x->whatsapp_sent_at || $x->whatsapp_sent_at->lt(now()->subHours($repeat)));

        return [
            'phone' => $phone, 'text' => $text, 'url' => $phone ? WhatsApp::link($phone, $text) : null,
            'sent_at' => $x->whatsapp_sent_at, 'count' => $x->whatsapp_count, 'reminder_due' => $due,
        ];
    }

    // ── The "exchanged" marker on the original order lines ──────────────────

    /**
     * @param  int[] $orderItemIds
     * @return array<int, array{complaint_id:int, reference:string, stage:string, exchanged:bool, quantity:int, new_label:?string}>
     */
    public static function markers(array $orderItemIds): array
    {
        if (!$orderItemIds) {
            return [];
        }
        return DB::table('complaint_items as ci')
            ->join('complaints as c', 'c.id', '=', 'ci.complaint_id')
            ->whereIn('ci.order_item_id', $orderItemIds)
            ->where('c.resolution_type', Complaint::RESOLUTION_EXCHANGE)
            ->whereNotIn('c.status', [Complaint::STATUS_REJECTED, Complaint::STATUS_CANCELLED])
            ->orderBy('c.id')
            ->get(['ci.order_item_id', 'c.id', 'c.reference', 'c.status', 'ci.quantity', 'ci.replacement_label'])
            ->mapWithKeys(function ($r) {
                $stage = self::stage($r->status);
                return [(int) $r->order_item_id => [
                    'complaint_id' => (int) $r->id, 'reference' => (string) $r->reference, 'stage' => $stage,
                    'exchanged' => in_array($stage, self::SWAPPED, true), 'quantity' => (int) $r->quantity,
                    'new_label' => $r->replacement_label,
                ]];
            })->all();
    }

    /** Sets `exchange` on each order line (models), null when it has none. */
    public static function mark(iterable $items): void
    {
        $items = collect($items);
        $markers = self::markers($items->pluck('id')->filter()->map(fn ($v) => (int) $v)->all());
        foreach ($items as $item) {
            $item->setAttribute('exchange', $markers[(int) $item->id] ?? null);
        }
    }
}
