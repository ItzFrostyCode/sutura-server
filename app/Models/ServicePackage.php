<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class ServicePackage extends Model
{
    protected $fillable = [
        'store_id', 'name', 'description', 'service_category', 'image_url', 'bundle_price', 'is_active',
        'measurement_requirement', 'fitting_requirement', 'payment_policy', 'payment_policy_percent',
        'sale_percent', 'sale_starts_at', 'sale_ends_at',
    ];

    protected $casts = [
        'bundle_price' => 'decimal:2',
        'sale_percent' => 'integer',
        'sale_starts_at' => 'date',
        'sale_ends_at' => 'date',
        'is_active' => 'boolean',
    ];

    /** The undiscounted combo price: the bundle price, or its services' current prices. */
    public function baseBundlePrice(): float
    {
        if ($this->bundle_price !== null) {
            return (float) $this->bundle_price;
        }

        $this->loadMissing('services');

        return (float) $this->services->sum(fn (Service $service) => $service->effectivePrice());
    }

    /** The sale price to expose alongside the base price, including for a scheduled future sale. */
    public function discountedBundlePrice(): ?float
    {
        $base = $this->baseBundlePrice();
        if (! $this->sale_percent || $base <= 0) {
            return null;
        }

        return round($base * (100 - $this->sale_percent) / 100, 2);
    }

    /** The bundle price a new order should use right now. */
    public function effectiveBundlePrice(): float
    {
        $base = $this->baseBundlePrice();
        if (! $this->sale_percent || ! $this->saleWindowOpen()) {
            return $base;
        }

        return round($base * (100 - $this->sale_percent) / 100, 2);
    }

    public function saleWindowOpen(): bool
    {
        $today = Carbon::now('Asia/Manila')->toDateString();

        return (! $this->sale_starts_at || $this->sale_starts_at->toDateString() <= $today)
            && (! $this->sale_ends_at || $this->sale_ends_at->toDateString() >= $today);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class, 'service_package_items', 'service_package_id', 'service_id');
    }

    public function sizingResources(): BelongsToMany
    {
        return $this->belongsToMany(SizingResource::class, 'service_package_sizing_resource')->orderBy('name');
    }

    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ServicePackageReview::class);
    }
}
