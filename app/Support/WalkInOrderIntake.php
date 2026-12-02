<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\CatalogItem;
use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\OrderRosterImport;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\User;
use App\Notifications\NewJobOrderNotification;
use App\Notifications\OrderUpdateNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A job order the shop writes up at the counter or from an appointment (POST /stores/{store}/jobs,
 * JobOrderController::store; owner and branch managers only). StoreJobOrderRequest checks the request's shape first.
 * Sent by the walk-in form (sutura-client WalkInOrder / walkInSubmit.ts) and by the older repair and
 * from-appointment form (JobCreateForm).
 *
 * check() works in this order and stops at the first problem:
 *   1. option       the price option, written from the option itself
 *   2. lines        each line's / person's size is on the service's chart
 *   3. service      a group order's pieces against the usual minimum; a repair's damage notes
 *   4. duplicate    the customer already has an open order for this service (a warning the shop can pass)
 *   5. defaults     order number, tracking code, branch, payment status, rush fee
 *   6. appointment  an approved visit of this customer, not used yet; what was agreed there carries over; then the design's
 *   7. branch       a branch manager writes orders for their own branch only
 *   8. profiles     people on the team list link only this customer's measurements
 *
 * place() saves the order, its lines and measurement profiles, closes the visit, records the deposit taken at the
 * counter, adds the extra services as linked orders, and tells the shop and the customer.
 */
final class WalkInOrderIntake
{
    /** Marks the deposit saved with the order (its amount is already off the balance). OrderPaymentController reads it. */
    public const CREATION_DEPOSIT_NOTE = 'Initial downpayment recorded during order creation.';

    /** The job order's columns, built from the validated request. */
    private array $v;

    // Saved after the order: they are not job order columns.
    private ?array $items;

    private ?array $recipients;

    private mixed $importId;

    private array $extraServices;

    private ?Service $service;

    private ?ServicePricing $option = null;

    private ?Appointment $appointment = null;

    // The money taken when the order was written up.
    private float $totalAmount = 0.0;

    private float $balance = 0.0;

    private float $initialPayment = 0.0;

    private string $paymentMethod = 'cash';

    public function __construct(private readonly Store $store, private readonly Request $request, array $validated)
    {
        $this->extraServices = $validated['extra_services'] ?? [];
        $this->items = $validated['items'] ?? null;
        $this->recipients = $validated['recipients'] ?? null;
        $this->importId = $validated['roster_import_id'] ?? null;
        unset($validated['extra_services'], $validated['items'], $validated['recipients'], $validated['roster_import_id'], $validated['confirm_below_minimum']);
        // Set explicitly rather than left to the column default, so the create response carries "quantity": 1.
        $validated['quantity'] = $validated['quantity'] ?? 1;
        $this->v = $validated;
        // The service's own rules are enforced on the server too: the client can't be trusted for minimums or repair notes.
        $this->service = Service::find($validated['service_id']);
    }

    /** Runs every rule in order: null when the order can be saved, else the answer for the first problem. */
    public function check(): ?JsonResponse
    {
        $refusal = $this->pickOption()
            ?? $this->checkLines()
            ?? $this->checkServiceRules()
            ?? $this->checkDuplicate();
        if ($refusal) {
            return $refusal;
        }

        $this->fillDefaults();

        if ($refusal = $this->takeFromAppointment()) {
            return $refusal;
        }
        $this->takeFromDesign();

        return $this->checkOwnBranch() ?? $this->checkLinkedProfiles();
    }

    /** Saves the order check() passed and everything that comes with it; returns it as the create response shows it. */
    public function place(): JobOrder
    {
        $store = $this->store;
        $jobOrder = $store->jobOrders()->create($this->v);

        // The order's measurements become a versioned profile of the customer, linked from the order; a team order's
        // Custom Fit wearers each get their own profile, linked from their row.
        JobMeasurementSync::syncForJob($store, $jobOrder);
        JobMeasurementSync::syncRoster($store, $jobOrder);

        $this->saveLines($jobOrder);

        // The customer is listed in the shop's Client Book.
        if ($jobOrder->customer_id) {
            $store->customers()->syncWithoutDetaching([$jobOrder->customer_id]);
        }

        $this->closeAppointment($jobOrder);
        $this->recordDeposit($jobOrder);

        // More services asked for at the same time: each is its own linked order.
        $extraOrders = $this->extraServices ? OrderBatches::attachExtraServices($store, $jobOrder, $this->extraServices) : [];
        $jobOrder->setAttribute('extra_orders', collect($extraOrders)->map(fn ($o) => ['id' => $o->id, 'order_number' => $o->order_number])->values());

        $jobOrder->load(['customer:id,name', 'service', 'assignedStaff:id,name', 'staffStages', 'catalogItem:id,name,fabric_image_url', 'catalogItem.images']);

        $this->notifyShop($jobOrder);
        $this->notifyCustomer($jobOrder, count($extraOrders));

        return $jobOrder;
    }

