<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobOrderRecipient extends Model
{
    protected $fillable = [
        'job_order_id',
        'store_id',
        'sort_order',
        'name',
        'gender',
        'cut',
        'extra',
        'completed',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'extra' => 'array',
        'completed' => 'boolean',
    ];

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(JobOrderItem::class, 'recipient_id')->orderBy('sort_order')->orderBy('id');
    }
}
