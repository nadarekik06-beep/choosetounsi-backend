<?php

namespace App\Models;

use App\Support\Millimes;
use Illuminate\Database\Eloquent\Model;

class QuantityOfferTier extends Model
{
    public const PERCENT = 'percent_unit';
    public const TOTAL   = 'total_price';

    public $timestamps = false;

    protected $fillable = ['quantity', 'type', 'value', 'parcel_size'];

    protected $casts = ['quantity' => 'integer', 'value' => 'decimal:3'];

    /** The calculator's form: a percent as a number, a total price in millimes. */
    public function toRule(): array
    {
        return [
            'quantity'    => (int) $this->quantity,
            'type'        => $this->type,
            'value'       => $this->type === self::TOTAL ? Millimes::of($this->value) : (float) $this->value,
            'parcel_size' => $this->parcel_size,
        ];
    }
}
