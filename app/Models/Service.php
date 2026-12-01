<?php

namespace App\Models;

use App\Support\CanonicalTaxonomy;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Service extends Model
{
    use SoftDeletes;

    // Small, functional taxonomy driving which conditional Job Order fields
    // apply (see JobOrderController/JobCreateForm) — distinct from the
    // free-text `category`/`tags` fields, which stay as rich marketing labels.
    public const TYPE_CUSTOM_TAILORING = 'custom_tailoring';

    public const TYPE_BULK_SUBLIMATION = 'bulk_sublimation';

    public const TYPE_FASHION_BRIDAL = 'fashion_bridal';

    public const TYPE_ALTERATION_REPAIR = 'alteration_repair';

    public const SERVICE_TYPES = [
        self::TYPE_CUSTOM_TAILORING,
        self::TYPE_BULK_SUBLIMATION,
        self::TYPE_FASHION_BRIDAL,
        self::TYPE_ALTERATION_REPAIR,
    ];

    /** Service lifecycle (decision S2). Only Published services are visible and bookable. */
    public const STATUS_DRAFT = 'draft';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNPUBLISHED = 'unpublished';

    public const STATUS_ARCHIVED = 'archived';

    public const STATUSES = [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_UNPUBLISHED, self::STATUS_ARCHIVED];

    /** One customer-facing price presentation (B6-O11): no range option. */
    public const PRICE_FIXED = 'fixed';

    public const PRICE_STARTING = 'starting';

    public const PRICE_QUOTATION = 'quotation';

    public const PRICE_DISPLAYS = [self::PRICE_FIXED, self::PRICE_STARTING, self::PRICE_QUOTATION];

    protected $fillable = [
        'status', 'price_display',
        'measurement_requirement', 'fitting_requirement', 'payment_policy', 'payment_policy_percent', 'rush_payment_policy',
        'store_id', 'name', 'description', 'category', 'categories', 'service_type', 'service_types', 'tags',
        // service_category: one of the 4 services (App\Support\CanonicalTaxonomy::SERVICE_GROUPS), additive to
        // the free-text category/categories above and the operational service_types below (derived from it).
        // The old department column stays in the table, unused.
        'service_category',
        // Specification → Category (the shop-page "Service Categories" chip) and Service type (e.g. the uniform type),
        // as in Bongo's service form.
        'showcase_category', 'service_leaf_type',
        // 2-level taxonomy (2026-10-14): the garments it works on and the tasks it offers.
        'garment_types', 'capabilities',
        'base_price', 'sale_price', 'sale_percent', 'sale_starts_at', 'sale_ends_at',
        'estimated_days', 'estimated_days_max', 'min_order_qty', 'is_active', 'custom_fields', 'roster_fields', 'image_url',
        // The body measurements an order asks for and the extras it can take (App\Support\MeasurementTemplates).
        'measurement_config', 'add_ons',
        'size_chart_image_url', 'size_chart_columns', 'size_chart_rows',
        'standard_size_chart', 'size_guide',
        // Every Reference Chart image, in order; size_chart_image_url mirrors the first.
        'size_chart_image_urls',
        // Per-piece amount off when the customer brings their own fabric (null = none set).
        'own_fabric_deduction',
        // Rush for this service: null = the shop's rule, false = no rush, true = its own fee (App\Support\RushFee::rules).
        'rush_available', 'rush_fee_mode', 'rush_fee_percent', 'rush_fee_per_piece',
        // Set when the shop's plan allows fewer services (App\Support\PlanLimits); is_active is then false.
        'plan_locked_at',
    ];

    protected $hidden = ['department'];

    protected $casts = [
        'base_price' => 'decimal:2',
        'status' => 'string',
        'sale_price' => 'decimal:2',
        'sale_percent' => 'integer',
        'sale_starts_at' => 'datetime',
        'sale_ends_at' => 'datetime',
        'min_order_qty' => 'integer',
        'own_fabric_deduction' => 'decimal:2',
        'rush_available' => 'boolean',
        'rush_fee_percent' => 'decimal:2',
        'rush_fee_per_piece' => 'decimal:2',
        'is_active' => 'boolean',
        'plan_locked_at' => 'datetime',
        // One shape for every screen (App\Support\ServiceQuestions): older {name, dropdown} rows read as {id, select}.
        'custom_fields' => \App\Casts\ServiceQuestionsCast::class,
        'roster_fields' => \App\Casts\ServiceQuestionsCast::class.':roster',
        'tags' => 'array',
        'measurement_config' => 'array',
        'add_ons' => 'array',
        'size_chart_columns' => 'array',
        'size_chart_rows' => 'array',
        'size_chart_image_urls' => 'array',
        'standard_size_chart' => 'array',
        'size_guide' => 'array',
        'categories' => 'array',
        'service_types' => 'array',
        // 2-level taxonomy (2026-10-14): garments this service works on + the tasks it offers
        // (CanonicalTaxonomy::GARMENTS / SERVICE_GROUPS[...]['capabilities']).
        'garment_types' => 'array',
        'capabilities' => 'array',
    ];

    /**
     * is_active is no longer set on its own: it always mirrors "status is published", so the many existing
     * `where('is_active', true)` reads (search, storefront, counts) stay correct. A row created directly with
     * only is_active (seeders, older tests) gets the matching status.
     */
    protected static function booted(): void
    {
        static::saving(function (Service $service) {
            if (! $service->isDirty('status') && $service->isDirty('is_active') && $service->status !== self::STATUS_ARCHIVED) {
                $service->status = $service->is_active ? self::STATUS_PUBLISHED
                    : ($service->status === self::STATUS_DRAFT ? self::STATUS_DRAFT : self::STATUS_UNPUBLISHED);
            }
            $service->status ??= self::STATUS_PUBLISHED;
            $service->is_active = $service->status === self::STATUS_PUBLISHED;
        });
    }

    /**
     * What stops this service from being published (decision S3, Services/11 section 2). Empty = publishable.
     * Shop eligibility (approved, visible, a live branch) is a shop-level condition checked by public visibility,
     * not here, because Services are shop-wide.
     *
     * @return array<string, string>
     */
    public function publishProblems(): array
    {
        $problems = [];
        if (trim((string) $this->name) === '') {
            $problems['name'] = 'Give the service a name.';
        }
        if (! $this->service_category) {
            $problems['service_category'] = 'Choose which of the four services this is.';
        }
        $hasPrice = (float) $this->base_price > 0 || $this->pricing()->where('amount', '>', 0)->exists();
        if (in_array($this->price_display, [self::PRICE_FIXED, self::PRICE_STARTING], true) && ! $hasPrice) {
            $problems['price_display'] = $this->price_display === self::PRICE_FIXED
                ? 'A fixed price needs the price.'
                : 'A starting price needs a price or a priced option. Choose "Quotation required" if the price depends on the work.';
        }
        foreach ((array) $this->custom_fields as $i => $field) {
            if (trim((string) ($field['label'] ?? '')) === '') {
                $problems["custom_fields.$i"] = 'Every booking question needs a label.';
            } elseif (in_array($field['type'] ?? null, ['select', 'radio'], true) && count(array_filter((array) ($field['options'] ?? []), fn ($o) => trim((string) $o) !== '')) === 0) {
                $problems["custom_fields.$i"] = 'The question "'.$field['label'].'" needs at least one choice.';
            }
        }

        return $problems;
    }

    /**
     * A service can now carry more than one functional type at once (e.g. a
     * group that's both Bulk/Sublimation and Alterations) — every conditional
     * Job Order rule for each type it has still applies (union, not one-of).
     */
    public function hasType(string $type): bool
    {
        return in_array($type, $this->service_types ?? [], true);
    }

    /** Garment categories whose custom tailoring gets the two-fitting (bridal) job screens. */
    private const BRIDAL_GARMENT_CATEGORIES = ['barong', 'traditional', 'dresses_gowns'];

    /**
     * The order types (which job-order screens apply) that follow from what the service is — since
     * 2026-10-14 the owner no longer ticks them. Alterations → repair flow; uniforms with bulk orders →
     * team roster / Bulk Order; custom tailoring of barong, Filipiniana or gowns → two fittings; anything
     * else → plain custom tailoring. Null when the service has no approved group (keep what it has).
     *
     * @param  list<string>  $capabilities
     * @param  list<string>  $garments
     * @return list<string>|null
     */
    public static function deriveOrderTypes(?string $group, array $capabilities, array $garments): ?array
    {
        $bridal = collect($garments)->contains(
            fn ($g) => in_array(CanonicalTaxonomy::GARMENTS[$g]['category'] ?? null, self::BRIDAL_GARMENT_CATEGORIES, true)
        );

        return match ($group) {
            'alterations_repairs' => [self::TYPE_ALTERATION_REPAIR],
            // Bulk alone = group orders only. Bulk + "Individual / Custom-Measured Uniform" = both: one person, or a group.
            'uniform_production' => match (true) {
                in_array('bulk_orders', $capabilities, true) && in_array('custom_measured_uniform', $capabilities, true) => [self::TYPE_BULK_SUBLIMATION, self::TYPE_CUSTOM_TAILORING],
                in_array('bulk_orders', $capabilities, true) => [self::TYPE_BULK_SUBLIMATION],
                default => [self::TYPE_CUSTOM_TAILORING],
            },
            'custom_tailoring' => [$bridal ? self::TYPE_FASHION_BRIDAL : self::TYPE_CUSTOM_TAILORING],
            // Embroidery on the customer's own clothes is work on an existing garment: the short repair pipeline, paid at pick-up.
            'garment_customization' => [self::TYPE_ALTERATION_REPAIR],
            default => null,
        };
    }

    /** An alteration or customization service with no garments ticked works on any garment. */
    public function worksOnAnyGarment(): bool
    {
        return in_array($this->service_category, ['alterations_repairs', 'garment_customization'], true)
            && empty($this->garment_types);
    }

    public function store(): BelongsTo
    {
        return $this->belongsTo(Store::class);
    }

    public function sizingResources(): BelongsToMany
    {
        return $this->belongsToMany(SizingResource::class)->orderBy('name');
    }

    public function pricing(): HasMany
    {
        return $this->hasMany(ServicePricing::class, 'service_id');
    }

    public function jobOrders(): HasMany
    {
        return $this->hasMany(JobOrder::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(ServiceReview::class);
    }

    /** Combo packages that include this service (restored 2026-11-28). */
    public function packages(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(ServicePackage::class, 'service_package_items', 'service_id', 'service_package_id');
    }

    public function saves(): HasMany
    {
        return $this->hasMany(ServiceSave::class);
    }

    public function catalogItems(): HasMany
    {
        return $this->hasMany(CatalogItem::class);
    }

    /**
     * Whether the sale window covers right now. sale_starts_at/sale_ends_at
     * only ever carry a bare date (no time) from the Discount form. The app
     * runs on UTC, but the store is in the Philippines (UTC+8) — comparing the
     * raw 'datetime' cast (which anchors that bare date at UTC midnight) makes
     * a sale advertised as "through Aug 10" actually expire at 8am Manila time
     * on Aug 10. Re-anchor to the store's local day boundaries instead.
     */
    public function saleWindowOpen(): bool
    {
        $now = now();
        if ($this->sale_starts_at
            && $now->lt(Carbon::parse($this->sale_starts_at->toDateString(), 'Asia/Manila')->startOfDay())) {
            return false;
        }
        if ($this->sale_ends_at
            && $now->gt(Carbon::parse($this->sale_ends_at->toDateString(), 'Asia/Manila')->endOfDay())) {
            return false;
        }

        return true;
    }

    /** The price to actually suggest right now, respecting the optional sale window. */
    public function effectivePrice(): float
    {
        if ($this->sale_price === null || (float) $this->sale_price >= (float) $this->base_price || ! $this->saleWindowOpen()) {
            return (float) $this->base_price;
        }

        return (float) $this->sale_price;
    }

    /**
     * A price-tier amount with this service's running discount applied (the
     * Discount form's percentage takes the same share off every tier).
     */
    public function discountedAmount(float $amount): float
    {
        if (! $this->sale_percent || ! $this->saleWindowOpen()) {
            return $amount;
        }

        return round($amount * (100 - $this->sale_percent) / 100, 2);
    }

    /**
     * Who supplies the fabric on an online order (2026-12-01), as three separate rules read from the service's own
     * settings:
     *  - accepts_own: the customer may bring their fabric. The shop tagged the service "Client-Supplied Fabric / Labor
     *    Only" (capability labor_only), or set an own-fabric deduction.
     *  - own_required: the customer must bring it. A labor-only service with no deduction is priced for the sewing
     *    alone, so there is no shop fabric in its price to offer.
     *  - deduction: what comes off each piece when the customer brings fabric (0 when none is set; never invented).
     * Any other service uses the shop's fabric.
     *
     * @return array{accepts_own: bool, own_required: bool, deduction: float}
     */
    public function fabricRule(): array
    {
        $deduction = max(0.0, (float) ($this->own_fabric_deduction ?? 0));
        $laborOnly = in_array('labor_only', (array) ($this->capabilities ?? []), true);

        return [
            'accepts_own' => $laborOnly || $deduction > 0,
            'own_required' => $laborOnly && $deduction <= 0,
            'deduction' => $deduction,
        ];
    }
}
