<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\User;
use App\Notifications\AppointmentStatusNotification;
use App\Notifications\JobStatusUpdatedNotification;
use App\Notifications\OrderReadyNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

/**
 * One edit of a job order by the shop, after access and the request were checked. Used by
 * JobOrderController::update (PUT /stores/{store}/jobs/{job}: the job page and the board) and by
 * OrderProductionController (Next / Back / Hold / Resume), so every way of moving an order has the same gates and
 * side effects.
 *
 * apply() works in this order and stops at the first problem:
 *   1. checkMove()        a stage change: who may do it, the ordering-flow checklist, deposit, fitting, balance
 *   2. checkMeasurement() a production order's measurement snapshot is locked; profiles must be this customer's
 *   3. checkPieces()      pieces change only while the order is a request
 *   4. mergeOrderData()   custom_order_data edits, including a group order's team list
 *   5. save()             the update, the order's lines and the measurement profile
 *   6. afterMove()        stamps, who worked each stage, fittings, hold clock, pickup, notifications
 */
final class JobOrderUpdate
{
    private ?string $oldStatus;

    private ?string $newStatus;

    /** The order runs the ordering flow (OrderReadiness::gated); repairs and older orders don't. */
    private bool $flow;

    /** The stage that invites the customer to a fitting: Ready for Pickup on the flow, else Ready for Fitting. */
    private string $fittingTrigger;

    /** Production started with this edit (the customer is told once, then not about each task). */
    private bool $startedNow = false;

    /** The order's lines rebuilt from an edited team list (mergeOrderData), saved after the update. */
    private ?array $relineFromRoster = null;

    public function __construct(
        private readonly Store $store,
        private readonly User $actor,
        private readonly JobOrder $job,
        private array $validated,
    ) {
        $this->oldStatus = $job->status;
        $this->newStatus = $validated['status'] ?? null;
        $this->flow = OrderReadiness::gated($job);
        $this->fittingTrigger = $this->flow ? 'ready_for_pickup' : 'ready_for_fitting';
    }

    public function apply(): JsonResponse
    {
        $refusal = $this->checkMove()
            ?? $this->checkMeasurement()
            ?? $this->checkPieces()
            ?? $this->mergeOrderData();
        if ($refusal) {
            return $refusal;
        }

        $this->save();
        $this->afterMove();

        return response()->json([
            'success' => true,
            'data' => $this->job->seenBy($this->actor),
        ]);
    }

    // ---------------------------------------------------------------- 1. Moving to another stage

    /**
     * A stage change. Cancelling has its own endpoint (reason + how the customer agreed), and so has rejecting. On the
     * ordering flow only the owner or a branch manager confirms (authorizes production) or cancels. The same rules
     * the board and the job page show are enforced here, since both reach this endpoint.
     */
    private function checkMove(): ?JsonResponse
    {
        $job = $this->job;
        $new = $this->newStatus;
        if ($new === 'cancelled' && $this->oldStatus !== 'cancelled') {
            return $this->refuse('Use Cancel this order.');
        }
        // An online garment-work request is not worked on until the shop has checked the garment it received
        // (and, when it differs, the customer accepted the new price). See GarmentCheck.
        if ($new !== $this->oldStatus && ($stop = GarmentCheck::blocker($job, $new))) {
            return $this->refuse($stop);
        }

        $this->fillRushFee();

        $isMoneyRole = $this->actor->hasRole('store_owner') || $this->actor->hasRole('branch_manager');
        if ($this->flow && $this->moving() && in_array($new, ['confirmed', 'cancelled'], true) && ! $isMoneyRole) {
            return $this->refuse('Only the owner or a branch manager can confirm or cancel an order.', 403);
        }

        if (! $this->moving()) {
            return null;
        }

        // Ordering flow: confirming needs a final, customer-approved quotation and a verified deposit; starting work
        // needs materials, measurements and a tailor. Same rules as the dashboard checklist (OrderReadiness).
        if ($gate = OrderReadiness::transitionError($job, $this->oldStatus, $new)) {
            if (isset($gate['message'])) {
                $gate['message'] = JobOrder::withoutAmounts($gate['message'], $this->actor);
            }

            return response()->json(['success' => false] + $gate, 422);
        }

        return $this->checkDeposit()
            ?? $this->checkFitting()
            ?? $this->checkBalance()
            ?? $this->checkNotReject()
            ?? $this->checkFittingLimit();
    }

