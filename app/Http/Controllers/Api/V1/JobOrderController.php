<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksOrderAccess;
use App\Http\Controllers\Controller;
use App\Http\Requests\Store\StoreJobOrderRequest;
use App\Http\Requests\Store\UpdateJobOrderRequest;
use App\Models\Appointment;
use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\Store;
use App\Support\DesignPricing;
use App\Support\JobOrderPurger;
use App\Support\JobOrderUpdate;
use App\Support\SafeNotify;
use App\Support\ShopActivityNotifier;
use App\Support\StaffJobUpdateGuard;
use App\Support\WalkInOrderIntake;
use App\Notifications\CustomMessageNotification;
use App\Notifications\JobStatusUpdatedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class JobOrderController extends Controller
{
    use ChecksOrderAccess;

    public function index(Store $store, Request $request): JsonResponse
    {
        $query = $store->jobOrders()->with([
            'customer:id,name,suki_tag',
            'service',
            'assignedStaff:id,name,email',
            'assignedTo:id,name,email',
            'branch:id,name',
            'catalogItem:id,name,garment_type,price,fabric_image_url',
            'catalogItem.images',
            // The Being made card names the tailor (lead first).
            'assignees:id,job_order_id,user_id,role',
            'assignees.user:id,name',
        ]);

        $user = $request->user();

        // Staff/branch managers pinned to a branch only ever see that branch's jobs (the per-action branch check
        // elsewhere matches it), and plain staff only the orders assigned to them (team lead's rule). The Sizes page
        // uses the same scope.
        $query->visibleToShopUser($user, $request->filled('branch_id') ? $request->branch_id : null);

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        // Used by the appointment Complete flow to look up a specific
        // customer's job orders (e.g. to link a Fitting/Pickup appointment)
        // without being limited to whatever page of the full store-wide list
        // happens to be loaded elsewhere.
        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->has('assigned_staff_id')) {
            $query->where('assigned_staff_id', $request->assigned_staff_id);
        }

        // "My jobs": ones I'm attributed to (I moved them into a production stage) or hold as the assigned staff.
        if ($request->boolean('mine')) {
            $myUserId = $request->user()->id;
            $query->where(function ($q) use ($myUserId) {
                $q->where('assigned_staff_id', $myUserId)
                    ->orWhereIn('job_orders.id', DB::table('job_order_staff')->where('user_id', $myUserId)->select('job_order_id'));
            });
        }

        // The Archived page: archived orders newest-archived first, each flagged with whether it has any
        // payment or refund record (those can never be deleted for good, only restored).
        if ($request->boolean('trashed')) {
            $query->onlyTrashed()->withExists(['payments as has_payment_rows', 'refunds as has_refund_rows'])->reorder('deleted_at', 'desc');
        }

        // The Jobs list page's own search box used to run entirely
        // client-side against the same per_page=200-capped fetch — a store
        // with more than 200 total historical jobs could search for a real
        // order number or customer name that exists beyond that window and
        // get "no results" even though it's genuinely there. Same
        // LOWER()+LIKE pattern as CatalogController::index's search — plain
        // LIKE isn't case-insensitive on Postgres the way it is on MySQL by
        // default, and this project has a Postgres migration planned.
        if ($request->filled('search')) {
            $search = strtolower((string) $request->string('search'));
            $query->where(function ($q) use ($search) {
                $q->whereRaw('LOWER(order_number) LIKE ?', ['%'.$search.'%'])
                    ->orWhereHas('customer', function ($cq) use ($search) {
                        $cq->whereRaw('LOWER(name) LIKE ?', ['%'.$search.'%']);
                    });
            });
        }

        // Used by the Payments page's "Job Balances" tab, which needs every
        // job still owing money regardless of production status. It used to
        // fetch the store's entire job history (per_page=500, paid jobs
        // included) just to filter down client-side — the same
        // undercounting risk as the other capped-array bugs fixed this
        // session, and wasteful besides. Filtering server-side means the
        // response only ever contains genuinely-relevant rows, which stay
        // naturally small for any store actually chasing its payments.
        if ($request->boolean('unpaid_only')) {
            // A cancelled or declined (rejected) order isn't money owed.
            $query->where('payment_status', '!=', 'paid')->whereNotIn('status', ['cancelled', 'rejected']);
        }
        // Job Balances → "Paid": orders already settled in full (shown newest first, a capped list).
        if ($request->boolean('paid_only')) {
            $query->where('payment_status', 'paid')->whereNotIn('status', ['cancelled', 'rejected']);
        }

        // The Jobs list page's own tab badges ("All Orders 12", "Walk-in 8",
        // "Online 4") used to be re-derived client-side from this same list
        // fetched at per_page=200 — a store with more than 200 total
        // historical job orders (old completed/cancelled ones included,
        // nothing prunes them) would see those badges silently undercount.
        // Same fix as the Home dashboard's alert widgets: real, unbounded
        // counts, cloned off the already-filtered query before pagination
        // consumes it, so branch/status/customer/staff filters still apply
        // consistently to both the list and these counts.
        $walkInCount = (clone $query)->where('intake_channel', 'walk_in')->count();
        $onlineCount = (clone $query)->where('intake_channel', 'online')->count();
        // Same fix, same reasoning, for the "X job orders awaiting feasibility
        // review" banner (pending status).
        $pendingCount = (clone $query)->where('status', 'pending')->count();

        // assignees_count: the Confirmed column's "Tailor" check, without loading every assignee.
        $query->withCount('assignees');
        // The Ready card's "0 of 20 handed over".
        $query->withSum('handovers as handed_over_count', 'quantity');
        // The Done card's "Handed over Oct 22".
        $query->withMax('handovers as last_handover_at', 'handed_over_at');
        $page = $request->boolean('trashed') ? $query->paginate($request->input('per_page', 15)) : $query->latest()->paginate($request->input('per_page', 15));
        if ($request->boolean('trashed')) {
            $page->getCollection()->each(function (JobOrder $j) {
                $j->setAttribute('has_payments', (bool) ($j->has_payment_rows || $j->has_refund_rows));
                $j->offsetUnset('has_payment_rows');
                $j->offsetUnset('has_refund_rows');
            });
        }

        // Plain staff get the list without any amounts (the totals above are owner / branch manager figures on the dashboard, not here).
        $page->getCollection()->each(fn (JobOrder $j) => $j->seenBy($request->user()));

        return response()->json([
            'success' => true,
            'data' => $page,
            'walk_in_count' => $walkInCount,
            'online_count' => $onlineCount,
            'pending_count' => $pendingCount,
        ]);
    }

    /**
     * A job order the shop writes up at the counter or from an appointment. The rules live in
     * App\Support\WalkInOrderIntake.
     */
    public function store(StoreJobOrderRequest $request, Store $store): JsonResponse
    {
        $order = new WalkInOrderIntake($store, $request, $request->validated());
        if ($refusal = $order->check()) {
            return $refusal;
        }

        return response()->json(['success' => true, 'data' => $order->place()], 201);
    }

    public function show(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This job order isn't part of your shop."], 403);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        // Plain staff open only the orders assigned to them (team lead's rule).
        if (! $jobOrder->staffMayWorkOn($request->user())) {
            return response()->json(['success' => false, 'message' => 'You can only open job orders assigned to you.'], 403);
        }

        $jobOrder->load(['customer', 'service', 'assignedStaff', 'assignedTo:id,name,email', 'measurement', 'staffStages', 'payments.recordedBy:id,name', 'catalogItem:id,name,fabric_image_url,service_id,price,pricing_mode,extra_charge', 'catalogItem.images', 'branch:id,name']);
        // The order this one follows up, and the follow-ups made from it (a free fix is flagged for the label).
        $jobOrder->load(['followUpOf:id,order_number', 'followUps:id,order_number,status,follow_up_of_id,custom_order_data']);
        $jobOrder->followUps->each(function (JobOrder $f) {
            $f->setAttribute('free_fix', (bool) ($f->custom_order_data['free_fix'] ?? false));
            $f->makeHidden('custom_order_data');
        });
        // The design's own starting price (its service's price, an extra charge, or a quote) -- the quotation starts from it.
        if ($jobOrder->catalogItem) {
            DesignPricing::attach([$jobOrder->catalogItem]);
        }

        // Repeat-customer context surfaced right on the job so the owner can
        // decide on a manual discount ("this is their 5th order") without
        // having to jump to the Customers page first.
        $jobOrder->customer_job_count = $jobOrder->customer_id
            ? JobOrder::where('store_id', $store->id)->where('customer_id', $jobOrder->customer_id)->count()
            : 0;

        // "Have the shop measure me": has a measurement visit been booked yet?
        $jobOrder->measurement_visit = $jobOrder->measurementVisit();

        // A job order pins measurement_id at creation and nothing ever
        // re-points it — Measurement::update() always closes out the old
        // version and creates a new one (see MeasurementController@update),
        // so a correction made after this job started (e.g. staff re-measures
        // at fitting and fixes a wrong waist) never reaches a job already in
        // production unless someone notices and manually re-links it. Surface
        // that gap here instead of leaving it silent: tell the frontend
        // whether a newer version exists and what its id is.
        if ($jobOrder->measurement) {
            $currentVersion = Measurement::where('store_id', $store->id)
                ->where('customer_id', $jobOrder->measurement->customer_id)
                ->where('profile_name', $jobOrder->measurement->profile_name)
                ->whereNull('superseded_at')
                ->first();
            $jobOrder->measurement->is_stale = $currentVersion && $currentVersion->id !== $jobOrder->measurement->id;
            $jobOrder->measurement->current_version_id = $currentVersion?->id;
        }

        // The group this order belongs to (batches), with amounts only for people allowed to see money.
        $seesMoney = $request->user()->hasRole('store_owner') || $request->user()->hasRole('branch_manager');
        $jobOrder->setAttribute('batch', \App\Support\OrderBatches::summary($jobOrder, $seesMoney));
        $jobOrder->setAttribute('can_split', $seesMoney && \App\Support\OrderBatches::canSplit($jobOrder));
        if ($jobOrder->uses_normalized_items) {
            $itemsQuery = $jobOrder->orderItems()->with('recipient:id,name,cut')->limit(25);
            if (! $seesMoney) {
                $itemsQuery->select(['id', 'job_order_id', 'recipient_id', 'service_id', 'service_pricing_id', 'measurement_id', 'garment_part', 'option_label', 'sold_as', 'garments_per_unit', 'cut', 'sizing_method', 'standard_size', 'standard_size_bottom', 'quantity', 'garment_count', 'measurement_snapshot', 'sleeve_style', 'notes', 'completed_qty', 'sort_order']);
            }
            $jobOrder->setAttribute('items_preview', $itemsQuery->get());
        }
        $jobOrder->seenBy($request->user());

        return response()->json([
            'success' => true,
            'data' => $jobOrder,
        ]);
    }

    public function update(UpdateJobOrderRequest $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => "This job order isn't part of your shop."], 403);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        // Plain staff update only the orders assigned to them (team lead's rule).
        if (! $jobOrder->staffMayWorkOn($request->user())) {
            return response()->json(['success' => false, 'message' => 'You can only update job orders assigned to you.'], 403);
        }

        $validated = $request->validated();
        // A completed order is finished (team lead's rule): its stage can't move again (from the
        // job page or the board). Notes and other fields can still be saved.
        $newStatus = $validated['status'] ?? null;
        if ($jobOrder->status === 'completed' && $newStatus !== null && $newStatus !== 'completed') {
            return response()->json([
                'success' => false,
                'message' => "This order is already completed, so its stage can't be changed.",
            ], 422);
        }

        // Plain staff only work on production: notes, the completion photo and production-stage moves. The raw request is
        // checked, not just the validated fields, so a price or payment value sent along is refused instead of silently dropped.
        if (StaffJobUpdateGuard::appliesTo($request->user()) && StaffJobUpdateGuard::changesMoreThanProduction($jobOrder, $request->all())) {
            return response()->json(['success' => false, 'message' => StaffJobUpdateGuard::MESSAGE], 403);
        }
        // The Orders pages are the team lead's again (2026-11-28): his board and Production tab move a job's stage with
        // this same PUT, so stage moves are accepted here like on his server (the old Next/Back-only rule,
        // OrderReadiness::productionJumpError, would refuse every one of them). Stage attribution and
        // production_started_at are still recorded in JobOrderUpdate.

        return (new JobOrderUpdate($store, $request->user(), $jobOrder, $validated))->apply();
    }

    public function approveOrder(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        if ($jobOrder->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Only a pending order can be approved.',
            ], 422);
        }

        // Same as a walk-in order: a due date is required (unless the order
        // already has one), and staff can be assigned at the same time.
        $validated = $request->validate([
            'due_date' => [$jobOrder->due_date ? 'nullable' : 'required', 'date', 'after_or_equal:today'],
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
            // Take it as a rush order (the customer may have asked for it when ordering).
            'rush' => ['nullable', 'boolean'],
            'rush_fee' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ], [
            'due_date.required' => 'Set a due date before approving this order.',
            'due_date.after_or_equal' => 'The due date can\'t be in the past.',
        ]);

        $changes = ['status' => 'production'];
        if (! empty($validated['due_date'])) {
            $changes['due_date'] = $validated['due_date'];
        }
        if (! empty($validated['assigned_staff_id'])) {
            if (! $store->staff()->where('user_id', $validated['assigned_staff_id'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Pick a staff member from this shop.',
                    'errors' => ['assigned_staff_id' => ['Not a staff member of this shop.']],
                ], 422);
            }
            if ($wrongBranch = $this->staffFromOtherBranch($store, (int) $validated['assigned_staff_id'], $jobOrder->store_branch_id)) {
                return $wrongBranch;
            }
            $changes['assigned_staff_id'] = (int) $validated['assigned_staff_id'];
            $changes['assigned_to'] = (int) $validated['assigned_staff_id'];
        }

        // Rush: the fee goes on top of what is left to pay (total and balance both grow by
        // it); what the customer already paid and the deposit they met stay as they were.
        $rushFee = null;
        if ($request->boolean('rush') && ! $jobOrder->is_rush) {
            if ($request->filled('rush_fee')) {
                $rushFee = round((float) $validated['rush_fee'], 2);
            } else {
                // Same default as a walk-in rush order: 30%, or 15% for a repeat customer (3+ orders).
                $priorJobCount = JobOrder::where('store_id', $jobOrder->store_id)->where('customer_id', $jobOrder->customer_id)->count();
                $rushFee = round((float) $jobOrder->total_amount * ($priorJobCount >= 3 ? 0.15 : 0.30), 2);
            }
        }

        DB::transaction(function () use ($jobOrder, $changes, $rushFee, $store, $request) {
            $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();
            if ($rushFee !== null) {
                $changes['is_rush'] = true;
                $changes['rush_fee'] = $rushFee;
                if ($rushFee > 0) {
                    $changes['total_amount'] = round((float) $locked->total_amount + $rushFee, 2);
                    $changes['balance'] = round((float) $locked->balance + $rushFee, 2);
                    if ($locked->payment_status === 'paid') {
                        $changes['payment_status'] = 'partial';
                    }
                    $data = $locked->custom_order_data ?? [];
                    $data['rush_fee_on_balance'] = number_format($rushFee, 2, '.', '');
                    $changes['custom_order_data'] = $data;
                }
            }
            $locked->update($changes);

            if ($rushFee !== null) {
                $store->auditLogs()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'rush_fee_applied',
                    'model_type' => JobOrder::class,
                    'model_id' => $locked->id,
                    'payload' => ['rush_fee' => $rushFee, 'added_to' => 'balance', 'on' => 'approval'],
                    'ip_address' => $request->ip(),
                ]);
            }
        });
        $jobOrder->refresh();

        SafeNotify::send($jobOrder->customer, new JobStatusUpdatedNotification($jobOrder, 'approved', $request->user()));

        ShopActivityNotifier::send($request->user(), $store, [
            'type' => 'job_approved',
            'title' => 'Job Order Approved',
            'message' => "{$jobOrder->order_number} ({$jobOrder->customer?->name}) approved and in production.",
            'url' => '/dashboard/jobs/'.$jobOrder->id,
            'extra' => ['job_order_id' => $jobOrder->id, 'order_number' => $jobOrder->order_number],
        ], $jobOrder);

        return response()->json([
            'success' => true,
            'message' => 'Job order approved and moved to production.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff']),
        ]);
    }

    /**
     * A job can only be given to staff of its own branch, or to staff with no
     * branch (they work across all branches). Someone assigned to another
     * branch (e.g. that branch's manager) is refused. Returns the 422 to send,
     * or null when the assignment is fine.
     */
    private function staffFromOtherBranch(Store $store, $staffUserId, $jobBranchId): ?JsonResponse
    {
        if (! $staffUserId || ! $jobBranchId) {
            return null;
        }
        $profile = $store->staff()->where('user_id', $staffUserId)->with('branch:id,name')->first();
        if ($profile && $profile->store_branch_id && (int) $profile->store_branch_id !== (int) $jobBranchId) {
            return response()->json([
                'success' => false,
                'message' => 'That staff member works at '.($profile->branch?->name ?? 'another branch').'. Pick someone from this order\'s branch.',
                'errors' => ['assigned_staff_id' => ['Staff from another branch can\'t take this order.']],
            ], 422);
        }

        return null;
    }

    /**
     * Declines a job order before any production has started — a business
     * decision (feasibility, capacity, fabric availability), not a
     * production task, so plain staff can't do this any more than they can
     * touch payments. Only reachable from 'pending': once real work has
     * started, cancel the job instead (see UpdateJobOrderRequest's
     * cancellation_reason flow).
     */
    public function rejectOrder(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        if ($jobOrder->status !== 'pending') {
            return response()->json([
                'success' => false,
                'message' => 'Only a pending order can be rejected — cancel it instead.',
            ], 422);
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:2000',
        ]);

        $jobOrder->update([
            'status' => 'rejected',
            'rejection_reason' => $validated['reason'],
        ]);

        SafeNotify::send($jobOrder->customer, new JobStatusUpdatedNotification($jobOrder, 'rejected', $request->user()));

        return response()->json([
            'success' => true,
            'message' => 'Job order rejected.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff'])->seenBy($request->user()),
        ]);
    }

    /**
     * Appends a staff-uploaded photo showing real production progress at
     * whatever stage the job is currently in — the "no proof of progress"
     * pain point real store owners named in interview research, distinct from
     * completion_photo_url (one photo, only at the very end) and
     * reference_images (the customer's own inspiration photos attached at
     * intake, not staff-uploaded evidence). Appends, never overwrites — a
     * job accumulates one photo per stage over its lifetime, same "add a
     * ledger entry" shape as payments rather than replacing a single field.
     */
    /**
     * Owner-composed free-form email to the job's customer — separate from
     * the automatic status-change notifications, which fire on their own.
     * The frontend renders its own preview before calling this; there's no
     * separate preview endpoint since nothing here needs server data the
     * owner doesn't already have in front of them.
     */
    public function notifyCustomer(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:5000'],
        ]);

        $customer = $jobOrder->customer;
        if (! $customer || ! $customer->hasMailableEmail()) {
            return response()->json([
                'success' => false,
                'message' => 'This customer has no real email on file to send to.',
            ], 422);
        }

        $customer->notify(new CustomMessageNotification($jobOrder, $validated['subject'], $validated['message']));

        return response()->json([
            'success' => true,
            'message' => 'Message sent to '.$customer->notificationEmail().'.',
        ]);
    }

    public function addProgressPhoto(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        if ($jobOrder->status === 'completed') {
            return response()->json(['success' => false, 'message' => 'This order is already completed, so progress photos are closed.'], 422);
        }

        $validated = $request->validate([
            'url' => 'required|string|max:2048',
        ]);

        $photos = $jobOrder->progress_photos ?? [];
        $photos[] = [
            'url' => $validated['url'],
            'stage' => $jobOrder->status,
            'uploaded_at' => now()->toIso8601String(),
        ];
        $jobOrder->forceFill(['progress_photos' => $photos])->save();

        return response()->json([
            'success' => true,
            'message' => 'Progress photo added.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff'])->seenBy($request->user()),
        ]);
    }

    public function deleteProgressPhoto(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'url' => 'required|string',
        ]);

        $photos = collect($jobOrder->progress_photos ?? [])
            ->filter(fn ($p) => ($p['url'] ?? '') !== $validated['url'])
            ->values()
            ->all();

        $jobOrder->forceFill(['progress_photos' => $photos])->save();

        return response()->json([
            'success' => true,
            'message' => 'Progress photo removed.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff'])->seenBy($request->user()),
        ]);
    }

    /**
     * Flips completed on/off for one member of a bulk/team order's roster
     * (custom_order_data.team_roster). A 10-jersey job otherwise has a
     * single status for the whole batch — this is the only place per-piece
     * progress ("7 of 10 done") is tracked, separate from the job's overall
     * production stage.
     */
    public function toggleRosterItem(Request $request, Store $store, JobOrder $jobOrder, int $index): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $data = $jobOrder->custom_order_data ?? [];
        // 'roster' is an older key some existing orders still use alongside
        // the current 'team_roster' — same fallback the frontend already
        // reads with (see teamRoster in the Job Detail page).
        $rosterKey = array_key_exists('team_roster', $data) ? 'team_roster' : 'roster';
        $roster = $data[$rosterKey] ?? null;

        if (! is_array($roster) || ! array_key_exists($index, $roster)) {
            return response()->json(['success' => false, 'message' => 'Roster item not found.'], 404);
        }

        $roster[$index]['completed'] = ! ($roster[$index]['completed'] ?? false);
        $data[$rosterKey] = $roster;
        $jobOrder->forceFill(['custom_order_data' => $data])->save();

        return response()->json([
            'success' => true,
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff'])->seenBy($request->user()),
        ]);
    }

    public function destroy(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        // Only a closed-by-cancel order can be archived: an ongoing one is cancelled first (with the customer's
        // agreement), and a completed one stays in Done.
        if ($jobOrder->status === 'completed') {
            return response()->json(['success' => false, 'message' => "A completed order stays in Done and can't be archived."], 422);
        }
        if (! in_array($jobOrder->status, ['cancelled', 'rejected'], true)) {
            return response()->json(['success' => false, 'message' => "An ongoing order can't be archived. Cancel it first, with the customer's agreement."], 422);
        }

        // Once money has changed hands, deleting the record would silently erase
        // the payment trail. Cancel it instead so the ledger stays intact.
        if ($jobOrder->payments()->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'This job order has recorded payments and cannot be archived. Cancel it instead to keep the payment history intact.',
            ], 400);
        }

        // Archive = soft delete. Logged before delete(): the record survives, but the Audit Log
        // needs who archived a job order and when, the same accountability gap
        // discount_applied/payment_rejected/etc. already closed elsewhere.
        $store->auditLogs()->create([
            'user_id' => $request->user()->id,
            'action' => 'job_order_archived',
            'model_type' => JobOrder::class,
            'model_id' => $jobOrder->id,
            'payload' => [
                'order_number' => $jobOrder->order_number,
                'status' => $jobOrder->status,
            ],
            'ip_address' => $request->ip(),
        ]);

        // The consultation it was made from goes back to "ready for a job order"; the fittings it made are cancelled.
        Appointment::where('job_order_id', $jobOrder->id)->where('kind', '!=', 'production')->update(['job_order_id' => null, 'outcome' => null]);
        $jobOrder->fittings()->whereIn('status', ['pending', 'confirmed', 'in_progress'])->get()->each(fn (Appointment $a) => $a->update(['status' => 'cancelled']));

        $jobOrder->delete();

        return response()->json([
            'success' => true,
            'message' => 'Order archived.',
        ]);
    }

    public function restore(Request $request, Store $store, int $jobOrderId): JsonResponse
    {
        $jobOrder = JobOrder::onlyTrashed()->where('id', $jobOrderId)->first();

        if (! $jobOrder || $jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Archived order not found.'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $jobOrder->restore();

        // The consultation it was made from points at it again (if nothing else took that consultation meanwhile).
        if ($jobOrder->appointment_id) {
            Appointment::whereKey($jobOrder->appointment_id)->whereNull('job_order_id')->update(['job_order_id' => $jobOrder->id, 'outcome' => 'converted_to_job']);
        }

        $store->auditLogs()->create([
            'user_id' => $request->user()->id,
            'action' => 'job_order_restored',
            'model_type' => JobOrder::class,
            'model_id' => $jobOrder->id,
            'payload' => [
                'order_number' => $jobOrder->order_number,
                'status' => $jobOrder->status,
            ],
            'ip_address' => $request->ip(),
        ]);

        return response()->json([
            'success' => true,
            'data' => $jobOrder->load(['customer:id,name,suki_tag', 'service', 'assignedStaff:id,name']),
        ]);
    }

    /** Delete an ARCHIVED order for good. Refused while it has payment or refund records. */
    public function destroyPermanently(Request $request, Store $store, int $jobOrderId): JsonResponse
    {
        $jobOrder = JobOrder::onlyTrashed()->where('id', $jobOrderId)->first();

        if (! $jobOrder || $jobOrder->store_id !== $store->id) {
            return response()->json(['success' => false, 'message' => 'Archived order not found.'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        if (JobOrderPurger::hasPaymentRecords($jobOrder)) {
            return response()->json(['success' => false, 'message' => 'This order has payment records, so it stays in the archive.'], 422);
        }

        DB::transaction(function () use ($request, $store, $jobOrder) {
            // Written first: once the row is gone this is the only trace of it.
            $store->auditLogs()->create([
                'user_id' => $request->user()->id,
                'action' => 'job_order_deleted_permanently',
                'model_type' => JobOrder::class,
                'model_id' => $jobOrder->id,
                'payload' => [
                    'order_number' => $jobOrder->order_number,
                    'customer' => $jobOrder->customer?->name,
                    'total' => $jobOrder->total_amount,
                ],
                'ip_address' => $request->ip(),
            ]);

            JobOrderPurger::purge($jobOrder);
        });

        return response()->json(['success' => true, 'message' => 'Order deleted permanently.']);
    }
}
