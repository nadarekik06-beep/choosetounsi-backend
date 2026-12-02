<?php

namespace App\Models;

use App\Support\Millimes;
use Illuminate\Database\Eloquent\Model;

/**
 * The smart exchange of one order line (1:1 with its complaint): what was
 * chosen and every amount, frozen when the client asked. The status and the
 * timeline are the complaint's. Written only by App\Services\Exchanges\ExchangeService.
 */
class ExchangeRequest extends Model
{
    public const REASON_CLIENT       = 'client';
    public const REASON_SELLER_FAULT = 'seller_fault';

    protected $guarded = ['id'];

    protected $casts = [
        'quantity'              => 'integer',
        'same_item'             => 'boolean',
        'fee_waived'            => 'boolean',
        'new_preparation_days'  => 'integer',
        'paid_unit_price'       => 'decimal:3',
        'new_unit_price'        => 'decimal:3',
        'price_difference'      => 'decimal:3',
        'default_fee'           => 'decimal:3',
        'client_fee'            => 'decimal:3',
        'intigo_cost'           => 'decimal:3',
        'seller_difference'     => 'decimal:3',
        'commission_rate'       => 'decimal:2',
        'commission_amount'     => 'decimal:3',
        'seller_credit'         => 'decimal:3',
        'stock_reserved_at'     => 'datetime',
        'stock_released_at'     => 'datetime',
        'old_item_restocked_at' => 'datetime',
        'prepared_at'           => 'datetime',
        'credited_at'           => 'datetime',
        'seller_problem_at'     => 'datetime',
        'slip_uploaded_at'      => 'datetime',
        'slip_shared'           => 'boolean',
        'whatsapp_sent_at'      => 'datetime',
        'whatsapp_count'        => 'integer',
    ];

    protected $hidden = ['slip_path'];

    public function complaint() { return $this->belongsTo(Complaint::class); }
    public function orderItem() { return $this->belongsTo(OrderItem::class); }

    public function sellerAtFault(): bool
    {
        return $this->reason_type === self::REASON_SELLER_FAULT;
    }

    /** Cash the delivery agent collects with the new item: difference + client fee. */
    public function cod(): float
    {
        return Millimes::toFloat(Millimes::of($this->price_difference) + Millimes::of($this->client_fee));
    }

    /** The Intigo cost the seller pays: only when at fault and the client's fee was waived. */
    public function sellerCharge(): float
    {
        return $this->sellerAtFault() && Millimes::of($this->client_fee) === 0 ? (float) $this->intigo_cost : 0.0;
    }

    public function stockHeld(): bool
    {
        return $this->stock_reserved_at !== null && $this->stock_released_at === null;
    }
}
