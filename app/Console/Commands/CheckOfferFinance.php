<?php

namespace App\Console\Commands;

use App\Support\Millimes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * READ ONLY: the finance rules of commission and payout, checked on existing
 * orders. Lists mismatches and never changes anything.
 *
 *   php artisan finance:check              every parcel
 *   php artisan finance:check --offers     only parcels with a quantity offer or a pack
 *   php artisan finance:check --since=2026-12-01
 */
class CheckOfferFinance extends Command
{
    protected $signature = 'finance:check {--offers : only parcels holding a quantity offer or a pack} {--since= : orders placed from this date (Y-m-d)} {--limit=200 : mismatches to print}';

    protected $description = 'Read-only check of client total = payout + commission + delivery, COD and line sums';

    public function handle(): int
    {
        $m = fn ($v) => Millimes::of($v ?? 0);
        $d = fn (int $v) => Millimes::toDecimal($v);
        $found = [];
        $checked = 0;

        $query = DB::table('seller_orders as so')->join('orders as o', 'o.id', '=', 'so.order_id')
            ->whereNotNull('so.platform_delivery_margin')          // older orders have no parcel snapshot
            ->select('so.*', 'o.order_number', 'o.payment_method', 'o.created_at as ordered_at');
        if ($since = $this->option('since')) {
            $query->where('o.created_at', '>=', $since);
        }
        if ($this->option('offers')) {
            $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('order_items as i')->whereColumn('i.seller_order_id', 'so.id')
                ->where(fn ($w) => $w->whereNotNull('i.quantity_offer_id')->orWhereNotNull('i.pack_id')));
        }

        $query->orderBy('so.id')->chunk(500, function ($parcels) use (&$found, &$checked, $m, $d) {
            $lines = DB::table('order_items')->whereIn('seller_order_id', $parcels->pluck('id'))->get()->groupBy('seller_order_id');
            foreach ($parcels as $so) {
                $checked++;
                $add = function (string $rule, int $expected, int $actual) use ($so, &$found, $d) {
                    if ($expected !== $actual) $found[] = [$so->order_number, $so->id, $so->status, $rule, $d($expected), $d($actual)];
                };
                $items    = $lines[$so->id] ?? collect();
                $total    = $m($so->subtotal) - $m($so->discount_amount) + $m($so->delivery_fee);
                $untouched = $so->return_status === null && !in_array($so->status, ['cancelled', 'refused', 'refunded'], true);

                if ($untouched) {
                    $add('client total = payout + commission + delivery', $total,
                        $m($so->seller_net_amount) + $m($so->commission_amount) + $m($so->shipping_cost) + $m($so->platform_delivery_margin));
                    if ($m($so->cod_amount) > 0) {
                        $add('Intigo COD = client total', $total, $m($so->cod_amount));
                    }
                    $add('lines = products subtotal', $m($so->subtotal), $items->sum(fn ($i) => $m($i->total)));
                    $add('line commissions = parcel commission', $m($so->commission_amount), $items->sum(fn ($i) => $m($i->commission_amount)));
                }
                if ($so->status === 'refunded') {
                    $add('fully refunded: no commission', 0, $m($so->commission_amount));
                }
                foreach ($items as $i) {
                    if ($i->net_total === null || $i->commission_percentage === null) continue;
                    $net    = $m($i->net_total);
                    $funded = $m($i->platform_funded_amount);
                    $add("line {$i->id}: commission + seller = price after discount", $net, $m($i->commission_amount) + $m($i->seller_amount));
                    $add("line {$i->id}: commission = rate x price after discount", Millimes::percent($net + $funded, (float) $i->commission_percentage) - $funded, $m($i->commission_amount));
                }
            }
        });

        $this->info("Parcels checked: {$checked}. Mismatches: " . count($found) . '.');
        if (!$found) {
            return self::SUCCESS;
        }
        $this->table(['Order', 'Parcel', 'Status', 'Rule', 'Expected', 'Found'], array_slice($found, 0, (int) $this->option('limit')));
        return self::FAILURE;
    }
}
