<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\StoreMeasurementRequest;
use App\Models\Appointment;
use App\Models\CatalogItem;
use App\Models\Measurement;
use App\Models\Store;
use App\Support\BranchPin;
use App\Support\JobMeasurementSync;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class MeasurementController extends Controller
{
    private const RELATIONS = ['customer:id,name', 'service:id,name', 'catalogItem:id,name'];

    /** Adds order & garment usage counts + recent order references from normalized `job_order_items` in a single batch query. */
    private function attachUsageStats($measurements)
    {
        $ids = $measurements->pluck('id')->all();
        if ($ids === []) {
            return $measurements;
        }

        $itemStats = DB::table('job_order_items')
            ->join('job_orders', 'job_orders.id', '=', 'job_order_items.job_order_id')
            ->whereIn('job_order_items.measurement_id', $ids)
            ->whereNull('job_orders.deleted_at')
            ->selectRaw('job_order_items.measurement_id, COUNT(DISTINCT job_order_items.job_order_id) as orders_count, COUNT(*) as items_count, COALESCE(SUM(job_order_items.garment_count), 0) as garments_count')
            ->groupBy('job_order_items.measurement_id')
            ->get()
            ->keyBy('measurement_id');

        $linkedOrdersByMid = DB::table('job_order_items')
            ->join('job_orders', 'job_orders.id', '=', 'job_order_items.job_order_id')
            ->whereIn('job_order_items.measurement_id', $ids)
            ->whereNull('job_orders.deleted_at')
            ->select('job_order_items.measurement_id', 'job_orders.id as job_order_id', 'job_orders.order_number', 'job_orders.status', 'job_order_items.garment_part', 'job_order_items.quantity', 'job_order_items.garment_count')
            ->orderByDesc('job_orders.id')
            ->get()
            ->groupBy('measurement_id');

        $measurements->each(function (Measurement $m) use ($itemStats, $linkedOrdersByMid) {
            $stat = $itemStats->get($m->id);
            $directCount = $m->relationLoaded('jobOrders') ? $m->jobOrders->count() : 0;
            $itemOrders = (int) ($stat->orders_count ?? 0);
            $m->setAttribute('used_in_items_count', (int) ($stat->items_count ?? 0));
            $m->setAttribute('used_garments_count', (int) ($stat->garments_count ?? 0));
            $m->setAttribute('used_in_orders_count', max($directCount, $itemOrders));
            $m->setAttribute('used_item_orders', ($linkedOrdersByMid->get($m->id) ?? collect())->take(10)->values());
        });

        return $measurements;
    }

    /** Applies case-insensitive search and garment/service filters cleanly across both MySQL & SQLite. */
    private function applyFilters($query, Request $request, bool $includeCustomerSearch = false): void
    {
        if ($request->filled('search')) {
            $needle = '%'.mb_strtolower(trim((string) $request->query('search'))).'%';
            $query->where(function ($q) use ($needle, $includeCustomerSearch) {
                $q->whereRaw('LOWER(profile_name) LIKE ?', [$needle]);
                if ($includeCustomerSearch) {
                    $q->orWhereHas('customer', fn ($cq) => $cq->whereRaw('LOWER(name) LIKE ?', [$needle]));
                }
            });
        }
        if ($request->filled('service_id')) {
            $query->where('service_id', (int) $request->query('service_id'));
        }
        if ($request->filled('store_id')) {
            $query->where('store_id', (int) $request->query('store_id'));
        }
        if ($request->filled('garment')) {
            $g = mb_strtolower(trim((string) $request->query('garment')));
            $query->where(function ($q) use ($g) {
                $q->whereRaw('LOWER(profile_name) LIKE ?', ['%'.$g.'%'])
                    ->orWhere('metrics->garment', $g);
            });
        }
    }

    /**
     * What a measurement is for: naming a design also names its service, and a measurement taken at an
     * appointment is for whatever that appointment booked unless the shop says otherwise.
     */
    private function withPurpose(array $data, ?Appointment $appointment): array
    {
        $data['service_id'] = $data['service_id'] ?? null;
        $data['catalog_item_id'] = $data['catalog_item_id'] ?? null;

        if (! $data['service_id'] && ! $data['catalog_item_id'] && $appointment) {
            $data['service_id'] = $appointment->service_id;
            $data['catalog_item_id'] = $appointment->catalog_item_id;
        }
        if ($data['catalog_item_id'] && ! $data['service_id']) {
            $data['service_id'] = CatalogItem::whereKey($data['catalog_item_id'])->value('service_id');
        }

        return $data;
    }

    /**
     * Cross-store "My Measurements" for whoever is logged in — the customer
     * counterpart to index() above, which is store-scoped and staff/owner
     * only. Same "Measurement Obfuscation" privacy rule the doc corpus
     * describes (customer-module/customer/01_account_and_auth/26 §1) is
     * satisfied by construction here: this only ever returns rows where
     * customer_id is the caller's own id, so no other customer's body
     * measurements are ever reachable through this endpoint. Read-only —
     * a customer can view what a store's staff recorded, not edit it.
     */
    public function myMeasurements(Request $request): JsonResponse
    {
        $customerId = $request->user()->id;

        // Backfill lazily, same rule as the store-scoped index() (?customer_id=): any of this
        // customer's job orders that still carry measurements in custom_order_data but no linked
        // profile gets one now, so "My Measurements" never misses what the shop recorded.
        // Runs for the shops this customer belongs to (added by the shop, or already ordered from).
        $backfillStores = Store::where(function ($q) use ($customerId) {
            $q->whereHas('customers', fn ($pq) => $pq->where('users.id', $customerId))
                ->orWhereHas('jobOrders', fn ($jq) => $jq->where('customer_id', $customerId));
        })->pluck('id');
        foreach ($backfillStores as $backfillStoreId) {
            if ($backfillStore = Store::find($backfillStoreId)) {
                JobMeasurementSync::syncForCustomer($backfillStore, $customerId);
            }
        }

        // Each version carries the customer's own job orders it was used for, so My Measurements can show them order by order.
        $query = Measurement::where('customer_id', $customerId)
            ->with([
                'store:id,name,slug,logo_path',
                'service:id,name',
                'catalogItem:id,name',
                'jobOrders' => fn ($q) => $q->where('customer_id', $customerId)
                    ->select('id', 'measurement_id', 'order_number', 'status', 'garment_category', 'catalog_item_id', 'service_id', 'due_date', 'created_at')
                    ->with(['catalogItem:id,name', 'service:id,name'])
                    ->latest(),
            ])
            ->orderBy('profile_name')
            ->orderBy('version');

        $this->applyFilters($query, $request, false);
        $measurements = $this->attachUsageStats($query->get());

        return response()->json([
            'success' => true,
            'data' => $measurements,
            'total' => $measurements->count(),
        ]);
    }

    /** Customer creates a reusable measurement profile for themselves or a named wearer without altering past orders. */
    public function storeMyProfile(Request $request): JsonResponse
    {
        $customerId = $request->user()->id;
        $validated = $request->validate([
            'store_id' => 'required|integer|exists:stores,id',
            'profile_name' => 'required|string|max:120',
            'service_id' => 'nullable|integer',
            'catalog_item_id' => 'nullable|integer',
            'metrics' => 'required|array',
            'notes' => 'nullable|string|max:1000',
            'photo_urls' => 'nullable|array|max:6',
            'photo_urls.*' => 'string|max:2048',
        ]);

        $store = Store::findOrFail((int) $validated['store_id']);
        $saved = JobMeasurementSync::saveProfile(
            $store,
            $customerId,
            trim($validated['profile_name']),
            $validated['metrics'],
            array_values((array) ($validated['photo_urls'] ?? [])),
            'customer',
            trim((string) ($validated['notes'] ?? '')) ?: 'Saved by customer',
        );
        if (! empty($validated['service_id']) || ! empty($validated['catalog_item_id'])) {
            $saved->update([
                'service_id' => $validated['service_id'] ?? $saved->service_id,
                'catalog_item_id' => $validated['catalog_item_id'] ?? $saved->catalog_item_id,
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => $this->attachUsageStats(collect([$saved->load(['store:id,name,slug,logo_path', 'service:id,name', 'catalogItem:id,name'])]))->first(),
        ], 201);
    }

    /** Customer creates the next version of their profile (closes previous version cleanly, snapshots on past orders stay untouched). */
    public function updateMyProfile(Request $request, Measurement $measurement): JsonResponse
    {
        if ((int) $measurement->customer_id !== (int) $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Measurement profile not found.'], 404);
        }
        if ($measurement->superseded_at !== null) {
            return response()->json(['success' => false, 'message' => 'Only the current version can be updated.'], 422);
        }

        $validated = $request->validate([
            'profile_name' => 'sometimes|required|string|max:120',
            'metrics' => 'sometimes|array',
            'notes' => 'nullable|string|max:1000',
            'photo_urls' => 'nullable|array|max:6',
            'photo_urls.*' => 'string|max:2048',
        ]);

        $store = $measurement->store;
        if (! $store) {
            return response()->json(['success' => false, 'message' => 'Associated shop no longer exists.'], 422);
        }

        $measurement->update(['superseded_at' => now()]);
        $nextVersion = $store->measurements()->create([
            'customer_id' => $measurement->customer_id,
            'appointment_id' => $measurement->appointment_id,
            'service_id' => $measurement->service_id,
            'catalog_item_id' => $measurement->catalog_item_id,
            'source' => 'customer',
            'profile_name' => trim((string) ($validated['profile_name'] ?? $measurement->profile_name)),
            'version' => (int) $measurement->version + 1,
            'metrics' => $validated['metrics'] ?? $measurement->metrics,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $measurement->notes,
            'photo_urls' => array_key_exists('photo_urls', $validated) ? $validated['photo_urls'] : $measurement->photo_urls,
            'status' => $measurement->status ?: 'finalized',
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->attachUsageStats(collect([$nextVersion->load(['store:id,name,slug,logo_path', 'service:id,name', 'catalogItem:id,name'])]))->first(),
        ]);
    }

    public function index(Store $store, Request $request): JsonResponse
    {
        // Returns every version of every profile — the frontend groups these
        // by profile_name and lets the store owner switch between versions
        // client-side (see MeasurementList's version selector), so history
        // has to be in this same response, not a separate endpoint.
        $query = $store->measurements()->with(['customer:id,name,email,contact_email', 'service:id,name', 'catalogItem:id,name', 'jobOrders:id,measurement_id,order_number,status']);

        if ($request->has('appointment_id')) {
            $query->where('appointment_id', $request->appointment_id);
        } elseif ($request->has('customer_id')) {
            // Backfill lazily: any of this customer's job orders that still
            // carry measurements in custom_order_data but have no linked
            // profile (e.g. created before the sync existed) gets one now,
            // so the customer listing never misses a measurement.
            JobMeasurementSync::syncForCustomer($store, (int) $request->customer_id);
            $query->where('customer_id', $request->customer_id);
        }
        $this->applyFilters($query, $request, true);

        return response()->json([
            'success' => true,
            'data' => $this->attachUsageStats($query->get()),
        ]);
    }

    public function store(StoreMeasurementRequest $request, Store $store): JsonResponse
    {
        $data = $request->validated();
        $data['metrics'] = $data['metrics'] ?? []; // photo-only profiles carry no typed values
        // The visit must be this shop's own (and, for a branch-pinned account, this branch's): another shop's or branch's
        // visit is never read for its service / design.
        $pin = BranchPin::of($request->user());
        $appointment = isset($data['appointment_id']) ? $store->appointments()->find($data['appointment_id']) : null;
        if (isset($data['appointment_id']) && (! $appointment || ($pin && $appointment->store_branch_id && (int) $appointment->store_branch_id !== $pin))) {
            return response()->json(['success' => false, 'message' => 'That visit does not belong to your branch.'], 403);
        }
        $data = $this->withPurpose($data, $appointment);
        $measurement = $store->measurements()->create($data);

        return response()->json([
            'success' => true,
            'data' => $measurement->load(self::RELATIONS),
        ], 201);
    }

    public function show(Store $store, Measurement $measurement): JsonResponse
    {
        if ($measurement->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This measurement isn't part of your shop."], 403);
        }

        return response()->json([
            'success' => true,
            'data' => $measurement->load(self::RELATIONS),
        ]);
    }

    public function update(Request $request, Store $store, Measurement $measurement): JsonResponse
    {
        if ($measurement->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This measurement isn't part of your shop."], 403);
        }

        // A superseded (past) version is a read-only historical record — you
        // view it, you don't edit it. Only the current version can be saved,
        // which is what actually creates the next version.
        if ($measurement->superseded_at !== null) {
            return response()->json(['success' => false, 'message' => 'This is a past version and cannot be edited. View the current version to make changes.'], 422);
        }

        $validated = $request->validate([
            'source' => 'nullable|in:store_owner,customer',
            'service_id' => ['nullable', 'integer', Rule::exists('services', 'id')->where('store_id', $store->id)],
            'catalog_item_id' => ['nullable', 'integer', Rule::exists('catalog_items', 'id')->where('store_id', $store->id)],
            'metrics' => 'sometimes|array',
            'measurements' => 'sometimes|array',
            'notes' => 'nullable|string',
            'photo_urls' => 'nullable|array|max:6',
            'photo_urls.*' => 'string|max:2048',
            'status' => 'nullable|in:finalized,pending_fitting',
        ]);

        if (isset($validated['measurements'])) {
            $validated['metrics'] = $validated['measurements'];
            unset($validated['measurements']);
        }

        // Saving an edit never overwrites the current row in place — it closes
        // out this version (superseded_at) and inserts the next one, so a
        // store owner can always look back at what a customer's measurements
        // were at an earlier fitting instead of losing that the moment it's
        // updated.
        $measurement->update(['superseded_at' => now()]);

        $purpose = $this->withPurpose([
            'service_id' => array_key_exists('service_id', $validated) ? $validated['service_id'] : $measurement->service_id,
            'catalog_item_id' => array_key_exists('catalog_item_id', $validated) ? $validated['catalog_item_id'] : $measurement->catalog_item_id,
        ], null);

        $nextVersion = $store->measurements()->create([
            'customer_id' => $measurement->customer_id,
            'appointment_id' => $measurement->appointment_id,
            'service_id' => $purpose['service_id'],
            'catalog_item_id' => $purpose['catalog_item_id'],
            'source' => $validated['source'] ?? $measurement->source,
            'profile_name' => $measurement->profile_name,
            'version' => $measurement->version + 1,
            'metrics' => $validated['metrics'] ?? $measurement->metrics,
            'notes' => array_key_exists('notes', $validated) ? $validated['notes'] : $measurement->notes,
            'photo_urls' => array_key_exists('photo_urls', $validated) ? $validated['photo_urls'] : $measurement->photo_urls,
            'status' => $validated['status'] ?? $measurement->status,
        ]);

        return response()->json([
            'success' => true,
            'data' => $nextVersion->load(self::RELATIONS),
        ]);
    }

    public function destroy(Store $store, Measurement $measurement): JsonResponse
    {
        if ($measurement->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This measurement isn't part of your shop."], 403);
        }

        // Deleting a profile removes its whole version history, not just the
        // current snapshot — otherwise old versions would be left orphaned
        // with no current row pointing at them.
        Measurement::where('store_id', $store->id)
            ->where('customer_id', $measurement->customer_id)
            ->where('profile_name', $measurement->profile_name)
            ->delete();

        return response()->json([
            'success' => true,
            'message' => 'Measurement deleted successfully',
        ]);
    }
}