    /**
     * Rejecting has its own endpoint (JobOrderController::rejectOrder): owner or branch manager only, pending orders
     * only, with a reason. Refusing it here closes a way around all three.
     */
    private function checkNotReject(): ?JsonResponse
    {
        return $this->newStatus === 'rejected' ? $this->refuse('Use the dedicated reject endpoint to decline a pending order.') : null;
    }

    /**
     * "No DP, No Layout, No Cut": the job's own payment rule (none / full / deposit / custom percent, snapshotted when
     * it was made) must be collected before production starts. 'pending' and 'design' are excluded (no material is
     * committed yet); repairs skip it unless the shop opted in (requiresDownpaymentFor). A discount lowers the balance,
     * not the total, so paid so far is total - balance - discount.
     */
    private function checkDeposit(): ?JsonResponse
    {
        $job = $this->job;
        $totalAmount = (float) $job->total_amount;
        $discount = (float) $job->discount_amount;
        $paidSoFar = $totalAmount - (float) $job->balance - $discount;
        $amountDue = $totalAmount - $discount;
        $fraction = $job->requiredDepositFraction();
        // The deposit was verified when the order was confirmed; a later approved change raises the total, but
        // that must not lock an order that is already in production out of its next stage.
        $depositAlreadyCleared = $this->flow && $job->production_started_at !== null;
        // A rush fee added on approval sits on the balance, not the deposit (depositBase()).
        $depositBase = $job->depositBase();
        if (! $depositAlreadyCleared && $job->requiresDownpaymentFor($this->newStatus) && $amountDue > 0 && $paidSoFar + 0.005 < ($depositBase * $fraction)) {
            $label = $fraction >= 1 ? 'The full payment' : 'A '.(int) round($fraction * 100).'% downpayment';

            return $this->refuse($label.' must be collected before production can start on this job.');
        }

        return null;
    }

    /**
     * Final fitting, per the job's snapshotted requirement: 'none' never enters the fitting stage; 'required' can't be
     * handed over before a fitting is done (on the ordering flow the checklist handles this).
     */
    private function checkFitting(): ?JsonResponse
    {
        $job = $this->job;
        if ($this->newStatus === 'ready_for_fitting' && $job->fitting_requirement === 'none') {
            return $this->refuse('This order does not need a final fitting. Move it to Quality Check / Ironing or Ready for Pickup instead.');
        }
        if (
            ! $this->flow
            && in_array($this->newStatus, ['ready_for_pickup', 'completed'], true)
            && $job->fitting_requirement === 'required'
            && ! $job->fittings()->where('appointment_type', 'fitting')->where('status', 'completed')->exists()
        ) {
            return $this->refuse('A final fitting is required for this order. Complete the fitting appointment before handing it over.');
        }

        return null;
    }

    /**
     * Completing needs the balance paid, unless the order was released with an authorized, acknowledged balance
     * (W-F01 / WD-16). The completion photo is optional on purpose (the owner asked for that).
     */
    private function checkBalance(): ?JsonResponse
    {
        $job = $this->job;
        if ($this->newStatus === 'completed' && (float) $job->balance > 0 && (! $job->released_with_balance_at || ! $job->balance_acknowledged_at)) {
            return $this->refuse('The remaining balance must be paid before this job can be marked completed.');
        }

        return null;
    }