    // ---------------------------------------------------------------- 1–4. Checks

    /**
     * 1. The option this order is made from: its label, what it covers and what one ordered unit is are written from
     * the option itself and never taken from the client (whatever the client put under those keys is dropped). An
     * option that covers a part decides it for the one wearer and for everyone on a team list; when the service prices
     * each part (sets for most, blouses for some), a person keeps the part they were given, labelled with that part's
     * option. Same rule as the online order.
     */
    private function pickOption(): ?JsonResponse
    {
        foreach (['option', 'option_covers', 'option_sold_as'] as $key) {
            unset($this->v['custom_order_data'][$key]);
        }
        $pricingId = $this->v['pricing_id'] ?? null;
        unset($this->v['pricing_id']);
        $service = $this->service;
        if (! $service || ! $pricingId) {
            return null;
        }

        $option = ServicePricing::where('id', $pricingId)->where('service_id', $service->id)->first();
        if (! $option) {
            return response()->json(['success' => false, 'message' => 'That option is not offered by this service.', 'errors' => ['pricing_id' => ['Choose one of this service\'s options.']]], 422);
        }
        $this->option = $option;
        $this->v['custom_order_data'] = array_merge($this->v['custom_order_data'] ?? [], $option->snapshot());
        if (! in_array($option->covers, ServicePricing::COVERS, true)) {
            return null;
        }

        $this->v['custom_order_data']['measure_area'] = $option->covers;
        if (is_array($this->v['custom_order_data']['team_roster'] ?? null)) {
            $parts = $service->pricing()->whereIn('covers', ServicePricing::COVERS)->get();
            $perPerson = $parts->count() > 1;
            $this->v['custom_order_data']['team_roster'] = array_map(function ($row) use ($option, $parts, $perPerson) {
                if (! is_array($row)) {
                    return $row;
                }
                $mine = $perPerson ? ($option->covers === ($row['measure_area'] ?? null) ? $option : $parts->firstWhere('covers', $row['measure_area'] ?? null)) : null;
                $use = $mine ?? $option;

                return [...$row, 'measure_area' => $use->covers, 'option' => $perPerson ? $use->label : ($row['option'] ?? null), 'sold_as' => $perPerson ? $use->sold_as : ($row['sold_as'] ?? null)];
            }, $this->v['custom_order_data']['team_roster']);
        }

        return null;
    }

    /**
     * 2. The order's lines are saved after the order, so their sizes are checked first (2026-12-02): a size that is not
     * on the service's chart for that person's cut is refused now, instead of the line being dropped quietly later.
     * Nothing is saved by this check.
     */
    private function checkLines(): ?JsonResponse
    {
        if (! $this->service || ! $this->hasLines()) {
            return null;
        }
        $check = JobOrderRosterService::prepare($this->service, $this->store, null, [
            'items' => $this->items,
            'recipients' => $this->recipients,
            'team_roster' => empty($this->recipients) ? ($this->v['custom_order_data']['team_roster'] ?? null) : null,
        ], $this->option, 'store_owner', false, false);
        if ($check['error_message'] !== null) {
            return response()->json(['success' => false, 'message' => $check['error_message'], 'errors' => $check['errors']], 422);
        }

        return null;
    }

