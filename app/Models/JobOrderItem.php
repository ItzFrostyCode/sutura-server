<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class JobOrderItem extends Model
{
    public const PART_TOP = 'top';

    public const PART_BOTTOM = 'bottom';

    public const PART_BOTH = 'both';

    public const PART_ONE_PIECE = 'one_piece';

    public const PART_OTHER = 'other';

    public const PARTS = [
        self::PART_TOP,
        self::PART_BOTTOM,
        self::PART_BOTH,
        self::PART_ONE_PIECE,
        self::PART_OTHER,
    ];

    public const SIZING_STANDARD = 'standard';

    public const SIZING_CUSTOM = 'custom';

    public const SIZING_SAVED = 'saved';

    public const SIZING_SHOP = 'shop';

    public const SIZING_METHODS = [
        self::SIZING_STANDARD,
        self::SIZING_CUSTOM,
        self::SIZING_SAVED,
        self::SIZING_SHOP,
    ];

    protected $fillable = [
        'job_order_id',
        'store_id',
        'recipient_id',
        'service_id',
        'service_pricing_id',
        'measurement_id',
        'garment_part',
        'option_label',
        'sold_as',
        'garments_per_unit',
        'cut',
        'sizing_method',
        'standard_size',
        'standard_size_bottom',
        'quantity',
        'garment_count',
        'unit_price',
        'add_on_total',
        'line_total',
        'measurement_snapshot',
        'sleeve_style',
        'notes',
        'completed_qty',
        'sort_order',
    ];

    protected $casts = [
        'garments_per_unit' => 'integer',
        'quantity' => 'integer',
        'garment_count' => 'integer',
        'unit_price' => 'decimal:2',
        'add_on_total' => 'decimal:2',
        'line_total' => 'decimal:2',
        'measurement_snapshot' => 'array',
        'completed_qty' => 'integer',
        'sort_order' => 'integer',
    ];

    public function jobOrder(): BelongsTo
    {
        return $this->belongsTo(JobOrder::class);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(JobOrderRecipient::class, 'recipient_id');
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function pricing(): BelongsTo
    {
        return $this->belongsTo(ServicePricing::class, 'service_pricing_id');
    }

    public function measurement(): BelongsTo
    {
        return $this->belongsTo(Measurement::class);
    }

    /**
     * Captures an immutable snapshot of a saved measurement profile so later profile
     * revisions never mutate existing or completed orders.
     */
    public static function snapshotFromMeasurement(Measurement $m): array
    {
        $metrics = (array) ($m->metrics ?? []);

        return [
            'measurement_id' => $m->id,
            'profile_name' => $m->profile_name,
            'version' => (int) ($m->version ?? 1),
            'unit' => (string) ($metrics['unit'] ?? 'in'),
            'metrics' => $metrics,
            'photo_urls' => array_values((array) ($m->photo_urls ?? [])),
            'notes' => $m->notes,
            'captured_at' => now()->toIso8601String(),
        ];
    }
}