    /**
     * The shop's fitting limit with the 'block' policy, checked before saving so a blocked move never half applies.
     * The 'fee' policy (default) is handled when the fitting appointment is made (bookFitting).
     */
    private function checkFittingLimit(): ?JsonResponse
    {
        $store = $this->store;
        $trigger = $this->fittingTrigger;
        if ($this->newStatus === $trigger && $this->oldStatus !== $trigger && $store->fitting_limit_policy === 'block' && (! $this->flow || OrderReadiness::fittingNeeded($this->job))) {
            $priorFittingCount = $this->job->fittings()->where('appointment_type', 'fitting')->count();
            if ($store->fitting_limit && $priorFittingCount >= $store->fitting_limit) {
                return $this->refuse("This job has already used its {$store->fitting_limit} included fitting session(s), and this shop does not allow additional fittings beyond the limit. Move it to Quality Check/Ironing or Ready for Pickup instead, or contact the customer directly.");
            }
        }

        return null;
    }

    /**
     * Turning rush on without a fee fills in the shop's usual one (with the repeat-customer discount), as when the
     * order is made. Never overrides a fee sent along, and never touches an order that was already rush.
     */
    private function fillRushFee(): void
    {
        $job = $this->job;
        if (
            ! empty($this->validated['is_rush']) && ! $job->is_rush
            && ! isset($this->validated['rush_fee']) && (float) $job->total_amount > 0
        ) {
            $this->validated['rush_fee'] = RushFee::amount($this->store, $job->customer_id, (float) $job->total_amount, (int) $job->quantity, $job->service);
        }
    }

    // ---------------------------------------------------------------- 2–4. Other fields

    /**
     * Once production has started, the measurement snapshot it was cut by is locked: re-pointing measurement_id to
     * another version is refused (checked against the status before this edit, so moving into production in the same
     * call can't sneak a swap through). Attaching the first measurements swaps nothing, so it's allowed at any stage.
     * The form request only checks the profile is this shop's; it must also be this order's customer's.
     */
    private function checkMeasurement(): ?JsonResponse
    {
        $job = $this->job;
        $v = $this->validated;
        if (
            array_key_exists('measurement_id', $v)
            && $job->measurement_id !== null
            && (int) ($v['measurement_id'] ?? 0) !== (int) $job->measurement_id
            && in_array($this->oldStatus, JobOrder::STAGES_REQUIRING_DOWNPAYMENT, true)
        ) {
            return $this->refuse('This job has already started production — its measurement snapshot is locked and can no longer be switched to a different version.');
        }

        if (
            ! empty($v['measurement_id'])
            && $job->customer_id
            && ! Measurement::where('id', $v['measurement_id'])->where('customer_id', $job->customer_id)->exists()
        ) {
            return $this->refuse("Those measurements belong to a different customer. Pick one of this customer's profiles.");
        }

        return null;
    }

    /** Pieces can be corrected while the order is a request (the quotation window does this); after that the price rests on them. */
    private function checkPieces(): ?JsonResponse
    {
        if (array_key_exists('quantity', $this->validated) && (int) $this->validated['quantity'] !== (int) $this->job->quantity && $this->oldStatus !== 'pending') {
            return $this->refuse('Pieces can only change before the order is confirmed.');
        }

        return null;
    }