    /**
     * 3. A group order counts its people, and its pieces against the service's usual minimum (in pieces, not wearers:
     * 5 people with 2 polos each is 10 pieces), whichever shape it took: a team list, people with lines, lines, or a
     * plain size tally. The owner or a branch manager can go below the minimum (agreed with the customer) after the
     * warning; plain staff ask them. A team service's `quantity` is always 1 (the pieces are in the list). A repair
     * needs its pre-existing damage noted.
     */
    private function checkServiceRules(): ?JsonResponse
    {
        $service = $this->service;
        if (! $service) {
            return null;
        }
        $recipients = $this->recipients;
        $items = $this->items;
        $roster = $this->v['custom_order_data']['team_roster'] ?? null;
        $people = is_array($roster) ? count($roster) : (is_array($recipients) ? count($recipients) : 0);
        // From now on a group order counts its people (tracker); the marker keeps older orders as they were.
        if ($people > 0) {
            $this->v['custom_order_data']['people_count'] = $people;
        }
        $walkInRecQty = is_array($recipients)
            ? collect($recipients)->sum(fn ($r) => is_array($r['items'] ?? null) ? collect($r['items'])->sum(fn ($it) => max(1, (int) ($it['quantity'] ?? 1))) : max(1, (int) ($r['quantity'] ?? 1)))
            : (is_array($items) ? collect($items)->sum(fn ($it) => max(1, (int) ($it['quantity'] ?? 1))) : 0);
        $bulkQty = is_array($roster) && count($roster) > 0
            ? JobOrder::rosterPieces($roster)
            : ($walkInRecQty > 0 ? (int) $walkInRecQty : (int) ($this->v['custom_order_data']['total_quantity'] ?? 0));

        if ($service->hasType(Service::TYPE_BULK_SUBLIMATION)) {
            $this->v['quantity'] = 1;
        }

        if (
            $service->hasType(Service::TYPE_BULK_SUBLIMATION)
            && $service->min_order_qty > 1
            && $bulkQty < $service->min_order_qty
        ) {
            $canContinue = $this->actor()->hasRole('store_owner') || $this->actor()->hasRole('branch_manager');
            if (! ($canContinue && $this->request->boolean('confirm_below_minimum'))) {
                return response()->json([
                    'success' => false,
                    'code' => 'below_minimum',
                    'minimum' => (int) $service->min_order_qty,
                    'quantity' => $bulkQty,
                    'can_continue' => $canContinue,
                    'message' => "Below the usual minimum: {$bulkQty} of {$service->min_order_qty}. ".($canContinue ? 'You can continue if you agreed on it.' : 'Ask the owner or a branch manager.'),
                ], 422);
            }
            $this->v['custom_order_data']['below_minimum'] = ['minimum' => (int) $service->min_order_qty, 'quantity' => $bulkQty];
        }

        if (
            $service->hasType(Service::TYPE_ALTERATION_REPAIR)
            && trim($this->v['custom_order_data']['pre_existing_damage_notes'] ?? '') === ''
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Pre-existing damage/condition notes are required for alteration and repair jobs.',
            ], 422);
        }

        return null;
    }

    /**
     * 4. The same customer may already have an open order for this service (an online request waiting for its garment,
     * or one written up earlier today). Warn, don't block: a second pair of pants is a real second order, so the shop
     * sees the open one and continues only when it means to (confirm_possible_duplicate), like below_minimum.
     */
    private function checkDuplicate(): ?JsonResponse
    {
        $v = $this->v;
        if (! $this->service || empty($v['customer_id']) || ! empty($v['follow_up_of_id']) || $this->request->boolean('confirm_possible_duplicate')) {
            return null;
        }
        $open = JobOrder::where('store_id', $this->store->id)
            ->where('customer_id', $v['customer_id'])
            ->where('service_id', $this->service->id)
            ->whereNotIn('status', ['completed', 'cancelled', 'rejected'])
            ->latest('id')->first();
        if ($open) {
            return response()->json([
                'success' => false,
                'code' => 'possible_duplicate',
                'can_continue' => true,
                'job_order_id' => $open->id,
                'message' => "This customer already has {$open->order_number} for this service".($open->intake_channel === 'online' ? ', sent online' : '')
                    .'. Open that order to add to it, or continue if this is a separate order.',
            ], 422);
        }

        return null;
    }

    // ---------------------------------------------------------------- 5–8. Defaults, appointment, branch, profiles

    /**
     * 5. What the server sets on every order made here. It goes through the ordering flow (quotation -> customer
     * approval -> deposit -> confirmed -> start; repairs are exempt at the gate, OrderReadiness::gated) and is already
     * accepted, since the shop wrote it. Staff are attached later (JobOrderUpdate records who works each stage; people
     * are assigned through job_order_assignees), so assigned_staff_id starts as an explicit null.
     */
    private function fillDefaults(): void
    {
        $this->v['order_number'] = OrderNumber::next($this->store->id);
        $this->v['tracking_code'] = TrackingCode::make($this->store);
        $this->v['order_type'] = $this->v['order_type'] ?? 'walk_in';
        $this->v['uses_confirmation_flow'] = true;
        $this->v['shop_accepted_at'] = now();
        $this->v['assigned_staff_id'] = null;
        unset($this->v['assigned_to']);

        $this->pickBranch();
        $this->setPaymentStatus();
        $this->fillRushFee();
    }

    /**
     * The order's branch: an appointment's branch first (whichever branch the dashboard is showing), else the creator's
     * own branch, else the shop's main branch. Never left empty: an order with no branch disappears from every
     * branch-filtered board.
     */
    private function pickBranch(): void
    {
        if ($this->request->filled('appointment_id')) {
            $apptBranch = Appointment::where('store_id', $this->store->id)->whereKey($this->request->appointment_id)->value('store_branch_id');
            if ($apptBranch) {
                $this->v['store_branch_id'] = $apptBranch;
            }
        }

        $staffProfile = $this->actor()->staffProfile;
        if ($staffProfile && empty($this->v['store_branch_id'])) {
            $this->v['store_branch_id'] = $staffProfile->store_branch_id;
        }

        if (empty($this->v['store_branch_id'])) {
            $mainBranch = $this->store->branches()->where('is_main', true)->first();
            if ($mainBranch) {
                $this->v['store_branch_id'] = $mainBranch->id;
            }
        }
    }

    /** Paid, partly paid or unpaid, from the total and the balance sent. A zero total waits for its quotation: unpaid. */
    private function setPaymentStatus(): void
    {
        $this->totalAmount = (float) $this->v['total_amount'];
        $this->balance = (float) $this->v['balance'];
        $this->initialPayment = $this->totalAmount - $this->balance;
        $this->paymentMethod = $this->v['payment_method'] ?? 'cash';

        if ($this->balance <= 0 && $this->totalAmount > 0) {
            $this->v['payment_status'] = 'paid';
        } elseif ($this->initialPayment > 0) {
            $this->v['payment_status'] = 'partial';
        } else {
            $this->v['payment_status'] = 'unpaid';
        }
    }

    /**
     * A rush order without a fee gets the shop's usual one (a repeat customer, 3+ orders here, gets the reduced rate;
     * not keyed off suki_tag, which is a customer type). Never overrides a fee sent along; editable afterwards.
     */
    private function fillRushFee(): void
    {
        if (! empty($this->v['is_rush']) && empty($this->v['rush_fee']) && $this->totalAmount > 0) {
            $this->v['rush_fee'] = RushFee::amount($this->store, (int) $this->v['customer_id'], (float) $this->totalAmount, (int) ($this->v['quantity'] ?? 1), $this->service ?? null);
        }
    }

    /**
     * 6a. An order made from an appointment: the visit must be approved, this customer's, and not used for an order
     * yet. What was agreed there carries over (photos, link, garment, design, the consultation notes, the branch), but
     * only for what the form did not send at all: a field the form sent, even empty, is the person's choice. The
     * intake channel follows the visit's (online booking or walk-in); any channel the client sent is ignored.
     */
    private function takeFromAppointment(): ?JsonResponse
    {
        if ($this->request->filled('appointment_id')) {
            $candidate = Appointment::find($this->request->appointment_id);
            if ($candidate && $candidate->store_id === $this->store->id) {
                if (! in_array($candidate->status, ['confirmed', 'in_progress', 'completed'], true)) {
                    return response()->json(['success' => false, 'message' => 'Approve the appointment first. A job order can only come from an approved visit.'], 422);
                }
                if ((int) $candidate->customer_id !== (int) $this->v['customer_id']) {
                    return response()->json(['success' => false, 'message' => 'That appointment belongs to a different customer.'], 422);
                }
                if ($candidate->job_order_id) {
                    return response()->json(['success' => false, 'message' => 'A job order was already made from this appointment.'], 422);
                }
                $this->appointment = $candidate;
                $this->carryOverFrom($candidate);
            }
        }

        $this->v['intake_channel'] = $this->appointment?->intake_channel === 'online' ? 'online' : 'walk_in';

        return null;
    }

    private function carryOverFrom(Appointment $appointment): void
    {
        $absent = fn (string $key) => ! $this->request->has($key);
        foreach (['reference_images', 'reference_link', 'garment_category', 'catalog_item_id', 'design_source', 'design_link'] as $key) {
            if ($absent($key) && ! empty($appointment->{$key})) {
                $this->v[$key] = $appointment->{$key};
            }
        }
        // What was said in the consultation travels onto the order, so the people who make it have it too.
        if ($absent('consultation_notes')) {
            $this->v['consultation_notes'] = $this->consultationNotesFrom($appointment);
        }
        if ($absent('store_branch_id') && ! empty($appointment->store_branch_id)) {
            $this->v['store_branch_id'] = $appointment->store_branch_id;
        }
    }

    /**
     * The style notes written at the consultation (what the shop noted at the visit, and the shop's fitting note). The
     * customer's own note goes to the order's notes, their answers to the service's questions and the fabric to the
     * fabric choice, so none of those is repeated here.
     */
    private function consultationNotesFrom(Appointment $a): ?string
    {
        $lines = array_filter([trim((string) $a->visit_notes), trim((string) $a->fitting_notes) !== '' ? "Shop's fitting note: ".trim($a->fitting_notes) : '']);

        return $lines ? implode("\n", $lines) : null;
    }

    /**
     * 6b. A design of this shop linked to the order (optional; most orders are fully custom): with no photo sent, its
     * main gallery photo becomes the reference (else its first photo, else its fabric swatch); its category fills an
     * empty garment category.
     */
    private function takeFromDesign(): void
    {
        if (empty($this->v['catalog_item_id'])) {
            return;
        }
        $catalogItem = CatalogItem::with('images')->find($this->v['catalog_item_id']);
        if (! $catalogItem || $catalogItem->store_id !== $this->store->id) {
            return;
        }
        if (empty($this->v['reference_images'])) {
            $catalogImage = $catalogItem->images->firstWhere('is_primary', true)?->image_url
                ?? $catalogItem->images->first()?->image_url
                ?? $catalogItem->fabric_image_url;
            if ($catalogImage) {
                $this->v['reference_images'] = [$catalogImage];
            }
        }
        if (empty($this->v['garment_category']) && ! empty($catalogItem->category)) {
            $this->v['garment_category'] = $catalogItem->category;
        }
    }

    /** 7. A branch manager works inside their own branch: the order, and the visit it comes from, must be that branch's. */
    private function checkOwnBranch(): ?JsonResponse
    {
        $actor = $this->actor();
        $pinned = $actor->hasRole('store_owner') ? null : $actor->staffProfile?->store_branch_id;
        if (! $pinned) {
            return null;
        }
        $outside = fn ($branch) => $branch && (int) $branch !== (int) $pinned;
        if ($outside($this->v['store_branch_id'] ?? null) || $outside($this->appointment?->store_branch_id)) {
            return response()->json(['success' => false, 'message' => 'You can only create orders for your own branch.'], 403);
        }
        $this->v['store_branch_id'] = (int) $pinned;

        return null;
    }

    /** 8. A wearer may only be linked to a profile of this customer in this shop: no one else's measurements. */
    private function checkLinkedProfiles(): ?JsonResponse
    {
        $linked = collect($this->v['custom_order_data']['team_roster'] ?? [])->pluck('measurement_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($linked->isNotEmpty() && Measurement::where('store_id', $this->store->id)->where('customer_id', $this->v['customer_id'])->whereIn('id', $linked)->count() !== $linked->count()) {
            return response()->json(['success' => false, 'message' => 'A person on the team list is linked to measurements that do not belong to this customer.'], 422);
        }

        return null;
    }

    // ---------------------------------------------------------------- Saving

    /**
     * The order's people / lines: from a checked spreadsheet import, else from the lines, people or team list sent;
     * a one-person order gets one line too, so the size counts include it.
     */
    private function saveLines(JobOrder $jobOrder): void
    {
        $store = $this->store;
        if ($this->importId) {
            $import = OrderRosterImport::where('store_id', $store->id)->find((int) $this->importId);
            if ($import && $import->valid_rows > 0) {
                RosterImportService::commitToOrder($import, $jobOrder, true);
                $jobOrder->refresh();
            }
        } elseif ($this->hasLines()) {
            $normInput = [
                'items' => $this->items,
                'recipients' => $this->recipients,
                'team_roster' => empty($this->recipients) ? ($jobOrder->custom_order_data['team_roster'] ?? null) : null,
                'roster_unit' => $this->v['custom_order_data']['roster_unit'] ?? ($store->default_measurement_unit ?: 'in'),
            ];
            $normPrepared = JobOrderRosterService::prepare(
                $this->service,
                $store,
                $jobOrder->customer_id,
                $normInput,
                $this->option,
                'store_owner',
                true,
                false,
            );
            if ($normPrepared['error_message'] === null && ($normPrepared['items'] !== [] || $normPrepared['recipients'] !== [])) {
                JobOrderRosterService::persist($jobOrder, $store, $this->service, $normPrepared, true);
                $jobOrder->refresh();
            }
        }
        if ($this->service && ! $this->importId) {
            JobOrderRosterService::itemizeSingleOrder($jobOrder, $store);
            $jobOrder->refresh();
        }
    }

    /**
     * The visit the order came from is linked to it and closed: completed (if still open) and converted to a job, so
     * booking-conversion reports count it whichever way the order was made. An outcome already set is kept.
     */
    private function closeAppointment(JobOrder $jobOrder): void
    {
        if (! $this->appointment) {
            return;
        }
        $this->appointment->update(array_filter([
            'job_order_id' => $jobOrder->id,
            'outcome' => 'converted_to_job',
            'status' => in_array($this->appointment->status, ['pending', 'confirmed', 'in_progress'], true) ? 'completed' : null,
        ]));
    }

    /**
     * The deposit taken at the counter. The balance already has it taken off (balance = total - deposit), so it is saved
     * as verified: money in hand. Leaving it unverified made Verify subtract it a second time.
     */
    private function recordDeposit(JobOrder $jobOrder): void
    {
        if ($this->initialPayment <= 0) {
            return;
        }
        $jobOrder->payments()->create([
            'amount' => $this->initialPayment,
            'payment_method' => $this->paymentMethod,
            'source' => 'walk_in',
            'type' => $this->balance <= 0 ? 'full' : 'deposit',
            'recorded_by' => $this->actor()->id,
            'verified_at' => now(),
            'verified_by' => $this->actor()->id,
            'notes' => self::CREATION_DEPOSIT_NOTE,
        ]);
    }

    /**
     * "New Job Order Created": the owner, plus the managers of the order's branch (never other branches'). The notice
     * carries the branch, so the owner's bell shows it under that branch (NotificationController::feed).
     */
    private function notifyShop(JobOrder $jobOrder): void
    {
        $store = $this->store;
        $recipients = collect([$store->owner]);
        if ($jobOrder->store_branch_id) {
            $recipients = $recipients->merge(User::whereHas('staffProfile', fn ($q) => $q->where('store_id', $store->id)
                ->where('store_branch_id', $jobOrder->store_branch_id)
                ->where('is_branch_manager', true))->get());
        }

        foreach ($recipients->filter()->unique('id') as $user) {
            SafeNotify::send($user, new NewJobOrderNotification($jobOrder));
        }
    }

    /** The customer hears it was written up, with the code to follow it; their extra orders are on the same page. */
    private function notifyCustomer(JobOrder $jobOrder, int $more): void
    {
        SafeNotify::send($jobOrder->customer()->first(), new OrderUpdateNotification(
            $jobOrder,
            'created',
            'Order received',
            "Your order {$jobOrder->order_number} at {$this->store->name} has been written up".($more > 0 ? " (with {$more} more linked ".($more === 1 ? 'order' : 'orders').')' : '')
                .". Follow it under My Orders or with the tracking code {$jobOrder->tracking_code}.",
            $this->actor(),
        ));
    }

    // ---------------------------------------------------------------- Small helpers

    private function actor(): User
    {
        return $this->request->user();
    }

    private function hasLines(): bool
    {
        return ! empty($this->items) || ! empty($this->recipients) || ! empty($this->v['custom_order_data']['team_roster']);
    }
}
