<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SizingResource extends Model
{
    protected $fillable = ['store_id', 'name', 'kind', 'images', 'standard_size_chart', 'size_guide', 'notes'];

    protected $casts = [
        'images' => 'array',
        'standard_size_chart' => 'array',
        'size_guide' => 'array',
    ];

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function services(): BelongsToMany
    {
        return $this->belongsToMany(Service::class);
    }

    public function packages(): BelongsToMany
    {
        return $this->belongsToMany(ServicePackage::class, 'service_package_sizing_resource');
    }

    public function designs(): BelongsToMany
    {
        return $this->belongsToMany(CatalogItem::class);
    }
}
