<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\CreateStoreRequest;
use App\Http\Requests\Store\UpdateStoreRequest;
use App\Models\Store;
use App\Models\Service;
use App\Models\StoreBranch;
use App\Models\StoreReview;
use App\Models\StoreSubscription;
use App\Models\SubscriptionPlan;
use App\Support\CanonicalTaxonomy;
use App\Support\DesignPricing;
use App\Support\PlanGate;
use App\Support\SearchIntent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class StoreController extends Controller
{
    private const DEFAULT_TIMEZONE = 'Asia/Manila';
    private const SQL_LOWER_NAME_LIKE = 'LOWER(name) LIKE ?';
    private const SQL_LOWER_CATEGORY_LIKE = 'LOWER(category) LIKE ?';
    private const SQL_LOWER_GARMENT_TYPE_LIKE = 'LOWER(garment_type) LIKE ?';

    public function index(Request $request): JsonResponse
    {
        $stores = $request->user()->stores()->with('subscriptions.plan')->get();

        return response()->json([
            'success' => true,
            'data' => $stores,
        ]);
    }

    public function store(CreateStoreRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $validated['owner_id'] = $request->user()->id;
        $validated['slug'] = Str::slug($validated['name']).'-'.uniqid();

        $store = Store::create($validated);

        // Auto-assign the Premium plan as the default subscription for new stores.
        // In production this would be gated behind a real payment step.
        $premiumPlan = SubscriptionPlan::where('slug', 'premium')
            ->where('is_active', true)
            ->first();

        if ($premiumPlan) {
            StoreSubscription::create([
                'store_id' => $store->id,
                'plan_id' => $premiumPlan->id,
                'status' => 'active',
                'starts_at' => now(),
                'ends_at' => now()->addDays(30),
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'Store registered. Awaiting admin approval.',
            'data' => $store,
        ], 201);
    }

    public function show(Request $request, Store $store): JsonResponse
    {
        if ($request->user()->id !== $store->owner_id) {
            return response()->json([
                'success' => false,
                'message' => "You don't have access to this shop.",
            ], 403);
        }

        // Not currently rendered by any owner-side page, but publicProfile()
        // computes these for anyone viewing the store publicly — an owner's
        // own authenticated view of their own store shouldn't return less
        // data about it than a random visitor gets. Found while comparing
        // storefront-preview vs owner-dashboard consistency.
        $store->loadCount('reviews');
        $store->loadAvg('reviews', 'rating');
        $store->reviews_avg_rating = round($store->reviews_avg_rating, 1);

        return response()->json([
            'success' => true,
            'data' => $store->load(['owner', 'subscriptions.plan']),
        ]);
    }

    /**
     * Public store discovery/search/map feed — the endpoint Objectives 3/4
     * (Store Discovery + Map-Based Navigation) needed but never had. Unlike
     * publicProfile() below, this one also checks `status = 'approved'` —
     * publicProfile() only ever checked is_hidden, which technically leaves
     * a pending/unapproved store publicly reachable by direct slug lookup.
     * A listing surface shouldn't repeat that gap.
     */
    /**
     * Km from the customer to the nearest ACTIVE branch of the shop that owns the row. One expression
     * reused for the select, the radius filter and the sort: Postgres (unlike MySQL) does not let WHERE /
     * HAVING / an ORDER BY expression refer to a SELECT alias. The cosine is clamped to [-1, 1] because
     * Postgres raises an error for ACOS() of a value that rounding pushes just past 1.
     */
    private static function distanceSql(string $shopIdColumn, bool $inDistrict = false): string
    {
        // $inDistrict: only the shop's branches in the filtered district count (one extra binding),
        // so "Talomo" measures to the Talomo branch, not to a nearer branch elsewhere.
        return '(SELECT MIN(6371 * ACOS(LEAST(1.0, GREATEST(-1.0, '
            .'COS(RADIANS(?)) * COS(RADIANS(store_branches.latitude)) * COS(RADIANS(store_branches.longitude) - RADIANS(?)) '
            .'+ SIN(RADIANS(?)) * SIN(RADIANS(store_branches.latitude)))))) '
            .'FROM store_branches WHERE store_branches.store_id = '.$shopIdColumn." AND store_branches.status = 'active' AND store_branches.verification_status = 'verified'"
            .($inDistrict ? ' AND store_branches.district = ?' : '').')';
    }

    /**
     * The uniform types customers can narrow "Uniform" by: each type with how many listed shops
     * have an active service of it. Types no shop offers yet are left out.
     */
    public function publicUniformTypes(): JsonResponse
    {
        $counts = \App\Models\Service::query()
            ->where('is_active', true)
            ->where('service_category', 'uniform_production')
            ->whereIn('service_leaf_type', CanonicalTaxonomy::UNIFORM_TYPES)
            ->whereHas('store', fn ($q) => $q->where('is_hidden', false)->where('status', 'approved'))
            ->selectRaw('service_leaf_type, COUNT(DISTINCT store_id) as shops')
            ->groupBy('service_leaf_type')
            ->pluck('shops', 'service_leaf_type');

        $data = collect(CanonicalTaxonomy::UNIFORM_TYPES)
            ->filter(fn ($type) => ($counts[$type] ?? 0) > 0)
            ->map(fn ($type) => ['value' => $type, 'label' => CanonicalTaxonomy::UNIFORM_TYPE_LABELS[$type] ?? $type, 'shops' => (int) $counts[$type]])
            ->values();

        return response()->json(['success' => true, 'data' => $data]);
    }

    public function publicIndex(Request $request): JsonResponse
    {
        $query = Store::query()
            ->where('is_hidden', false)
            ->where('status', 'approved')
            // SUTURA's scope is the Davao provinces (Davao del Norte, del Sur, de Oro,
            // Oriental, Occidental — the same list registration offers, Psgc::provinces).
            // A server-side guarantee, so an out-of-scope shop can't show up on the
            // public discovery map/search.
            ->where(function ($q) {
                $q->whereRaw('LOWER(province) LIKE ?', ['davao%'])
                    ->orWhereRaw('LOWER(city) LIKE ?', ['%davao%']);
            });

        // What the search asks for — the work (make / alter & fix / customize), the tasks and the garments
        // (App\Support\SearchIntent). When it names any of those, a shop matches by what it has set up; a
        // search that names none of them (a shop's name, a street, a barangay) uses the plain text match below.
        $intent = $request->filled('q') ? SearchIntent::parse((string) $request->string('q')) : null;

        $this->applySearchFilters($query, $request, $intent);
        $this->applyTaxonomyAndCategoryFilters($query, $request);
        $this->applyOpenNowFilter($query, $request);
        $this->applyPriceFilter($query, $request);
        $this->applyAggregatesAndSearchCount($query, $request);
        // Premium right now (Store::scopeWithPremiumNow) — the one answer for the badge, the Featured section and the
        // top placement, instead of the stored is_featured copy that can go stale.
        $query->withPremiumNow();
        // Additive, optional `?featured=1`: return only live-Premium shops so the landing "Featured"
        // spotlight is never capped by per_page + a client-side is_featured filter. Absent → unchanged.
        if ($request->boolean('featured')) {
            $query->livePremium();
        }
        $this->applyDistanceFilter($query, $request);
        $this->applySorting($query, $request);

        $stores = $this->fetchStoresWithRelations($query, $request);

        // Designs are priced by their service (App\Support\DesignPricing).
        DesignPricing::attach($stores->getCollection()->flatMap(fn ($st) => $st->catalogItems));

        $matchingServiceIds = $this->resolveMatchingServices($stores, $request, $intent);

        $this->transformStoreCollection($stores, $request, $matchingServiceIds);

        if ($request->filled('lat') && $request->filled('lng')) {
            // The map page shows every branch as a card: road km per branch (?branch_km=1).
            if ($request->boolean('branch_km')) {
                \App\Services\RoadDistance::applyToBranches($stores->getCollection()->flatMap(fn ($s) => $s->branches ?? []),
                    $request->float('lat'), $request->float('lng'));
            }
            $sortBy = $request->string('sort_by')->toString();
            \App\Services\RoadDistance::applyToRows($stores->getCollection(), $request->float('lat'), $request->float('lng'), fn ($s) => $s->branches,
                $request->filled('district') ? $request->string('district')->toString() : null,
                in_array($sortBy, ['', 'distance'], true));
        }

        return response()->json([
            'success' => true,
            'data' => $stores->items(),
            'meta' => [
                'current_page' => $stores->currentPage(),
                'last_page' => $stores->lastPage(),
                'per_page' => $stores->perPage(),
                'total' => $stores->total(),
                // How the search was read (work, tasks, garments), so the page can say it; null for a plain text search.
                'search' => $intent,
            ],
        ]);
    }

    private function applySearchFilters(Builder $query, Request $request, ?array $intent): void
    {
        if ($intent !== null) {
            $search = strtolower((string) $request->string('q'));
            $query->where(function ($q) use ($search, $intent) {
                $q->whereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%'])
                    ->orWhereHas('services', fn ($sq) => SearchIntent::constrainServices($sq, $intent));
                if (SearchIntent::designsAnswer($intent)) {
                    $q->orWhereHas('catalogItems', fn ($cq) => $cq->listed()->ofGarments($intent['garments']));
                }
            });
        } elseif ($request->filled('q')) {
            $search = strtolower((string) $request->string('q'));
            // The search with spaces, "&", "." and "-" taken out, so "AA" also
            // finds "A & A Tailoring" and "A.A. Tailoring".
            $compact = str_replace([' ', '&', '.', '-'], '', $search);
            $squash = "REPLACE(REPLACE(REPLACE(REPLACE(LOWER(%s), ' ', ''), '&', ''), '.', ''), '-', '')";
            $query->where(function ($q) use ($search, $compact, $squash) {
                $q->whereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%'])
                    ->when($compact !== '', fn ($qq) => $qq->orWhereRaw(sprintf($squash, 'name').' LIKE ?', ['%'.$compact.'%']))
                    ->orWhereRaw('LOWER(specializations) LIKE ?', ['%'.$search.'%'])
                    // The search box looks at the shop, its services and its designs only — never the address or
                    // barangay ("Barang" was matching "Barangay 39-D"). Places are narrowed with the District filter.
                    // The shop's own services ("+ Add Service") and a branch's own name ("AA Tailoring II").
                    ->orWhereRaw('LOWER(custom_services) LIKE ?', ['%'.$search.'%'])
                    ->orWhereHas('branches', fn ($bq) => $bq->where(fn ($b) => $b
                        ->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%'])
                        ->when($compact !== '', fn ($bb) => $bb->orWhereRaw(sprintf($squash, 'name').' LIKE ?', ['%'.$compact.'%']))))
                    ->orWhereHas('services', function ($sq) use ($search) {
                        $sq->whereRaw(self::SQL_LOWER_CATEGORY_LIKE, ['%'.$search.'%'])
                            ->orWhereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%']);
                    })
                    ->orWhereHas('servicePackages', function ($pq) use ($search) {
                        $pq->where('is_active', true)
                            ->where(function ($ppq) use ($search) {
                                $ppq->whereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%'])
                                    ->orWhereRaw('LOWER(description) LIKE ?', ['%'.$search.'%']);
                            });
                    })
                    ->orWhereHas('catalogItems', function ($cq) use ($search) {
                        $cq->listed()
                            ->where(function ($ccq) use ($search) {
                                $ccq->whereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%'])
                                    ->orWhereRaw(self::SQL_LOWER_GARMENT_TYPE_LIKE, ['%'.$search.'%'])
                                    ->orWhereRaw('LOWER(material) LIKE ?', ['%'.$search.'%'])
                                    ->orWhereRaw('LOWER(description) LIKE ?', ['%'.$search.'%']);
                            });
                    });
            });
        }
    }

    private function applyTaxonomyAndCategoryFilters(Builder $query, Request $request): void
    {
        // A tailoring shop that has not listed any service or design yet is still a tailoring shop: the nav filters
        // (garment, specialization) never hide it, they only narrow shops that have something listed.
        $nothingListed = fn ($q) => $q
            ->whereDoesntHave('services', fn ($sq) => $sq->where('is_active', true))
            ->whereDoesntHave('catalogItems', fn ($cq) => $cq->listed());

        // Landing "Featured & Recommended": only shops on an active Premium plan.
        if ($request->boolean('premium_only')) {
            $query->premiumActive();
        }

        // Shops that work on a garment category: a listed design of one of its garments, or an active service
        // that ticked one (2-level taxonomy, 2026-10-14).
        if ($request->filled('garment_category')) {
            $garments = CanonicalTaxonomy::garmentsInCategory((string) $request->string('garment_category'));
            $query->where(function ($w) use ($garments, $nothingListed) {
                $w->where($nothingListed)
                    ->orWhereHas('catalogItems', fn ($cq) => $cq->listed()->ofGarments($garments === [] ? ['-'] : $garments))
                    ->orWhereHas('services', function ($sq) use ($garments) {
                        $sq->where('is_active', true)->where(function ($g) use ($garments) {
                            $g->whereRaw('1 = 0');
                            foreach ($garments as $slug) {
                                $g->orWhereJsonContains('garment_types', $slug);
                            }
                        });
                    });
            });
        }

        // Under "Uniform": only shops with an active service of this uniform type (PNP, BFP, school…).
        if ($request->filled('uniform_type') && in_array($request->input('uniform_type'), CanonicalTaxonomy::UNIFORM_TYPES, true)) {
            $query->whereHas('services', fn ($sq) => $sq->where('is_active', true)
                ->where('service_category', 'uniform_production')
                ->where('service_leaf_type', $request->input('uniform_type')));
        }

        $spec = $request->input('specialization') ?: $request->input('category');
        if ($spec) {
            $query->where(function ($sq) use ($spec, $nothingListed) {
                // Match a store by its self-declared tags and by what it actually carries —
                // a design of that garment, or a service in that service group.
                $sq->whereJsonContains('specializations', (string) $spec)
                    ->orWhereHas('catalogItems', function ($cq) use ($spec) {
                        $cq->listed()
                            ->where(function ($ccq) use ($spec) {
                                $ccq->where(fn ($g) => $g->ofGarment((string) $spec))
                                    ->orWhereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.strtolower((string) $spec).'%']);
                            });
                    })
                    ->orWhereHas('services', function ($svq) use ($spec) {
                        $svq->where('is_active', true)
                            ->where(function ($ssq) use ($spec) {
                                $ssq->where('service_category', (string) $spec)
                                    ->orWhereRaw(self::SQL_LOWER_CATEGORY_LIKE, ['%'.strtolower((string) $spec).'%']);
                            });
                    })
                    ->orWhere($nothingListed);
            });
        }

        // District → barangay, or a street / landmark (StoreBranch::placeFilter).
        if ($place = StoreBranch::placeFilter($request)) {
            $query->whereHas('branches', $place);
        }
        // Province / city / barangay (PSGC codes).
        \App\Support\Psgc::applyLocationFilter($query, $request, 'branches');
    }

    private function applyOpenNowFilter(Builder $query, Request $request): void
    {
        if (! $request->boolean('open_now')) {
            return;
        }

        // Real-time branch availability, per Objective 3's own wording.
        // Two things this has to get right, both already-known failure
        // modes elsewhere in this codebase:
        // 1. Asia/Manila, not the app's UTC default — Store::getActiveSpecialHoursAttribute()
        //    already carries this exact warning; a bare now() here would
        //    put the day/time boundary up to 8 hours off from the
        //    store's actual local day during Manila's early-morning hours.
        // 2. A store can declare a store-wide special-hours override
        //    (holiday closure, or a special open/close time) via
        //    StoreSpecialHour — checking only the regular weekly
        //    operating_hours would show a specially-closed store as
        //    "open" (or vice versa) on exactly the dates an owner most
        //    needs this to be accurate.
        $day = strtolower(now(self::DEFAULT_TIMEZONE)->format('l'));
        $time = now(self::DEFAULT_TIMEZONE)->format('H:i');
        $today = now(self::DEFAULT_TIMEZONE)->toDateString();

        // Most-recent store-wide (not branch-specific) special-hours row
        // covering today, if any — same "most recently created wins on
        // overlap" tiebreak as Store::getActiveSpecialHoursAttribute().
        $todaySpecial = DB::table('store_special_hours')
            ->selectRaw('store_id, is_closed, special_open_time, special_close_time, ROW_NUMBER() OVER (PARTITION BY store_id ORDER BY created_at DESC) as rn')
            ->whereNull('store_branch_id')
            ->where('start_date', '<=', $today)
            ->where('end_date', '>=', $today);

        $query->leftJoinSub($todaySpecial, 'today_special', function ($join) {
            $join->on('today_special.store_id', '=', 'stores.id')->where('today_special.rn', '=', 1);
        })
            ->where(function ($q) use ($day, $time) {
                $q->where(function ($qq) use ($day, $time) {
                    // No special-hours override today — fall back to the
                    // regular weekly schedule. MySQL's ->> operator is
                    // JSON_UNQUOTE(JSON_EXTRACT(...)) shorthand; is_open
                    // compares against the unquoted string since
                    // JSON_UNQUOTE always yields a string, even for a JSON
                    // boolean.
                    $qq->whereNull('today_special.store_id')
                        // Laravel's JSON-path where() compiles to the right syntax on MySQL and Postgres
                        // ($day is one of the seven weekday names, never user input).
                        ->where("stores.operating_hours->{$day}->is_open", true)
                        ->where("stores.operating_hours->{$day}->open", '<=', $time)
                        ->where("stores.operating_hours->{$day}->close", '>', $time);
                })->orWhere(function ($qq) use ($time) {
                    // Override exists today and it's not a full closure —
                    // check the special hours instead of the regular ones.
                    $qq->where('today_special.is_closed', false)
                        ->where('today_special.special_open_time', '<=', $time)
                        ->where('today_special.special_close_time', '>', $time);
                });
            });
    }

    private function applyPriceFilter(Builder $query, Request $request): void
    {
        if (! $request->filled('min_price') && ! $request->filled('max_price')) {
            return;
        }

        $query->where(function ($q) use ($request) {
            $q->whereHas('services', function ($sq) use ($request) {
                $sq->where('is_active', true);
                if ($request->filled('min_price')) {
                    $sq->where('base_price', '>=', $request->float('min_price'));
                }
                if ($request->filled('max_price')) {
                    $sq->where('base_price', '<=', $request->float('max_price'));
                }
            })->orWhereHas('catalogItems', function ($cq) use ($request) {
                $cq->listed();
                if ($request->filled('min_price')) {
                    $cq->where('price', '>=', $request->float('min_price'));
                }
                if ($request->filled('max_price')) {
                    $cq->where('price', '<=', $request->float('max_price'));
                }
            });
        });
    }

    private function applyAggregatesAndSearchCount(Builder $query, Request $request): void
    {
        $query->withCount('reviews')->withAvg('reviews', 'rating');

        // Real, uncapped totals — the catalogItems/services relations
        // eager-loaded below (for the storefront preview carousel) are
        // capped at take(10)/unlimited-but-preview-only respectively, so a
        // frontend deriving "N catalog designs"/"N services" from that
        // array's own .length silently undercounts once a store has more
        // than the preview cap. This count query is independent of that
        // capped list on purpose — the same fix pattern already applied to
        // notification badges, Home dashboard alerts, and Job list tabs
        // elsewhere in this codebase.
        $query->withCount([
            'catalogItems as catalog_items_count' => fn ($q) => $q->listed(),
            'services as services_count' => fn ($q) => $q->where('is_active', true),
        ]);

        if ($request->filled('q')) {
            $search = strtolower((string) $request->string('q'));
            $query->withCount([
                'catalogItems as matching_items_count' => function ($cq) use ($search) {
                    $cq->listed()
                        ->where(function ($ccq) use ($search) {
                            $ccq->whereRaw(self::SQL_LOWER_NAME_LIKE, ['%'.$search.'%'])
                                ->orWhereRaw(self::SQL_LOWER_GARMENT_TYPE_LIKE, ['%'.$search.'%'])
                                ->orWhereRaw('LOWER(material) LIKE ?', ['%'.$search.'%'])
                                ->orWhereRaw('LOWER(description) LIKE ?', ['%'.$search.'%']);
                        });
                },
            ]);
        }

        if ($request->filled('min_rating')) {
            // Same AVG as withAvg() above, repeated: a select alias cannot be used in WHERE/HAVING on Postgres.
            $query->whereRaw('(SELECT AVG(r.rating) FROM store_reviews r WHERE r.store_id = stores.id) >= ?', [$request->float('min_rating')]);
        }
    }

    private function applyDistanceFilter(Builder $query, Request $request): void
    {
        if (! $request->filled('lat') || ! $request->filled('lng')) {
            return;
        }

        $lat = $request->float('lat');
        $lng = $request->float('lng');

        // No geospatial package exists anywhere in this codebase — plain
        // Haversine formula against each store's nearest active branch.
        // No "stores.*," prefix here — withCount()/withAvg() above already
        // add it implicitly; repeating it caused a "duplicate column
        // 'id'" error once paginate() wrapped this into a COUNT subquery.
        $distanceSql = self::distanceSql('stores.id');
        $query->selectRaw("($distanceSql) as distance_km", [$lat, $lng, $lat]);

        if ($request->filled('radius_km')) {
            $query->whereRaw("$distanceSql <= ?", [$lat, $lng, $lat, $request->float('radius_km')]);
        }
    }

    private function applySorting(Builder $query, Request $request): void
    {
        $sortBy = $request->string('sort_by')->toString();
        if (! $sortBy) {
            if ($request->filled('lat') && $request->filled('lng')) {
                // Scenario 1: Location provided -> show all stores nearest to customer
                $query->orderBy('distance_km');
            } else {
                // Scenario 1: No location set -> show premium stores first, then highest ratings & reviews count
                $query->orderByDesc('is_premium')
                    ->orderByDesc('reviews_avg_rating')
                    ->orderByDesc('reviews_count')
                    ->orderByDesc('created_at');
            }
        } else {
            match ($sortBy) {
                'name_asc' => $query->orderBy('name'),
                'rating' => $query->orderByDesc('reviews_avg_rating')->orderByDesc('reviews_count'),
                'distance' => $query->orderBy('distance_km'),
                'price_asc' => $query->orderBy(
                    Service::selectRaw('MIN(base_price)')
                        ->whereColumn('store_id', 'stores.id')
                        ->where('is_active', true)
                ),
                'newest' => $query->orderByDesc('created_at'),
                default => $query->orderByDesc('is_premium')->orderByDesc('created_at'),
            };
        }
    }

    private function fetchStoresWithRelations(Builder $query, Request $request): LengthAwarePaginator
    {
        return $query->with([
            'branches' => fn ($q) => $q->live(),
            'services' => fn ($q) => $q->where('is_active', true)->withCount(['reviews', 'saves', 'jobOrders'])->withAvg('reviews', 'rating'),
            'owner:id,name',
            'catalogItems' => function ($cq) use ($request) {
                $cq->listed()->with('images');
                if ($request->filled('q')) {
                    $search = strtolower((string) $request->string('q'));
                    $cq->orderByRaw('CASE WHEN LOWER(name) LIKE ? OR LOWER(garment_type) LIKE ? OR LOWER(material) LIKE ? OR LOWER(description) LIKE ? OR EXISTS (SELECT 1 FROM services WHERE services.id = catalog_items.service_id AND (LOWER(services.name) LIKE ? OR LOWER(services.category) LIKE ? OR LOWER(services.service_type) LIKE ?)) THEN 0 ELSE 1 END', [
                        '%'.$search.'%',
                        '%'.$search.'%',
                        '%'.$search.'%',
                        '%'.$search.'%',
                        '%'.$search.'%',
                        '%'.$search.'%',
                        '%'.$search.'%',
                    ]);
                }
                // No take() here: a limit inside an eager load caps the rows of ALL the shops together, so most shops got
                // no designs (and no pictures). Each shop is cut to its 10 newest designs after loading (transformStoreCollection).
                $cq->latest();
            },
        ])->paginate($request->input('per_page', 20));
    }

    private function resolveMatchingServices(LengthAwarePaginator $stores, Request $request, ?array $intent): Collection
    {
        // Which of each shop's services the search is actually about: the service itself matches, or one of
        // its listed designs does ("tuxedo" -> Bespoke Suit). The list shows those, not every service the shop
        // has, so a broad service is not offered as a match just because the shop also carries something else.
        if ($stores->isEmpty()) {
            return collect();
        }

        if ($intent !== null) {
            // The services that do what was searched ("fix my pants" -> the alteration service, not the one
            // that makes pants), by the same rule the shop was matched with.
            return Service::whereIn('store_id', $stores->getCollection()->pluck('id'))
                ->where(fn ($sq) => SearchIntent::constrainServices($sq, $intent))
                ->get(['id', 'store_id'])
                ->groupBy('store_id')
                ->map(fn ($rows) => $rows->pluck('id')->values());
        }

        if ($request->filled('q')) {
            $search = '%'.strtolower((string) $request->string('q')).'%';

            return Service::whereIn('store_id', $stores->getCollection()->pluck('id'))
                ->where('is_active', true)
                ->where(function ($sq) use ($search) {
                    $sq->whereRaw(self::SQL_LOWER_NAME_LIKE, [$search])
                        ->orWhereRaw(self::SQL_LOWER_CATEGORY_LIKE, [$search])
                        ->orWhereHas('catalogItems', fn ($cq) => $cq->listed()->where(function ($ccq) use ($search) {
                            $ccq->whereRaw(self::SQL_LOWER_NAME_LIKE, [$search])->orWhereRaw(self::SQL_LOWER_GARMENT_TYPE_LIKE, [$search]);
                        }));
                })
                ->get(['id', 'store_id'])
                ->groupBy('store_id')
                ->map(fn ($rows) => $rows->pluck('id')->values());
        }

        return collect();
    }

    private function transformStoreCollection(LengthAwarePaginator $stores, Request $request, Collection $matchingServiceIds): void
    {
        // withAvg() returns reviews_avg_rating as whatever PDO hands back for
        // AVG() (a numeric string, not a float) since it's not a real column
        // Eloquent can cast — publicProfile()/show() round() it per-model for
        // the same reason; do the same here across the paginated collection.
        $stores->getCollection()->transform(function ($store) use ($request, $matchingServiceIds) {
            if ($request->filled('q')) {
                $store->matching_service_ids = $matchingServiceIds->get($store->id, collect())->all();
            }
            $store->reviews_avg_rating = $store->reviews_avg_rating !== null
                ? round((float) $store->reviews_avg_rating, 1)
                : null;

            // What the app shows as "Premium" / "Featured" is the live plan (withPremiumNow), not the stored flag.
            $store->is_premium = (bool) ($store->is_premium ?? false);
            $store->is_featured = $store->is_premium;
            $store->subscription_plan = $store->is_premium ? 'premium' : null;

            if ($store->relationLoaded('services')) {
                $store->services->each(function ($svc) {
                    $svc->reviews_avg_rating = $svc->reviews_avg_rating !== null
                        ? round((float) $svc->reviews_avg_rating, 1)
                        : null;
                    // The same two numbers the service pages show (ServiceController).
                    $svc->orders_count = (int) ($svc->job_orders_count ?? 0);
                    $svc->saves_count = (int) ($svc->saves_count ?? 0);
                });
            }

            if ($store->relationLoaded('catalogItems')) {
                $store->setRelation('catalogItems', $store->catalogItems->take(10)->values());
            }

            return $store;
        });
    }

    public function publicProfile(Store $store): JsonResponse
    {
        // This route intentionally carries no `auth:sanctum` middleware (it's
        // the public storefront, guests must be able to load it) but the
        // owner still needs to reach their own hidden store's profile to edit
        // it — resolving the guard manually here (instead of relying on
        // route middleware to populate $request->user()) lets a Bearer token
        // still identify the owner without forcing auth on everyone else.
        $viewer = auth('sanctum')->user();
        // Pending/rejected stores are also private — only admin-approved
        // stores may appear publicly, same rule publicIndex() applies.
        $isPubliclyVisible = $store->isPubliclyVisible();
        if (! $isPubliclyVisible && (! $viewer || $viewer->id !== $store->owner_id)) {
            return response()->json(['success' => false, 'message' => 'Store not found'], 404);
        }

        $store->loadCount('reviews');
        $store->loadAvg('reviews', 'rating');
        $store->reviews_avg_rating = round($store->reviews_avg_rating, 1);

        // The same live answer as the shop list (Store::scopeWithPremiumNow): PlanGate counts only a subscription that
        // has not ended, so the shop page's Premium mark always matches the Map and Discover.
        $store->is_premium = PlanGate::tier($store) === 'premium';
        $store->is_featured = $store->is_premium;

        if ($viewer) {
            $store->my_review = StoreReview::where('store_id', $store->id)
                ->where('user_id', $viewer->id)
                ->first(['id', 'rating']);
        } else {
            $store->my_review = null;
        }

        // Column-restricted eager load: this is the public, unauthenticated
        // storefront — the frontend only ever reads id/name/email/profile_picture
        // off `owner` (see StoreProfile.owner in store/[store_id]/page.tsx), but an
        // unrestricted load() was shipping the owner's full User record —
        // phone, exact last_seen_at, bio/education/skills, deleted_at — to any
        // anonymous visitor. Every other public endpoint here (reviews, posts)
        // already minimizes user data the same way; this one was the outlier.
        // The owner viewing their own storefront should still see a branch
        // they just added that hasn't gone through verification yet (or one
        // they've since deactivated) — an anonymous/other visitor only ever
        // sees active branches, same as before.
        $isOwnerViewer = $viewer && $viewer->id === $store->owner_id;
        $store->load(['branches' => function ($query) use ($isOwnerViewer) {
            if (! $isOwnerViewer) {
                $query->live();
            }
        }, 'owner:id,name,profile_picture']);

        // The owner's login email is the account identifier — never part of a public storefront
        // (the shop's own business email/phone are already on the store itself). Admin-side
        // bookkeeping (who approved it, rejection / takedown reasons) is for the owner and admin only.
        if (! $isOwnerViewer) {
            $store->makeHidden(['approved_by', 'rejection_reason', 'admin_hidden_reason', 'deleted_at']);
        }

        return response()->json([
            'success' => true,
            'data' => $store,
        ]);
    }

    public function update(UpdateStoreRequest $request, Store $store): JsonResponse
    {
        $validated = $request->validated();

        // An admin takedown can only be lifted by an admin — without this the
        // owner could flip their own visibility toggle back on. Held silently
        // (not rejected) so the rest of a settings save still goes through.
        if ($store->admin_hidden_at) {
            $validated['is_hidden'] = true;
        }

        $oldPhone = $store->phone;
        $store->update($validated);

        // The main branch's number follows the shop's (it is what Search and the Map show), unless the branch was
        // given a number of its own.
        if (array_key_exists('phone', $validated) && $store->phone !== $oldPhone) {
            $digits = fn ($v) => preg_replace('/\D+/', '', (string) $v);
            $main = $store->branches()->where('is_main', true)->first();
            if ($main && ($digits($main->contact_number) === '' || $digits($main->contact_number) === $digits($oldPhone))) {
                $main->update(['contact_number' => $store->phone]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Store updated successfully.',
            'data' => $store,
        ]);
    }

    public function destroy(Request $request, Store $store): JsonResponse
    {
        if ($request->user()->id !== $store->owner_id) {
            return response()->json([
                'success' => false,
                'message' => "You don't have access to this shop.",
            ], 403);
        }

        $store->delete();

        return response()->json([
            'success' => true,
            'message' => 'Store deleted successfully.',
        ]);
    }
}
