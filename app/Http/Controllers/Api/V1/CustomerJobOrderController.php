<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Store\PlaceServiceOrderRequest;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Notifications\NewJobOrderNotification;
use App\Support\OrderNumber;
use App\Support\OrderRequirements;
use App\Support\ServiceOrderIntake;
use App\Support\ShopActivityNotifier;
use App\Support\TrackingCode;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Orders a signed-in customer places with a shop (routes/api.php, customer group, under /stores/{store:slug}):
 * POST repair-requests, POST order-requests, POST service-orders and GET service-order/payment-policy.
 * Every one starts as a pending online order the shop confirms; the shop's own side is JobOrderController.
 */
class CustomerJobOrderController extends Controller
{
    /**
     * Customer-facing "Request a Repair" — the first-ever customer-initiated
     * job order creation path (every other job order is still created by
     * the store owner/staff dashboard). Deliberately narrow: only fires for
     * a Service actually tagged alteration_repair, and pricing comes only
     * from that service's own real ServicePricing rows (never a guessed
     * flat amount) — a repair with no matching pricing line can't be priced
     * honestly here, so it's rejected rather than defaulting to 0.
     */
    public function repairRequest(Request $request, Store $store): JsonResponse
    {
        $validated = $request->validate([
            'service_id' => 'required|integer',
            'garment_description' => 'required|string|max:500',
            'pre_existing_damage_notes' => 'required|string|max:2000',
            // A fit change (hem, shorten, take in) needs only the part being changed: where, and by how much. Not a body measurement.
            'local_adjustment' => 'nullable|string|max:500',
            'pricing_ids' => 'required|array|min:1',
            'pricing_ids.*' => 'integer',
            'reference_images' => 'nullable|array|max:10',
            'reference_images.*' => 'string|max:1000',
            // Optional: the repair form doesn't ask for it. When sent, it must be a real number (same check as the
            // online order) and it becomes the customer's profile number.
            'contact_phone' => ['nullable', 'string', 'max:30', function (string $attribute, mixed $value, \Closure $fail) {
                if (\App\Support\PhoneNumber::normalize((string) $value) === null) {
                    $fail('Enter a valid contact number, for example 0917 123 4567.');
                }
            }],
        ]);

        if (! empty($validated['contact_phone'])) {
            $canonicalContact = \App\Support\PhoneNumber::normalize((string) $validated['contact_phone']);
            if ($canonicalContact && $request->user()->phone !== $canonicalContact) {
                $request->user()->update(['phone' => $canonicalContact]);
            }
        }

        $service = Service::where('id', $validated['service_id'])
            ->where('store_id', $store->id)
            ->first();

        if (! $service || ! $service->hasType(Service::TYPE_ALTERATION_REPAIR)) {
            return response()->json(['success' => false, 'message' => 'This store has no matching repair/alteration service.'], 404);
        }

        $pricingRows = ServicePricing::where('service_id', $service->id)
            ->whereIn('id', $validated['pricing_ids'])
            ->get();

        if ($pricingRows->count() !== count($validated['pricing_ids'])) {
            return response()->json(['success' => false, 'message' => 'One or more selected repair items are no longer available.'], 422);
        }

        $totalAmount = (float) $pricingRows->sum('amount');

        $mainBranch = $store->branches()->where('is_main', true)->first();

        $orderNumber = OrderNumber::next($store->id);
        $jobOrder = $store->jobOrders()->create([
            'order_number' => $orderNumber,
            'tracking_code' => TrackingCode::make($store),
            'intake_channel' => 'online',
            'store_branch_id' => $mainBranch?->id,
            'customer_id' => $request->user()->id,
            'service_id' => $service->id,
            'garment_category' => 'alteration_repair',
            'total_amount' => $totalAmount,
            'balance' => $totalAmount,
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'reference_images' => $validated['reference_images'] ?? [],
            'custom_order_data' => [
                // The customer's original request, written once at submission and
                // never overwritten — kept out of `notes` specifically because
                // `notes` is where staff/owner operational commentary gets appended
                // elsewhere in this codebase (e.g. AppointmentController::complete()'s
                // fitting-notes append). Mixing the two would let staff text drift
                // the customer's own repair request out of view.
                'repair_note' => $validated['garment_description'],
                'pre_existing_damage_notes' => $validated['pre_existing_damage_notes'],
                'local_adjustment' => trim((string) ($validated['local_adjustment'] ?? '')) ?: null,
                'repair_items' => $pricingRows->map(fn ($p) => ['label' => $p->label, 'amount' => (float) $p->amount])->values()->all(),
            ],
        ]);

        $jobOrder->load(['customer:id,name', 'service']);

        // The customer lands in the shop's Client Book (never detached from the others).
        $store->customers()->syncWithoutDetaching([$request->user()->id]);

        $storeOwner = $store->owner;
        if ($storeOwner) {
            $storeOwner->notify(new NewJobOrderNotification($jobOrder));
        }
        ShopActivityNotifier::onlineRequest($store, $jobOrder);

        return response()->json(['success' => true, 'data' => $jobOrder], 201);
    }