    /**
     * custom_order_data is merged into what the order has. What it was made from (option, coverage, unit) can't be
     * edited. A group order's team list: the people count follows the list; the number of people or pieces changes
     * only while it is a request; a wearer may only be linked to this customer's profiles; an order whose people are in
     * its lines gets them rebuilt from the edited list (2026-12-02), checked the same way as when it was made.
     */
    private function mergeOrderData(): ?JsonResponse
    {
        if (! array_key_exists('custom_order_data', $this->validated)) {
            return null;
        }
        $job = $this->job;
        $store = $this->store;

        $existingData = $job->custom_order_data ?? [];
        $incoming = $this->validated['custom_order_data'] ?? [];
        foreach (['option', 'option_covers', 'option_sold_as'] as $key) {
            unset($incoming[$key]);
        }
        $this->validated['custom_order_data'] = array_merge($existingData, $incoming);

        $newRoster = $this->validated['custom_order_data']['team_roster'] ?? null;
        $oldRoster = $existingData['team_roster'] ?? null;
        if ((int) ($existingData['people_count'] ?? 0) > 0 && is_array($newRoster) && count($newRoster) > 0) {
            $changed = count($newRoster) !== count((array) $oldRoster)
                || JobOrder::rosterPieces($newRoster) !== JobOrder::rosterPieces(is_array($oldRoster) ? $oldRoster : []);
            if ($changed && $this->oldStatus !== 'pending') {
                return $this->refuse('People and pieces on the team list can only change before the order is confirmed.');
            }
            $this->validated['custom_order_data']['people_count'] = count($newRoster);
        }

        $linked = collect($newRoster ?? [])->pluck('measurement_id')->filter()->map(fn ($id) => (int) $id)->unique();
        if ($linked->isNotEmpty() && Measurement::where('store_id', $store->id)->where('customer_id', $job->customer_id)->whereIn('id', $linked)->count() !== $linked->count()) {
            return $this->refuse('A person on the team list is linked to measurements that do not belong to this customer.');
        }

        if (is_array($newRoster) && $newRoster !== [] && $job->uses_normalized_items && $job->service) {
            $lineOption = ServicePricing::find($job->orderItems()->whereNotNull('service_pricing_id')->value('service_pricing_id'));
            $this->relineFromRoster = JobOrderRosterService::prepare($job->service, $store, $job->customer_id, [
                'team_roster' => $newRoster,
                'roster_unit' => $this->validated['custom_order_data']['roster_unit'] ?? ($store->default_measurement_unit ?: 'in'),
            ], $lineOption, 'store_owner', false, false);
            if ($this->relineFromRoster['error_message'] !== null) {
                return response()->json(['success' => false, 'message' => $this->relineFromRoster['error_message'], 'errors' => $this->relineFromRoster['errors']], 422);
            }
        }

        return null;
    }

    // ---------------------------------------------------------------- 5. Saving

    /**
     * The update, then the order's lines and measurement profile. The profile is re-synced when the measurements or
     * the linked profile can have changed (a new version, never overwritten); a one-person order's line follows its
     * edited size, measurements or pieces.
     */
    private function save(): void
    {
        $job = $this->job;
        $v = $this->validated;
        $job->update($v);

        if (! empty($this->relineFromRoster) && $this->relineFromRoster['items'] !== []) {
            JobOrderRosterService::persist($job, $this->store, $job->service, $this->relineFromRoster, true);
            $job->refresh();
        }

        if (array_key_exists('custom_order_data', $v) || array_key_exists('measurement_id', $v)) {
            JobMeasurementSync::syncForJob($this->store, $job);
        }
        if (JobOrderRosterService::isItemizedSingle($job)
            && (array_key_exists('custom_order_data', $v) || array_key_exists('measurement_id', $v) || array_key_exists('quantity', $v))) {
            JobOrderRosterService::itemizeSingleOrder($job, $this->store);
            $job->refresh();
        }
    }

    // ---------------------------------------------------------------- 6. After a move

    /** Everything a stage change sets off, in this order. All stamps are the server's, never the client's. */
    private function afterMove(): void
    {
        $this->stampMilestones();
        $this->recordStageWorker();
        $this->cancelOpenFittings();
        $this->countAdjustment();
        $this->closeStaffStages();
        $this->runHoldClock();
        $this->markReadyForPickup();
        $this->bookFitting();
        $this->notifyMove();
    }

