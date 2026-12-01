<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\StoreServiceRequest;
use App\Models\CustomApparelType;
use App\Models\Service;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Support\CanonicalTaxonomy;
use App\Support\OrderRequirements;
use App\Support\SearchIntent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ServiceController extends Controller
{
    public function index(Request $request, Store $store): JsonResponse
    {
        // Archived services are soft-deleted; the owner sees them only when asking for them (to restore one).
        $query = ($request->boolean('include_archived') ? $store->services()->withTrashed() : $store->services())->with([
            'pricing',
            'sizingResources',
            'catalogItems' => fn ($q) => $q->with('images')
                ->withCount(['saves', 'reviews', 'catalogOrders', 'jobOrders'])
                ->withAvg('reviews', 'rating'),
        ])
            ->withCount(['reviews', 'saves', 'jobOrders', 'catalogItems'])
            ->withAvg('reviews', 'rating')
            ->withSum('jobOrders as job_revenue', 'total_amount')
            ->withSum('jobOrders as job_balance_sum', 'balance')
            ->withSum('jobOrders as job_discount_sum', 'discount_amount');

        $services = $query->get();
        $services->each(function ($service) {
            $service->reviews_avg_rating = $service->reviews_avg_rating !== null ? round((float) $service->reviews_avg_rating, 1) : null;
            $service->total_revenue = (float) $service->job_revenue - (float) $service->job_balance_sum - (float) $service->job_discount_sum;
            $service->orders_count = (int) ($service->job_orders_count ?? 0);
            $service->saves_count = (int) ($service->saves_count ?? 0);
            $service->catalogItems->each(function ($item) {
                $item->reviews_avg_rating = $item->reviews_avg_rating !== null ? round((float) $item->reviews_avg_rating, 1) : null;
                $item->order_count = (int) (($item->catalog_orders_count ?? 0) + ($item->job_orders_count ?? 0));
                $item->saves_count = (int) ($item->saves_count ?? 0);
            });
        });

        return response()->json([
            'success' => true,
            'data' => $services,
        ]);
    }

    /**
     * Cross-store services showroom feed for the public landing page —
     * publicIndex() below is always scoped to one store; this pulls active
     * services (Alterations, Bespoke Tailoring, Sublimation, etc.) across
     * every approved, non-hidden store, the same way CatalogController::
     * publicShowroom() does for catalog items. Services are a distinct
     * concept from catalog items here — a service like "Alterations" isn't
     * a garment_type value, it belongs in this feed, not the catalog grid.
     */
    public function publicShowroom(Request $request): JsonResponse
    {
        $query = Service::query()
            ->where('is_active', true)
            ->whereHas('store', fn ($q) => $q->where('is_hidden', false)->where('status', 'approved'))
            ->withCount(['reviews', 'saves', 'jobOrders'])
            ->withAvg('reviews', 'rating')
            ->with([
                'pricing',
                'store' => fn ($q) => $q->with([
                    'owner:id,name',
                    'branches' => fn ($bq) => $bq->live(),
                ]),
            ]);

        // Same reading of the search as the shop list (App\Support\SearchIntent); plain text when it names no
        // work and no garment.
        $intent = $request->filled('q') ? SearchIntent::parse((string) $request->string('q')) : null;
        if ($intent !== null) {
            SearchIntent::constrainServices($query, $intent);
        } elseif ($request->filled('q')) {
            $search = strtolower((string) $request->string('q'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(category) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(service_type) LIKE ?', ['%'.$search.'%'])
                    ->orWhereRaw('LOWER(description) LIKE ?', ['%'.$search.'%']);
            });
        }

        if ($place = StoreBranch::placeFilter($request)) {
            $query->whereHas('store.branches', $place);
        }
        \App\Support\Psgc::applyLocationFilter($query, $request, 'store.branches');

        // One of the 4 services (CanonicalTaxonomy::SERVICE_GROUPS) — /search?tab=services and the
        // All Categories page filter on it, distinct from the free-text category search above.
        if ($request->filled('service_category')) {
            $query->whereRaw('LOWER(service_category) = ?', [strtolower($request->string('service_category'))]);
        }
        // Services that work on a garment category: ticked one of its garments, or have a listed design of one.
        if ($request->filled('garment_category')) {
            $garments = CanonicalTaxonomy::garmentsInCategory((string) $request->string('garment_category'));
            $query->where(function ($g) use ($garments) {
                $g->whereRaw('1 = 0');
                foreach ($garments as $slug) {
                    $g->orWhereJsonContains('garment_types', $slug);
                }
                $g->orWhereHas('catalogItems', fn ($ci) => $ci->listed()->ofGarments($garments === [] ? ['-'] : $garments));
            });
        }
        // A task the service ticked (2-level taxonomy capability, e.g. zipper_replacement) — the capability
        // chips on All Categories link here.
        if ($request->filled('capability')) {
            $query->whereJsonContains('capabilities', (string) $request->string('capability'));
        }

        if ($request->filled('min_price')) {
            $query->where('base_price', '>=', $request->float('min_price'));
        }
        if ($request->filled('max_price')) {
            $query->where('base_price', '<=', $request->float('max_price'));
        }
        if ($request->filled('min_rating')) {
            // Same AVG as withAvg() above, repeated: a select alias cannot be used in WHERE/HAVING on Postgres.
            $query->whereRaw('(SELECT AVG(r.rating) FROM service_reviews r WHERE r.service_id = services.id) >= ?', [$request->float('min_rating')]);
        }

        match ($request->string('sort_by')->toString()) {
            'name_asc' => $query->orderBy('name'),
            'price_asc' => $query->orderBy('base_price'),
            'price_desc' => $query->orderByDesc('base_price'),
            'sold_asc' => $query->orderBy('job_orders_count')->orderByDesc('id'),
            'saved_desc' => $query->orderByDesc('saves_count')->orderByDesc('id'),
            'saved_asc' => $query->orderBy('saves_count')->orderByDesc('id'),
            'sold_desc' => $query->orderByDesc('job_orders_count')->orderByDesc('id'),
            // Default: services on sale today come first (same window as Service::saleWindowOpen(), by Manila date), then newest.
            default => $query
                ->orderByRaw(
                    'CASE WHEN sale_percent > 0 AND (sale_starts_at IS NULL OR DATE(sale_starts_at) <= ?) AND (sale_ends_at IS NULL OR DATE(sale_ends_at) >= ?) THEN 0 ELSE 1 END',
                    [now()->toDateString(), now()->toDateString()],
                )
                ->latest(),
        };

        $services = $query->paginate($request->input('per_page', 12));

        // base_price/sale_price are declared 'decimal:2' on the model, which
        // Laravel always re-stringifies on assignment (by design, to protect
        // money precision) -- setting $service->base_price = (float) ... gets
        // silently cast right back to a string, unlike CatalogItem::price
        // (no cast at all, so a plain float assignment sticks there).
        // Converting to a plain array first sidesteps the model's own cast
        // for just this response.
        $items = $services->getCollection()->map(function (Service $service) {
            $arr = $service->toArray();
            $minTier = $service->relationLoaded('pricing')
                ? $service->pricing->where('amount', '>', 0)->min('amount')
                : null;
            $arr['base_price'] = $service->base_price !== null && (float) $service->base_price > 0
                ? (float) $service->base_price
                : ($minTier !== null ? (float) $minTier : null);
            $arr['sale_price'] = $service->sale_price !== null ? (float) $service->sale_price : null;
            // withAvg() returns reviews_avg_rating as whatever PDO hands back
            // for AVG() (a numeric string, not a float) — same rounding as
            // StoreController::publicIndex/CatalogController do for the same reason.
            $arr['reviews_avg_rating'] = $service->reviews_avg_rating !== null ? round((float) $service->reviews_avg_rating, 1) : null;
            $arr['orders_count'] = (int) ($service->job_orders_count ?? 0);
            $arr['saves_count'] = (int) ($service->saves_count ?? 0);

            return $arr;
        });

        return response()->json([
            'success' => true,
            'data' => $items,
            'meta' => [
                'current_page' => $services->currentPage(),
                'last_page' => $services->lastPage(),
                'per_page' => $services->perPage(),
                'total' => $services->total(),
            ],
        ]);
    }

    /**
     * Publicly accessible list of a store's active services for its storefront page.
     */
    public function publicIndex(Store $store): JsonResponse
    {
        if (! $store->isPubliclyVisible()) {
            return response()->json(['success' => false, 'message' => 'Store not found'], 404);
        }

        // service_types + pricing added for the customer-facing "Request a
        // Repair" flow — it needs to know which services are actually
        // alteration/repair-typed, and their real per-item pricing (never a
        // guessed flat amount) to build the request form.
        $services = $store->services()
            ->where('is_active', true)
            ->withCount(['reviews', 'saves', 'jobOrders'])
            ->withAvg('reviews', 'rating')
            ->with([
                'pricing',
                'sizingResources',
                // Individual reviews (star-only, no comment column on this
                // table — see ServiceReview's own docblock) so the service
                // detail page's "View All" ratings screen has something to
                // list, the same way CatalogController::publicShowroom's
                // sibling item-detail lookup already embeds catalog reviews.
                'reviews' => fn ($q) => $q->with('user:id,name,profile_picture')->latest(),
            ])
            ->get([
                'id', 'store_id', 'name', 'description', 'categories', 'service_types', 'service_category',
                'showcase_category', 'service_leaf_type',
                'garment_types', 'capabilities', 'base_price', 'sale_price', 'sale_starts_at', 'sale_ends_at',
                'estimated_days', 'estimated_days_max', 'is_active', 'status', 'price_display', 'image_url', 'custom_fields', 'roster_fields',
                'min_order_qty', 'own_fabric_deduction', 'size_chart_image_url', 'size_chart_columns', 'size_chart_rows',
                'standard_size_chart', 'size_guide',
                'measurement_requirement', 'fitting_requirement', 'payment_policy', 'payment_policy_percent', 'rush_payment_policy',
                'rush_available', 'rush_fee_mode', 'rush_fee_percent', 'rush_fee_per_piece',
                // The discount % (options are cut by it too), the measurements an order asks for and the add-ons.
                'sale_percent', 'measurement_config', 'add_ons',
            ])
            ->each(function (Service $service) use ($store) {
                // withAvg() returns a numeric string, not a float — round it
                // the same way ServiceController::publicShowroom does.
                $service->reviews_avg_rating = $service->reviews_avg_rating !== null
                    ? round((float) $service->reviews_avg_rating, 1)
                    : null;
                $service->orders_count = (int) ($service->job_orders_count ?? 0);
                $service->saves_count = (int) ($service->saves_count ?? 0);
                // What an online order of this service will ask of the customer
                // (measurements, fitting, deposit) — the service setting when set,
                // else the shop default. Same resolution the job order snapshots on creation.
                $service->order_requirements = OrderRequirements::resolve($store, [$service]);
                $service->sizing_standards = \App\Support\StandardSizeCharts::resolve($store, $service);
            });

        return response()->json([
            'success' => true,
            'data' => $services,
        ]);
    }

    /**
     * Store service detail for dashboard owner/staff views.
     */
    public function show(Request $request, Store $store, Service $service): JsonResponse
    {
        if ($service->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        $service->load([
            'pricing',
            'sizingResources',
            'catalogItems' => fn ($q) => $q->with('images')
                ->withCount(['saves', 'reviews', 'catalogOrders', 'jobOrders'])
                ->withAvg('reviews', 'rating'),
            'reviews' => fn ($q) => $q->with('user:id,name,profile_picture')->latest(),
        ]);
        $service->loadCount(['reviews', 'saves', 'jobOrders', 'catalogItems']);
        $service->loadAvg('reviews', 'rating');
        $service->reviews_avg_rating = $service->reviews_avg_rating !== null
            ? round((float) $service->reviews_avg_rating, 1)
            : null;
        $service->orders_count = (int) ($service->job_orders_count ?? 0);
        $service->saves_count = (int) ($service->saves_count ?? 0);
        $service->catalogItems->each(function ($item) {
            $item->reviews_avg_rating = $item->reviews_avg_rating !== null ? round((float) $item->reviews_avg_rating, 1) : null;
            $item->order_count = (int) (($item->catalog_orders_count ?? 0) + ($item->job_orders_count ?? 0));
            $item->saves_count = (int) ($item->saves_count ?? 0);
        });

        return response()->json([
            'success' => true,
            'data' => $service,
        ]);
    }

    /**
     * Reference Chart images: size_chart_image_urls is the full list, and
     * size_chart_image_url mirrors its first entry for anything that reads
     * only the single field. A client that sends only the single field
     * (older form) gets a one-image list.
     */
    private function withChartImages(array $validated): array
    {
        if (array_key_exists('size_chart_image_urls', $validated)) {
            $urls = array_values(array_filter($validated['size_chart_image_urls'] ?? [], fn ($u) => is_string($u) && trim($u) !== ''));
            $validated['size_chart_image_urls'] = $urls ?: null;
            $validated['size_chart_image_url'] = $urls[0] ?? null;
        } elseif (array_key_exists('size_chart_image_url', $validated)) {
            $url = $validated['size_chart_image_url'];
            $validated['size_chart_image_urls'] = $url ? [$url] : null;
        }

        return $validated;
    }

    /** Stored in a clean shape: the measurement config's known keys only, add-ons as label + number. */
    private function withMeasurementsAndAddOns(array $validated): array
    {
        if (array_key_exists('measurement_config', $validated)) {
            $validated['measurement_config'] = \App\Support\MeasurementTemplates::normalize($validated['measurement_config']);
        }
        if (array_key_exists('add_ons', $validated)) {
            $validated['add_ons'] = $validated['add_ons'] === null ? null : array_values(array_map(
                fn ($a) => ['label' => trim((string) $a['label']), 'amount' => round((float) $a['amount'], 2)],
                $validated['add_ons'],
            ));
        }
        if (array_key_exists('standard_size_chart', $validated) && is_array($validated['standard_size_chart'])) {
            $validated['standard_size_chart'] = \App\Support\StandardSizeCharts::normalizeChart($validated['standard_size_chart'], 'in', false);
        }
        if (array_key_exists('size_guide', $validated) && is_array($validated['size_guide'])) {
            $validated['size_guide'] = \App\Support\StandardSizeCharts::normalizeGuide($validated['size_guide'], false);
        }

        return $validated;
    }

    public function store(StoreServiceRequest $request, Store $store): JsonResponse
    {
        $validated = $this->withMeasurementsAndAddOns($request->validated());
        // The non-null value 1 is the existing "no additional minimum" sentinel.
        $validated['min_order_qty'] ??= 1;
        $tiers = $validated['pricing_tiers'] ?? [];
        unset($validated['pricing_tiers']);

        // Plan entitlement (S18): the Admin sets max_services; archived services do not count.
        $limit = $this->serviceLimit($store);
        if ($limit !== null && $store->services()->count() >= $limit) {
            return response()->json([
                'success' => false,
                'message' => "Your plan allows {$limit} services. Archive one or upgrade your plan to add another.",
                'code' => 'plan_limit_reached',
            ], 403);
        }

        // tags stays a denormalized mirror of the tier labels so existing
        // displays (service cards, job-order service picker) keep working
        // without having to join against pricing on every read.
        $validated['tags'] = array_column($tiers, 'label');
        $validated = $this->withChartImages($validated);
        $validated = $this->withTaxonomy($validated, null, $store);
        $target = $this->requestedStatus($validated, Service::STATUS_DRAFT);
        $validated['price_display'] ??= ((float) ($validated['base_price'] ?? 0) > 0 || collect($tiers)->contains(fn ($t) => (float) ($t['amount'] ?? 0) > 0))
            ? Service::PRICE_STARTING : Service::PRICE_QUOTATION;
        unset($validated['is_active']);

        $service = DB::transaction(function () use ($store, $validated, $tiers, $target) {
            $service = $store->services()->create(['status' => Service::STATUS_DRAFT] + $validated);
            $this->syncPricingTiers($service, $tiers);
            $this->moveTo($service, $target);

            return $service;
        });

        return response()->json(['success' => true, 'data' => $service->load('pricing')], 201);
    }

    /** The plan's service limit (S18), or null when there is none: no plan, no value, or -1 (the plans table's "unlimited"). */
    private function serviceLimit(Store $store): ?int
    {
        $limit = $store->subscription?->plan?->max_services;

        return $limit === null || (int) $limit < 0 ? null : (int) $limit;
    }

    /**
     * The status the owner asked for: `status` when sent, else the older `is_active` switch (true = publish,
     * false = take it down), else $default. Archiving and restoring have their own endpoints.
     */
    private function requestedStatus(array $validated, ?string $default): ?string
    {
        if (isset($validated['status'])) {
            return $validated['status'];
        }
        if (array_key_exists('is_active', $validated)) {
            return $validated['is_active'] ? Service::STATUS_PUBLISHED : Service::STATUS_UNPUBLISHED;
        }

        return $default;
    }

    /** Applies a lifecycle move; publishing runs the publish check (S3) and refuses with the reasons. */
    private function moveTo(Service $service, ?string $target): void
    {
        if ($target === null || $target === $service->status) {
            if ($target === Service::STATUS_PUBLISHED && ($problems = $service->publishProblems()) !== []) {
                throw ValidationException::withMessages(array_map(fn ($m) => [$m], $problems));
            }

            return;
        }
        if ($target === Service::STATUS_PUBLISHED && ($problems = $service->publishProblems()) !== []) {
            throw ValidationException::withMessages(array_map(fn ($m) => [$m], $problems));
        }
        // A draft that was never published stays a draft when it is "taken down".
        if ($target === Service::STATUS_UNPUBLISHED && $service->status === Service::STATUS_DRAFT) {
            return;
        }
        $service->update(['status' => $target]);
    }

    public function update(StoreServiceRequest $request, Store $store, Service $service): JsonResponse
    {
        if ($service->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This service isn't part of your shop."], 403);
        }

        $validated = $this->withMeasurementsAndAddOns($request->validated());
        if (array_key_exists('min_order_qty', $validated) && $validated['min_order_qty'] === null) {
            $validated['min_order_qty'] = 1;
        }
        $hasTiers = array_key_exists('pricing_tiers', $validated) && $validated['pricing_tiers'] !== null;
        if ($hasTiers) {
            $tiers = $validated['pricing_tiers'];
            unset($validated['pricing_tiers']);
            $validated['tags'] = array_column($tiers, 'label');
        } else {
            unset($validated['pricing_tiers']);
        }
        $validated = $this->withChartImages($validated);
        $validated = $this->withTaxonomy($validated, $service, $store);
        $target = $this->requestedStatus($validated, null);
        if ($service->plan_locked_at && $target === Service::STATUS_PUBLISHED) {
            return response()->json(['success' => false, 'message' => 'This service is locked by your plan. Use Unlock to choose which services stay open.'], 422);
        }
        unset($validated['status'], $validated['is_active']);

        DB::transaction(function () use ($service, $validated, $hasTiers, &$tiers, $target) {
            $service->update($validated);
            if ($hasTiers) {
                $this->syncPricingTiers($service, $tiers);
            }
            // The publish check runs when a service MOVES to Published. Editing one that is already published
            // does not re-check it, so shops whose older services predate the rule can still edit their prices.
            $fresh = $service->fresh();
            $this->moveTo($fresh, $target === $fresh->status ? null : $target);
        });
        $service->refresh();

        // The main edit form doesn't touch sale_price at all (that's
        // the old sale endpoint's job (now removed)
        // at write time) — but editing base_price here can silently leave a
        // previously-valid sale_price stale and inverted (e.g. base_price
        // drops from ₱1000 to ₱700 while a ₱800 sale_price from before is
        // still on the row). The storefront's own getActiveSale() already
        // ignores a sale_price >= price, so customers never see a fake
        // "markup disguised as a discount" — but the owner's dashboard would
        // still show that stale number as if a sale were configured. Clear
        // it here so the data itself stays consistent, not just its display.
        if ($service->sale_percent) {
            // A discount is a percentage: keep its sale_price on the new base price.
            $service->update(['sale_price' => round((float) $service->base_price * (100 - $service->sale_percent) / 100, 2)]);
        } elseif ($service->sale_price !== null && (float) $service->sale_price >= (float) $service->base_price) {
            $service->update(['sale_price' => null, 'sale_starts_at' => null, 'sale_ends_at' => null]);
        }

        return response()->json(['success' => true, 'data' => $service->fresh(['pricing', 'reviews'])]);
    }

    /**
     * Garments saved as their current slug (an old 4-level slug becomes the garment it was merged into), and
     * the order types worked out from the service group, capabilities and garments (Service::deriveOrderTypes)
     * — a service with no approved group keeps what it was sent / already had.
     */
    private function withTaxonomy(array $validated, ?Service $existing, Store $store): array
    {
        if (array_key_exists('garment_types', $validated)) {
            // A garment from the list is saved as its current slug; a typed name stays as typed and is filed for
            // SUTURA to check (CustomApparelType), the same as a design's. A name already refused cannot be reused.
            $garments = collect($validated['garment_types'] ?? [])
                ->map(fn ($g) => CanonicalTaxonomy::canonicalGarment($g) ?? trim((string) $g))
                ->filter()->unique(fn ($g) => strtolower($g))->values()->all();
            foreach ($garments as $g) {
                if (CanonicalTaxonomy::canonicalGarment($g) === null) {
                    $type = CustomApparelType::resolveFor($g, $store);
                    if ($type->status === 'rejected') {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            'garment_types' => ['The garment name "'.$type->label.'" was not approved by SUTURA'.($type->rejection_reason ? ': '.$type->rejection_reason : '.')],
                        ]);
                    }
                }
            }
            $validated['garment_types'] = $garments === [] ? null : $garments;
        }
        if (array_key_exists('capabilities', $validated)) {
            $caps = array_values(array_unique($validated['capabilities'] ?? []));
            $validated['capabilities'] = $caps === [] ? null : $caps;
        }

        $group = array_key_exists('service_category', $validated) ? $validated['service_category'] : $existing?->service_category;
        $derived = Service::deriveOrderTypes(
            $group,
            $validated['capabilities'] ?? ($existing?->capabilities ?? []),
            $validated['garment_types'] ?? ($existing?->garment_types ?? []),
        );
        if ($derived !== null) {
            $validated['service_types'] = $derived;
        }

        return $validated;
    }

    /**
     * Services → Discount: a percentage off this service (every price tier)
     * between two dates, Manila days inclusive. Customers see it on the
     * storefront until it ends; job pricing applies it while it runs.
     */
    public function setDiscount(Request $request, Store $store, Service $service): JsonResponse
    {
        if ($service->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This service isn't part of your shop."], 403);
        }
        $validated = $request->validate([
            'percent' => ['required', 'integer', 'min:1', 'max:90'],
            'starts_on' => ['required', 'date_format:Y-m-d'],
            'ends_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:starts_on', 'after_or_equal:'.now('Asia/Manila')->toDateString()],
        ], [
            'ends_on.after_or_equal' => 'The end date must be today or later, and not before the start date.',
        ]);
        if ($service->base_price === null || (float) $service->base_price <= 0) {
            return response()->json(['success' => false, 'message' => 'Set a price for this service before adding a discount.'], 422);
        }

        $service->update([
            'sale_percent' => $validated['percent'],
            'sale_price' => round((float) $service->base_price * (100 - $validated['percent']) / 100, 2),
            'sale_starts_at' => $validated['starts_on'],
            'sale_ends_at' => $validated['ends_on'],
        ]);

        return response()->json([
            'success' => true,
            'message' => "{$validated['percent']}% off {$service->name} is set.",
            'data' => $service->fresh('pricing'),
        ]);
    }

    /** End a discount now (the price goes back to normal everywhere). */
    public function removeDiscount(Store $store, Service $service): JsonResponse
    {
        if ($service->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This service isn't part of your shop."], 403);
        }
        $service->update(['sale_percent' => null, 'sale_price' => null, 'sale_starts_at' => null, 'sale_ends_at' => null]);

        return response()->json(['success' => true, 'message' => "Discount removed from {$service->name}.", 'data' => $service->fresh('pricing')]);
    }

    /**
     * Included Services & Pricing is edited as one list in the form, so the
     * simplest correct sync is a full replace rather than diffing individual rows.
     */
    private function syncPricingTiers(Service $service, array $tiers): void
    {
        $service->pricing()->delete();
        $hasUnit = Schema::hasColumn('service_pricing', 'covers') && Schema::hasColumn('service_pricing', 'sold_as');
        foreach ($tiers as $tier) {
            $label = trim((string) ($tier['label'] ?? ''));
            if ($label !== '') {
                $row = ['label' => $label, 'amount' => $tier['amount'] ?? 0];
                // Written only once the columns exist, so saving a service keeps working until the migration has been run.
                if ($hasUnit) {
                    $row['covers'] = $tier['covers'] ?? null;
                    $row['sold_as'] = $tier['sold_as'] ?? null;
                }
                $service->pricing()->create($row);
            }
        }
    }

    public function destroy(Request $request, Store $store, Service $service): JsonResponse
    {
        if ($service->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This service isn't part of your shop."], 403);
        }

        // "Delete" archives (S2): the service leaves every list and can be restored. Archiving never cancels
        // existing appointments, quotations or Job Orders (they keep their own snapshot of the service).
        $store->auditLogs()->create([
            'user_id' => $request->user()->id,
            'action' => 'service_archived',
            'model_type' => Service::class,
            'model_id' => $service->id,
            'payload' => ['name' => $service->name, 'was' => $service->status],
            'ip_address' => $request->ip(),
        ]);

        $service->update(['status' => Service::STATUS_ARCHIVED]);
        $service->delete();

        return response()->json(['success' => true]);
    }

    /** Restoring an archived service returns it to Unpublished (S2); the owner publishes it again when ready. */
    public function restore(Request $request, Store $store, int $service): JsonResponse
    {
        $model = Service::onlyTrashed()->where('store_id', $store->id)->findOrFail($service);
        $limit = $this->serviceLimit($store);
        if ($limit !== null && $store->services()->count() >= $limit) {
            return response()->json(['success' => false, 'message' => "Your plan allows {$limit} services.", 'code' => 'plan_limit_reached'], 403);
        }
        $model->restore();
        $model->update(['status' => Service::STATUS_UNPUBLISHED]);
        $store->auditLogs()->create([
            'user_id' => $request->user()->id, 'action' => 'service_restored', 'model_type' => Service::class,
            'model_id' => $model->id, 'payload' => ['name' => $model->name], 'ip_address' => $request->ip(),
        ]);

        return response()->json(['success' => true, 'data' => $model->fresh('pricing')]);
    }
}