    /**
     * Customer-facing general order request: a made-to-measure garment or service with no appointment and no
     * catalog design. It waits as a pending request for the shop to accept, then to price. Nothing is paid
     * and nothing starts here. Repairs and bulk orders keep their own entry points (price list / roster).
     */
    public function orderRequest(Request $request, Store $store): JsonResponse
    {
        $validated = $request->validate([
            'service_id' => 'required|integer',
            'garment_description' => 'required|string|min:5|max:1000',
            'quantity' => 'nullable|integer|min:1|max:50',
            'measurements_note' => 'nullable|string|max:1000',
            'own_fabric' => 'nullable|boolean',
            'reference_images' => 'nullable|array|max:10',
            'reference_images.*' => 'string|max:1000',
            'store_branch_id' => 'nullable|integer',
        ]);

        $service = Service::where('id', $validated['service_id'])->where('store_id', $store->id)->first();
        if (! $service) {
            return response()->json(['success' => false, 'message' => 'That service is not offered by this shop.'], 404);
        }
        if ($service->hasType(Service::TYPE_ALTERATION_REPAIR)) {
            return response()->json(['success' => false, 'message' => 'For repairs and alterations, use "Request a repair".'], 422);
        }
        if ($service->hasType(Service::TYPE_BULK_SUBLIMATION)) {
            return response()->json(['success' => false, 'message' => 'For team or bulk orders, use the bulk order form.'], 422);
        }

        $quantity = max(1, (int) ($validated['quantity'] ?? 1));
        if ((int) $service->min_order_qty > 1 && $quantity < (int) $service->min_order_qty) {
            $minimum = (int) $service->min_order_qty;

            return response()->json([
                'success' => false,
                'code' => 'below_minimum',
                'minimum' => $minimum,
                'quantity' => $quantity,
                'message' => "This service requires a minimum order of {$minimum} pieces.",
            ], 422);
        }

        $branch = ! empty($validated['store_branch_id'])
            ? $store->branches()->where('id', $validated['store_branch_id'])->first()
            : null;
        $branch ??= $store->branches()->where('is_main', true)->first();

        $orderNumber = OrderNumber::next($store->id);
        $jobOrder = $store->jobOrders()->create([
            'order_number' => $orderNumber,
            'tracking_code' => TrackingCode::make($store),
            'intake_channel' => 'online',
            'store_branch_id' => $branch?->id,
            'customer_id' => $request->user()->id,
            'service_id' => $service->id,
            'quantity' => $validated['quantity'] ?? 1,
            'material_source' => ! empty($validated['own_fabric']) ? 'customer_supplied' : 'store_supplied',
            'total_amount' => 0,
            'balance' => 0,
            'payment_status' => 'unpaid',
            'status' => 'pending',
            'uses_confirmation_flow' => true,
            'notes' => 'Online request: '.trim($validated['garment_description']),
            'reference_images' => $validated['reference_images'] ?? [],
            'custom_order_data' => array_filter([
                'request_note' => trim($validated['garment_description']),
                'measurements_note' => trim((string) ($validated['measurements_note'] ?? '')) ?: null,
            ]),
        ]);
        $jobOrder->load(['customer:id,name', 'service']);

        // The customer lands in the shop's Client Book (never detached from the others).
        $store->customers()->syncWithoutDetaching([$request->user()->id]);

        $store->owner?->notify(new NewJobOrderNotification($jobOrder));
        ShopActivityNotifier::onlineRequest($store, $jobOrder);

        return response()->json(['success' => true, 'data' => $jobOrder], 201);
    }

