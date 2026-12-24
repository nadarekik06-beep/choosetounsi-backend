<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Cart extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'guest_token',   // guest cart (no account): the browser's X-Cart-Token
        // ── Product row fields ──
        'product_id',
        'variant_id',
        'promotion_id_snapshot', // promotion the row was added with ("promotion ended" notice only)
        'promo_price_snapshot',  // price shown when added (never charged)
        // ── Pack row fields (new) ──
        'pack_id',
        'pack_price_snapshot',
        'pack_name',
        'pack_selections',
        // ── Shared ──
        'quantity',
    ];

    protected $casts = [
        'quantity'             => 'integer',
        'variant_id'           => 'integer',
        'pack_id'              => 'integer',
        'pack_price_snapshot'  => 'float',
        'promo_price_snapshot' => 'float',
        'promotion_id_snapshot'=> 'integer',
        'pack_selections'      => 'array',   // auto JSON encode/decode
    ];

    // ── Relationships ──────────────────────────────────────────────────────────

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class, 'variant_id');
    }

    /** Neither a product nor a pack: its pack was deleted. */
    public function isOrphan(): bool
    {
        return $this->product_id === null && $this->pack_id === null;
    }

    // New: pack relationship
    public function pack()
    {
        return $this->belongsTo(Pack::class);
    }

    // ── Helpers ────────────────────────────────────────────────────────────────

    /**
     * Returns true if this cart row represents a pack bundle,
     * false if it represents a regular product.
     */
    public function isPack(): bool
    {
        return $this->pack_id !== null;
    }
}