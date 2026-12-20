<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Models\Concerns\HasTranslations;

class Subcategory extends Model
{
    use HasFactory, HasTranslations;

    protected $translatable = ['name'];

    protected $fillable = [
        'category_id', 'name', 'name_ar', 'name_fr', 'slug', 'icon', 'image', 'is_active', 'order', 'no_changed_mind_return',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'no_changed_mind_return' => 'boolean',
    ];

    // ── Relationships ──────────────────────────────────────────────────────

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function products()
    {
        return $this->hasMany(Product::class);
    }

    /**
     * ALL attributes linked to this subcategory.
     * Pivot carries: is_required, is_variant, order
     */
    public function attributes()
    {
        return $this->belongsToMany(
            Attribute::class,
            'subcategory_attributes',
            'subcategory_id',
            'attribute_id'
        )
        ->withPivot('is_required', 'is_variant', 'order')
        ->with('options')
        ->orderBy('subcategory_attributes.order');
    }

    /**
     * Only the attributes marked as variant axes for this subcategory.
     * These generate the combination matrix (Color×Size, RAM×Storage, etc.)
     */
    public function variantAttributes()
    {
        return $this->belongsToMany(
            Attribute::class,
            'subcategory_attributes',
            'subcategory_id',
            'attribute_id'
        )
        ->wherePivot('is_variant', true)
        ->withPivot('is_required', 'is_variant', 'order')
        ->with('options')
        ->orderBy('subcategory_attributes.order');
    }

    /**
     * Only informational (non-variant) attributes.
     */
    public function infoAttributes()
    {
        return $this->belongsToMany(
            Attribute::class,
            'subcategory_attributes',
            'subcategory_id',
            'attribute_id'
        )
        ->wherePivot('is_variant', false)
        ->withPivot('is_required', 'is_variant', 'order')
        ->with('options')
        ->orderBy('subcategory_attributes.order');
    }
}