    /** Ordering-flow milestones from the transition itself: confirmed, production started, the QC / fitting round. */
    private function stampMilestones(): void
    {
        $job = $this->job;
        if (! $this->moving() || ! $job->uses_confirmation_flow) {
            return;
        }
        if ($job->status === 'confirmed' && ! $job->confirmed_at) {
            $job->forceFill([
                'confirmed_at' => now(), 'production_authorized_at' => now(), 'production_authorized_by' => $this->actor->id,
            ])->save();
            OrderReadiness::syncAwaitingMaterials($job->fresh());
            $job->refresh();
        }
        if (JobOrder::startsProduction($job->status) && ! $job->production_started_at) {
            $job->forceFill(['production_started_at' => now()])->save();
            $this->startedNow = true;
        }
        // A quality check and a fitting result belong to one round: going back to production, to quality
        // check or to correction starts the next round, so each has to be passed again.
        if (in_array($job->status, [...JobOrder::PRODUCTION_TASKS, 'qc_ironing', 'final_adjustments'], true)) {
            $job->forceFill(['qc_passed_at' => null, 'qc_passed_by' => null, 'fitting_passed_at' => null])->save();
        }
        if ($this->oldStatus === 'ready_for_fitting' && $job->status === 'balance_handover') {
            $job->forceFill(['fitting_passed_at' => now()])->save();
        }
    }

