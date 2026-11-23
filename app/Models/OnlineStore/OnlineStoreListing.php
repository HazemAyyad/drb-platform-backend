<?php

namespace App\Models\OnlineStore;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OnlineStoreListing extends Model
{
    protected $table = 'online_store_listings';

    protected $fillable = [
        'retail_enabled', 'wholesale_enabled', 'wholesale_min_quantity', 'wholesale_eligibility',
        'product_id', 'name_translations', 'description_translations', 'badge_translations',
        'detail_presentation',
        'is_featured', 'is_new', 'show_on_home', 'show_as_offer', 'sort_order',
        'online_stock_limit', 'minimum_sale_quantity',
    ];

    protected $casts = [
        'retail_enabled' => 'boolean', 'wholesale_enabled' => 'boolean', 'wholesale_min_quantity' => 'integer',
        'name_translations' => 'array',
        'description_translations' => 'array',
        'badge_translations' => 'array',
        'detail_presentation' => 'array',
        'readiness_issues' => 'array',
        'is_featured' => 'boolean',
        'is_new' => 'boolean',
        'show_on_home' => 'boolean',
        'show_as_offer' => 'boolean',
        'sort_order' => 'integer',
        'online_stock_limit' => 'integer',
        'minimum_sale_quantity' => 'integer',
        'view_count' => 'integer',
        'published_at' => 'datetime',
        'hidden_at' => 'datetime',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class)->withTrashed();
    }

    public function publishedReviews(): HasMany
    {
        return $this->hasMany(OnlineStoreReview::class, 'product_id', 'product_id')
            ->published();
    }

    public function scopeWithPublishedReviewSummary(Builder $query): Builder
    {
        return $query
            ->withCount('publishedReviews')
            ->withAvg('publishedReviews', 'rating');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function mediaPresentations()
    {
        return $this->hasMany(OnlineStoreMediaPresentation::class, 'online_store_listing_id')->orderBy('sort_order')->orderBy('id');
    }
}