    /**
     * Customer-facing "Online Order" off a store service page: one service or combo set, for one person or a group.
     * The same four parts as the shop's walk-in wizard, stored under the same custom_order_data keys so the shop reads
     * both kinds of order alike. The rules live in App\Support\ServiceOrderIntake.
     */
    public function serviceOrder(PlaceServiceOrderRequest $request, Store $store): JsonResponse
    {
        $order = new ServiceOrderIntake($store, $request->user()->id, $request->validated());
        if ($refusal = $order->check()) {
            return $refusal;
        }

        return response()->json(['success' => true, 'data' => $order->place()], 201);
    }

    /**
     * What the signed-in customer's online order will actually be asked to pay up front,
     * for the "Online Order" wizard's payment step: the same effective policy
     * ServiceOrderIntake applies (trusted customers owe no deposit), so the wizard
     * never has to re-derive — or see — the trust flag itself. Read-only, no rules change.
     */
    public function paymentPolicy(Store $store, Request $request): JsonResponse
    {
        $request->validate(['service_id' => ['required', 'integer', Rule::exists('services', 'id')->where('store_id', $store->id)]]);
        $service = $store->services()->find($request->input('service_id'));
        // A combo package ordered as one set runs under the package's own requirements (same as the order itself).
        $package = $request->filled('service_package_id')
            ? \App\Models\ServicePackage::where('store_id', $store->id)->where('is_active', true)->find((int) $request->input('service_package_id'))
            : null;

        // A design of this service pays by its own rule first (design → service → shop), the same as the order itself.
        $design = ! $package && $request->filled('catalog_item_id')
            ? $store->catalogItems()->where('service_id', $service->id)->find((int) $request->input('catalog_item_id'))
            : null;
        $requirements = OrderRequirements::forOrder($store, $package ? [$package] : [$design, $service], false);
        $rushRequirements = OrderRequirements::forOrder($store, $package ? [$package] : [$design, $service], true);
        // The share paid when ordering, worked out exactly like ServiceOrderIntake::checkPayment() works out the amount due, so the
        // order form shows the same percent the server will ask for (e.g. 70% for a gown, 100% for full payment).
        $percentDue = fn (array $r): int => $r['payment_policy'] === 'full'
            ? 100
            : (int) round(OrderRequirements::depositFraction($r['payment_policy'], $r['payment_policy_percent']) * 100);

        return response()->json([
            'success' => true,
            'data' => [
                'payment_policy' => $requirements['payment_policy'],
                'payment_policy_percent' => $requirements['payment_policy_percent'],
                // What is paid now, in percent of the total: a usual order, and a rush order (its own rule when set).
                'deposit_percent' => $percentDue($requirements),
                'rush_deposit_percent' => $percentDue($rushRequirements),
                // A rush order's own rule (full or deposit); null = the same as the usual one.
                'rush_payment_policy' => $requirements['rush_payment_policy'],
                // What rush adds for this customer (half for a repeat customer); 0 when the shop takes no rush orders.
                // The service's own rush rule when it has one (no rush, or its own fee), else the shop's.
                'rush_available' => \App\Support\RushFee::available($store, $service),
                // percent: that percent of the price · per_piece: that many pesos for every piece.
                'rush_fee_mode' => \App\Support\RushFee::rules($store, $service)['mode'],
                'rush_fee_percent' => \App\Support\RushFee::percentFor($store, $request->user()->id, $service),
                'rush_fee_per_piece' => \App\Support\RushFee::perPieceFor($store, $request->user()->id, $service),
            ],
        ]);
    }
}