    /**
     * Who worked each stage, for the staff productivity report (job_order_staff, one row per stage): whoever moves the
     * order into a staff stage is recorded on it, and moving it out closes that stage. Re-entering a finished stage
     * (a rework round) opens it again. mass_cutting counts as pattern_making. The mover becomes assigned_staff_id.
     */
    private function recordStageWorker(): void
    {
        if (! $this->moving()) {
            return;
        }
        $jobId = $this->job->id;
        $stageFor = fn (?string $status) => $status === 'mass_cutting' ? 'pattern_making' : $status;
        $oldStage = $stageFor($this->oldStatus);
        $newStage = $stageFor($this->newStatus);
        $actorId = $this->actor->id;

        if ($oldStage && in_array($oldStage, JobOrder::STAFF_STAGES, true)) {
            DB::table('job_order_staff')
                ->where('job_order_id', $jobId)
                ->where('stage', $oldStage)
                ->whereNull('completed_at')
                ->update(['completed_at' => now()]);
        }

        if ($newStage && in_array($newStage, JobOrder::STAFF_STAGES, true)) {
            $existingId = DB::table('job_order_staff')
                ->where('job_order_id', $jobId)
                ->where('stage', $newStage)
                ->value('id');

            if ($existingId) {
                DB::table('job_order_staff')->where('id', $existingId)->update(['user_id' => $actorId, 'completed_at' => null]);
            } else {
                DB::table('job_order_staff')->insert([
                    'job_order_id' => $jobId,
                    'user_id' => $actorId,
                    'stage' => $newStage,
                    'assigned_at' => now(),
                    'completed_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        $this->job->update(['assigned_staff_id' => $actorId]);
    }

    /** A cancelled order's open fitting appointments are cancelled too, so no one keeps a dead slot on the calendar. */
    private function cancelOpenFittings(): void
    {
        if (! $this->entered('cancelled')) {
            return;
        }
        $actor = $this->actor;
        $this->job->fittings()
            ->whereIn('status', ['pending', 'confirmed', 'in_progress'])
            ->get()
            ->each(function (Appointment $appointment) use ($actor) {
                $appointment->update(['status' => 'cancelled']);
                $appointment->customer?->notify(new AppointmentStatusNotification($appointment, 'cancelled', null, $actor));
            });
    }

    /**
     * How many times the order entered Final Adjustments, and when the first was: the facts the owner needs to judge
     * the shop's own "free adjustment within N days" rule (not enforced here; it varies by shop).
     */
    private function countAdjustment(): void
    {
        if (! $this->entered('final_adjustments')) {
            return;
        }
        $this->job->increment('adjustment_count');
        if (! $this->job->first_adjustment_at) {
            $this->job->forceFill(['first_adjustment_at' => now()])->save();
        }
    }

    /** Completing the order closes every open staff stage, so "jobs completed" counts it. */
    private function closeStaffStages(): void
    {
        if (! $this->entered('completed')) {
            return;
        }
        DB::table('job_order_staff')
            ->where('job_order_id', $this->job->id)
            ->whereNull('completed_at')
            ->update(['completed_at' => now()]);
    }

    /** On hold: a fresh clock each time it is held (held_at), cleared when it leaves. Holds are not "late". */
    private function runHoldClock(): void
    {
        $job = $this->job;
        if ($this->entered('on_hold')) {
            $job->forceFill(['held_at' => now()])->save();
        } elseif ($this->oldStatus === 'on_hold' && $job->status !== 'on_hold' && $job->held_at) {
            $job->forceFill(['held_at' => null])->save();
        }
    }

    /**
     * Ready for Pickup starts the "unclaimed pickup" clock (ready_for_pickup_at, read by Reports and the daily
     * reminder) and tells the customer and the shop.
     */
    private function markReadyForPickup(): void
    {
        $job = $this->job;
        if (! $this->entered('ready_for_pickup')) {
            return;
        }
        $job->forceFill(['ready_for_pickup_at' => now()])->save();
        SafeNotify::send($job->customer, new OrderReadyNotification($job, $this->actor));
        ShopActivityNotifier::send($this->actor, $this->store, [
            'type' => 'job_ready_for_pickup',
            'title' => 'Job Order Ready for Pickup',
            'message' => "{$job->order_number} ({$job->customer?->name}) is ready for pickup.",
            'url' => '/dashboard/jobs/'.$job->id,
            'extra' => ['job_order_id' => $job->id, 'order_number' => $job->order_number],
        ], $job);
    }

    /**
     * Reaching the fitting stage books a placeholder Fitting appointment for the customer (the shop then sets the real
     * time with them). The order row is locked while checking, so two moves at once can't book two fittings.
     */
    private function bookFitting(): void
    {
        $trigger = $this->fittingTrigger;
        if ($this->job->status !== $trigger || $this->oldStatus === $trigger || ($this->flow && ! OrderReadiness::fittingNeeded($this->job))) {
            return;
        }
        $store = $this->store;
        $job = $this->job;
        DB::transaction(function () use ($store, $job) {
            JobOrder::where('id', $job->id)->lockForUpdate()->firstOrFail();

            $job->createFittingPlaceholder($store);
        });
    }

    /**
     * Every other stage the order enters is told to the customer (by email / SMS) and to the shop. Ready for Pickup has
     * its own notice above. On the ordering flow the customer hears when work starts and when the order is ready, not
     * about each internal task, the quality check, the fitting itself or the handover. A failed email never turns a
     * saved stage change into an error (SafeNotify).
     */
    private function notifyMove(): void
    {
        $job = $this->job;
        $otherNotifiableStatuses = array_diff(JobOrder::STATUSES, ['pending', 'ready_for_pickup']);
        if (! in_array($job->status, $otherNotifiableStatuses, true) || $job->status === $this->oldStatus) {
            return;
        }
        $customerQuiet = $this->flow ? ['qc_ironing', 'ready_for_fitting', 'balance_handover', ...($this->startedNow ? [] : JobOrder::PRODUCTION_TASKS)] : [];
        if (! in_array($job->status, $customerQuiet, true)) {
            SafeNotify::send($job->customer, new JobStatusUpdatedNotification($job, $job->status, $this->actor));
        }
        ShopActivityNotifier::send($this->actor, $this->store, [
            'type' => 'job_'.$job->status,
            'title' => 'Job Order Updated',
            'message' => "{$job->order_number} ({$job->customer?->name}) moved to ".str_replace('_', ' ', $job->status).'.',
            'url' => '/dashboard/jobs/'.$job->id,
            'extra' => ['job_order_id' => $job->id, 'order_number' => $job->order_number],
        ], $job);
    }

    // ---------------------------------------------------------------- Small helpers

    /** This edit asks for a different stage. */
    private function moving(): bool
    {
        return $this->newStatus && $this->newStatus !== $this->oldStatus;
    }

    /** The saved order is now in $status and wasn't before this edit. */
    private function entered(string $status): bool
    {
        return $this->job->status === $status && $this->oldStatus !== $status;
    }

    private function refuse(string $message, int $status = 422): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $message], $status);
    }
}
