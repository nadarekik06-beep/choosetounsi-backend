<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class QuantityOffer extends Model
{
    use SoftDeletes;

    public const PRESET_SECOND = 'second_discount';   // "2e article à -X %"
    public const PRESET_THIRD  = 'third_free';        // "2 achetés = 3e offert"
    public const PRESET_PRICE  = 'quantity_price';    // "Prix par quantité"
    public const PRESETS = [self::PRESET_SECOND, self::PRESET_THIRD, self::PRESET_PRICE];

    public const MAX_QUANTITY = 4;

    protected $fillable = [
        'product_id', 'seller_id', 'preset', 'is_active', 'starts_at', 'ends_at',
        'disabled_by_admin_at', 'created_by_role', 'created_by_id',
    ];

    protected $casts = [
        'is_active'            => 'boolean',
        'starts_at'            => 'datetime',
        'ends_at'              => 'datetime',
        'disabled_by_admin_at' => 'datetime',
    ];

    public function tiers()
    {
        return $this->hasMany(QuantityOfferTier::class)->orderBy('quantity');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function seller()
    {
        return $this->belongsTo(User::class, 'seller_id');
    }

    /** Switched on, not disabled by the admin, inside its dates. */
    public function scopeLiveAt($query, CarbonInterface $at)
    {
        return $query->where('is_active', true)->whereNull('disabled_by_admin_at')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $at))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $at));
    }

    /** active | scheduled | ended | paused | disabled */
    public function status(?CarbonInterface $at = null): string
    {
        $at ??= now();
        return match (true) {
            $this->disabled_by_admin_at !== null             => 'disabled',
            !$this->is_active                                => 'paused',
            $this->ends_at !== null && $this->ends_at <= $at => 'ended',
            $this->starts_at !== null && $this->starts_at > $at => 'scheduled',
            default                                          => 'active',
        };
    }
}
