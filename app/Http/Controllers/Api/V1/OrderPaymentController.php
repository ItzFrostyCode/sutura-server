<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ChecksOrderAccess;
use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Models\Payment;
use App\Models\Store;
use App\Notifications\CustomerPaymentConfirmedNotification;
use App\Notifications\CustomerPaymentRejectedNotification;
use App\Notifications\PaymentReceivedNotification;
use App\Notifications\PaymentRejectedNotification;
use App\Support\WalkInOrderIntake;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The money side of a job order, as the shop records it: taking a payment, verifying or rejecting a
 * customer's GCash receipt, correcting a payment, discounts and the deposit waiver.
 *
 * Routes (routes/api.php, under /stores/{store}): POST jobs/{jobOrder}/pay, POST|DELETE jobs/{jobOrder}/discount,
 * POST jobs/{jobOrder}/deposit-waiver, PUT jobs/{jobOrder}/payments/{payment}, POST .../payments/{payment}/verify
 * and /reject, GET job-payments.
 *
 * Moved out of JobOrderController on 2026-12-02 without changing any rule. Paid so far is always
 * total_amount - balance - discount_amount (a discount is never cash collected).
 */
class OrderPaymentController extends Controller
{
    use ChecksOrderAccess;

    public function pay(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'payment_method' => 'sometimes|string|in:'.implode(',', \App\Models\Payment::METHODS),
            // Where it was made and what it is for — both optional (type is worked out when absent).
            'source' => 'sometimes|in:'.implode(',', \App\Models\Payment::SOURCES),
            'type' => 'sometimes|nullable|in:'.implode(',', \App\Models\Payment::TYPES),
            'payment_method_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('payment_methods', 'id')->where('store_id', $store->id)],
            'reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            // A GCash/PayMaya payment is the artifact being verified against —
            // required, not optional, now that it actually gates something
            // (see the pending-verification handling below). Cash needs no
            // proof: the money is physically in hand at the counter.
            'receipt_path' => [\Illuminate\Validation\Rule::requiredIf(fn () => $request->input('payment_method', 'cash') !== 'cash'), 'nullable', 'string', 'max:2048'],
        ]);

        $paymentMethod = $validated['payment_method'] ?? 'cash';
        $paymentAmount = (float) $validated['amount'];

        // A GCash/bank reference number reused across two different orders
        // is exactly what a reused-screenshot scam looks like — the same
        // proof-of-payment submitted twice to get credited twice. Warns
        // rather than blocks: legitimate reference collisions do happen
        // (some banks' reference formats aren't globally unique), so this
        // surfaces the fact for the staff member logging it to judge, the
        // same "surface facts, don't hard-code a rule" approach already
        // used for adjustment_count.
        $duplicateReferenceWarning = null;
        if (! empty($validated['reference'])) {
            $duplicateOrder = JobOrder::where('store_id', $store->id)
                ->whereHas('payments', function ($q) use ($validated) {
                    $q->where('reference', $validated['reference'])->whereNull('rejected_at');
                })
                ->first();
            if ($duplicateOrder) {
                $duplicateReferenceWarning = "This reference number was already used on order {$duplicateOrder->order_number} — double-check this isn't a reused receipt before accepting.";
            }
        }

        $isCash = $paymentMethod === 'cash';
        // Recorded here by the owner or a branch manager (this route is theirs only), the person who would verify it:
        // cash is in the till, and a GCash payment comes with its receipt they are looking at. So it counts at once,
        // with nothing left to verify (2026-12-01; a customer's own "send payment" still waits for the shop's check).
        $applyNow = true;

        try {
            // Lock the row for the duration of the transaction so two payments
            // submitted at nearly the same time (e.g. two staff on the same job)
            // can't both read the same starting balance and overpay/double-count.
            DB::transaction(function () use ($jobOrder, $paymentAmount, $paymentMethod, $applyNow, $validated, $request) {
                $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();

                // GCash/Maya payments still waiting for verification count against
                // what's left (same rule as the customer's own "send payment"),
                // or two waiting payments can add up to more than is owed and the
                // second one could never be verified.
                $pending = (float) $locked->payments()->whereNull('verified_at')->whereNull('rejected_at')->sum('amount');
                $outstanding = round((float) $locked->balance - $pending, 2);
                if ($paymentAmount > $outstanding + 0.005) {
                    $peso = fn (float $v) => '₱'.number_format($v, 2);
                    throw new \RuntimeException($pending > 0
                        ? ($outstanding <= 0
                            ? 'Nothing left to collect: '.$peso($pending).' is still waiting for verification. Verify or reject it first.'
                            : $peso($pending).' is still waiting for verification, so only '.$peso($outstanding).' is left to collect.')
                        : 'That is more than the remaining balance ('.$peso((float) $locked->balance).').');
                }

                // Cash is verified on the spot — the money is already in the
                // till, so it applies to the balance immediately, same as
                // before this change. GCash/PayMaya only ever prove a screenshot
                // was uploaded, not that the money actually landed, so those
                // stay unapplied (balance untouched) until an owner/branch
                // manager calls verifyPayment() below.
                if ($applyNow) {
                    $currentBalance = (float) $locked->balance;
                    $newBalance = round($currentBalance - $paymentAmount, 2);
                    $locked->update([
                        'balance' => $newBalance,
                        'payment_status' => $newBalance <= 0 ? 'paid' : 'partial',
                    ]);
                }

                $locked->payments()->create([
                    'amount' => $paymentAmount,
                    'payment_method' => $paymentMethod,
                    'source' => $validated['source'] ?? 'walk_in',
                    'type' => $validated['type'] ?? \App\Models\Payment::inferType($locked, $paymentAmount),
                    'payment_method_id' => $validated['payment_method_id'] ?? null,
                    'reference' => $validated['reference'] ?? null,
                    'recorded_by' => $request->user()->id,
                    'notes' => $validated['notes'] ?? null,
                    'receipt_path' => $validated['receipt_path'] ?? null,
                    'verified_at' => $applyNow ? now() : null,
                    'verified_by' => $applyNow ? $request->user()->id : null,
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        // Notify store owner of the payment — a GCash/PayMaya one still needs
        // their (or a branch manager's) action to verify it, so the message
        // makes that explicit instead of reading like a done deal.
        $storeOwner = $store->owner;
        if ($storeOwner) {
            $storeOwner->notify(new PaymentReceivedNotification($jobOrder, $paymentAmount, ! $applyNow));
        }
        // The customer's own order changed too: the payment counts at once, so tell them.
        if ($applyNow && $jobOrder->customer) {
            $jobOrder->customer->notify(new CustomerPaymentConfirmedNotification($jobOrder->fresh('store'), (float) $paymentAmount, true));
        }

        return response()->json([
            'success' => true,
            'message' => $isCash ? 'Cash payment saved.' : 'GCash payment saved.',
            'warning' => $duplicateReferenceWarning,
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'payments.verifiedBy:id,name', 'staffStages']),
        ]);
    }

    /**
     * Owner/branch-manager-only confirmation that a GCash/PayMaya payment
     * actually landed (the counterpart to cash, which auto-verifies at
     * creation since the money is already in hand). Only once this fires
     * does the payment apply to the job's balance/payment_status — mirrors
     * pay()'s own locked-transaction math, just deferred.
     */
    public function verifyPayment(Request $request, Store $store, JobOrder $jobOrder, Payment $payment): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id || $payment->job_order_id !== $jobOrder->id) {
            return response()->json(['success' => false, 'message' => 'Payment not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        try {
            DB::transaction(function () use ($jobOrder, $payment, $request) {
                $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

                if ($lockedPayment->rejected_at !== null) {
                    throw new \RuntimeException('This payment was already rejected and can no longer be verified.');
                }
                if ($lockedPayment->verified_at !== null) {
                    throw new \RuntimeException('This payment is already verified.');
                }

                $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();

                // A deposit taken while creating the order was already subtracted
                // from the balance at creation; confirming it must not subtract it again.
                if ($lockedPayment->notes === WalkInOrderIntake::CREATION_DEPOSIT_NOTE) {
                    $lockedPayment->update(['verified_at' => now(), 'verified_by' => $request->user()->id]);

                    return;
                }

                $currentBalance = (float) $locked->balance;
                $amount = (float) $lockedPayment->amount;
                if ($amount > $currentBalance) {
                    throw new \RuntimeException('This payment amount no longer fits the remaining balance — it may have been overtaken by another payment since it was submitted.');
                }

                $newBalance = round($currentBalance - $amount, 2);
                $locked->update([
                    'balance' => $newBalance,
                    'payment_status' => $newBalance <= 0 ? 'paid' : 'partial',
                ]);

                $lockedPayment->update([
                    'verified_at' => now(),
                    'verified_by' => $request->user()->id,
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        // The customer sees the payment counted (and the new balance) without having to ask the shop.
        $verified = $jobOrder->fresh(['store', 'customer']);
        $verified->customer?->notify(new CustomerPaymentConfirmedNotification($verified, (float) $payment->amount, false));

        return response()->json([
            'success' => true,
            'message' => 'Payment verified.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'payments.verifiedBy:id,name', 'staffStages']),
        ]);
    }

    /**
     * A one-time, in-the-moment discount the owner grants on an existing job
     * (e.g. a repeat customer) — not a standing coupon/promo code. Reduces
     * the remaining balance directly and is logged to the audit trail, same
     * pattern as AppointmentController's reschedule/complete audit entries.
     */
    public function applyDiscount(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01',
            'reason' => 'nullable|string|max:500',
            // fabric = the customer brought their own fabric. Same balance effect as a discount, but
            // recorded as a fabric deduction (own_fabric_deduction_after) so receipts and reports can name it.
            'kind' => 'nullable|in:discount,fabric',
        ]);

        $discountAmount = (float) $validated['amount'];
        $isFabric = ($validated['kind'] ?? 'discount') === 'fabric';

        try {
            DB::transaction(function () use ($jobOrder, $discountAmount, $validated, $request, $isFabric) {
                $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();

                $currentBalance = (float) $locked->balance;
                if ($discountAmount > $currentBalance) {
                    throw new \RuntimeException(($isFabric ? 'The fabric deduction' : 'Discount').' cannot exceed the remaining balance (₱'.number_format($currentBalance, 2).').');
                }

                $newBalance = round($currentBalance - $discountAmount, 2);
                $newDiscountTotal = round((float) ($locked->discount_amount ?? 0) + $discountAmount, 2);

                $data = (array) $locked->custom_order_data;
                if ($isFabric) {
                    $data['own_fabric_deduction_after'] = number_format(round((float) ($data['own_fabric_deduction_after'] ?? 0) + $discountAmount, 2), 2, '.', '');
                } elseif (! empty($validated['reason'])) {
                    // The reason is shown on the receipt too ("bulk 20 pcs"); the audit log below keeps every one.
                    $data['discount_reason'] = $validated['reason'];
                }

                $locked->update([
                    'balance' => $newBalance,
                    'discount_amount' => $newDiscountTotal,
                    'payment_status' => $newBalance <= 0 ? 'paid' : $locked->payment_status,
                    'custom_order_data' => $data ?: null,
                ]);

                $store = $locked->store;
                $store->auditLogs()->create([
                    'user_id' => $request->user()->id,
                    'action' => $isFabric ? 'fabric_deduction_applied' : 'discount_applied',
                    'model_type' => JobOrder::class,
                    'model_id' => $locked->id,
                    'payload' => [
                        'amount' => $discountAmount,
                        'reason' => $validated['reason'] ?? ($isFabric ? "Customer's own fabric" : null),
                    ],
                    'ip_address' => $request->ip(),
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        return response()->json([
            'success' => true,
            'message' => $isFabric ? 'Fabric deduction applied.' : 'Discount applied successfully.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'staffStages']),
        ]);
    }

    /**
     * Undoes the discount on an order: the discount goes back onto the balance (never onto total_amount),
     * the payment status is worked out again, and the removal is logged with the old amount and reason.
     */
    public function removeDiscount(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        try {
            DB::transaction(function () use ($jobOrder, $request) {
                $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();

                if ($locked->status === 'completed') {
                    throw new \RuntimeException('This order is completed — its payments can no longer change.');
                }
                if (in_array($locked->status, ['cancelled', 'rejected'], true)) {
                    throw new \RuntimeException('This order is '.$locked->status.' — its payments can no longer change.');
                }

                $discount = round((float) ($locked->discount_amount ?? 0), 2);
                if ($discount <= 0) {
                    throw new \RuntimeException('This order has no discount.');
                }

                $newBalance = round((float) $locked->balance + $discount, 2);
                $data = (array) $locked->custom_order_data;
                $oldReason = $data['discount_reason'] ?? null;
                unset($data['discount_reason']);

                $locked->update([
                    'balance' => $newBalance,
                    'discount_amount' => 0,
                    'payment_status' => $newBalance <= 0.005
                        ? 'paid'
                        : (((float) $locked->total_amount - $newBalance) > 0.005 ? 'partial' : 'unpaid'),
                    'custom_order_data' => $data,
                ]);

                $locked->store->auditLogs()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'discount_removed',
                    'model_type' => JobOrder::class,
                    'model_id' => $locked->id,
                    'payload' => [
                        'amount' => $discount,
                        'reason' => $oldReason,
                    ],
                    'ip_address' => $request->ip(),
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Discount removed.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'staffStages']),
        ]);
    }

    /**
     * "No downpayment for this order" — the owner or a branch manager drops the deposit for one
     * order, e.g. a customer the shop already knows. Only before production starts. The order's
     * old rule is kept in the audit log, so "require it again" puts back exactly what it had.
     * The shop-wide and per-service "No downpayment" settings stay where they are (OrderRequirements).
     */
    public function depositWaiver(Request $request, Store $store, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id) {
            return response()->json(['message' => 'Job order not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'waive' => 'required|boolean',
            'reason' => 'required_if:waive,true|nullable|string|max:500',
        ]);
        // Shop rule: production starts only after at least half is paid, so a made-to-order job's deposit cannot be waived.
        if ($validated['waive'] && ! $jobOrder->isRepairOnly()) {
            return response()->json(['success' => false, 'message' => 'Production starts only after the customer pays at least '
                .\App\Support\OrderRequirements::MIN_DEPOSIT_PERCENT.'%. The deposit cannot be waived.'], 422);
        }

        if (in_array($jobOrder->status, JobOrder::STAGES_REQUIRING_DOWNPAYMENT, true)
            || in_array($jobOrder->status, ['completed', 'cancelled', 'rejected'], true)) {
            return response()->json(['success' => false, 'message' => 'The downpayment can only be changed before production starts.'], 422);
        }

        $waive = (bool) $validated['waive'];
        $lastWaiver = $store->auditLogs()
            ->where('action', 'deposit_waived')
            ->where('model_type', JobOrder::class)
            ->where('model_id', $jobOrder->id)
            ->latest('id')
            ->first();

        if ($waive && $jobOrder->payment_policy === 'none') {
            return response()->json(['success' => false, 'message' => 'This order already needs no downpayment.'], 422);
        }
        if (! $waive && $jobOrder->payment_policy !== 'none') {
            return response()->json(['success' => false, 'message' => 'This order already needs its downpayment.'], 422);
        }
        if (! $waive && ! $lastWaiver) {
            return response()->json(['success' => false, 'message' => 'This order needs no downpayment because of its service or shop setting. Change it there.'], 422);
        }

        DB::transaction(function () use ($store, $jobOrder, $waive, $validated, $lastWaiver, $request) {
            if ($waive) {
                $payload = [
                    'reason' => $validated['reason'],
                    'previous_policy' => $jobOrder->payment_policy ?? 'deposit',
                    'previous_percent' => $jobOrder->payment_policy_percent,
                ];
                $jobOrder->update(['payment_policy' => 'none']);
            } else {
                $payload = [
                    'restored_policy' => $lastWaiver->payload['previous_policy'] ?? 'deposit',
                    'restored_percent' => $lastWaiver->payload['previous_percent'] ?? null,
                ];
                $jobOrder->update([
                    'payment_policy' => $payload['restored_policy'],
                    'payment_policy_percent' => $payload['restored_percent'],
                ]);
            }

            $store->auditLogs()->create([
                'user_id' => $request->user()->id,
                'action' => $waive ? 'deposit_waived' : 'deposit_waiver_removed',
                'model_type' => JobOrder::class,
                'model_id' => $jobOrder->id,
                'payload' => $payload,
                'ip_address' => $request->ip(),
            ]);
        });

        return response()->json([
            'success' => true,
            'message' => $waive ? 'No downpayment is needed for this order.' : 'The downpayment is required again.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'staffStages']),
        ]);
    }

    // Corrects a payment's metadata (method/reference/receipt/notes) without
    // touching `amount` — the amount is what the job's balance was already
    // calculated from, so it stays permanently immutable here. If a walk-in
    // payment was logged with the wrong reference number or receipt image,
    // this fixes the record instead of requiring a reversal/re-entry that
    // would distort the payment trail.
    public function updatePayment(Request $request, Store $store, JobOrder $jobOrder, Payment $payment): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id || $payment->job_order_id !== $jobOrder->id) {
            return response()->json(['message' => 'Payment not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        // Once a job is completed (garment delivered/picked up), its payment
        // records are final — matching the same "never silently rewrite the
        // payment trail" principle already applied elsewhere (amount is
        // always locked; this closes the remaining loophole where method/
        // reference/notes could still be edited after the fact).
        if ($jobOrder->status === 'completed') {
            return response()->json([
                'success' => false,
                'message' => 'This job is already completed — its payment records can no longer be edited.',
            ], 422);
        }

        $validated = $request->validate([
            'payment_method' => 'sometimes|string|in:'.implode(',', \App\Models\Payment::METHODS),
            'reference' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'receipt_path' => 'nullable|string|max:2048',
        ]);

        $payment->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Payment updated successfully',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'staffStages']),
        ]);
    }

    /**
     * Reject a specific payment discovered to be fraudulent/bad after the
     * fact (e.g. a fake GCash receipt caught during a later review — staff
     * couldn't have known at the time). Reverses the balance/payment_status
     * regardless of the job's current production status: the "no balance,
     * no claim" rule in update() only blocks *advancing to* completed with a
     * balance owed, it doesn't forbid a completed job from later having a
     * balance again — that state becoming possible is exactly how a fraud
     * discovered after the garment was already handed over becomes visible.
     */
    /**
     * Collect Payments → Digital Receipts: every non-cash payment logged on this
     * store's job orders (Cashier Desk GCash, online-order deposits, customer
     * balance payments), newest first. Cash is verified on the spot, so it
     * never needs a receipt check. Same branch rule as the jobs list.
     */
    public function jobPayments(Request $request, Store $store): JsonResponse
    {
        $user = $request->user();
        $branchId = (! $user->hasRole('store_owner') && $user->staffProfile?->store_branch_id)
            ? $user->staffProfile->store_branch_id
            : ($request->filled('branch_id') ? (int) $request->branch_id : null);

        $payments = Payment::query()
            ->where('payment_method', '!=', 'cash')
            ->whereHas('jobOrder', fn ($q) => $q
                ->where('store_id', $store->id)
                ->when($branchId, fn ($qq) => $qq->where('store_branch_id', $branchId)))
            ->with(['jobOrder:id,order_number,customer_id,store_branch_id', 'jobOrder.customer:id,name,email,contact_email'])
            ->latest()
            ->limit(300)
            ->get()
            ->map(fn (Payment $p) => [
                'id' => $p->id,
                'job_order_id' => $p->job_order_id,
                'order_number' => $p->jobOrder?->order_number,
                'customer' => $p->jobOrder?->customer ? ['name' => $p->jobOrder->customer->name, 'email' => $p->jobOrder->customer->notificationEmail()] : null,
                'amount' => $p->amount,
                'payment_type' => $p->type, // deposit | partial | full | balance (labels the receipt card)
                'payment_method' => $p->payment_method,
                'reference' => $p->reference,
                'receipt_path' => $p->receipt_path,
                'created_at' => $p->created_at,
                // Same words the receipts queue uses for appointments / catalog orders.
                'payment_status' => $p->rejected_at ? 'rejected' : ($p->verified_at ? 'paid' : 'pending'),
            ]);

        return response()->json(['success' => true, 'data' => $payments]);
    }

    public function rejectPayment(Request $request, Store $store, JobOrder $jobOrder, Payment $payment): JsonResponse
    {
        if ($jobOrder->store_id !== $store->id || $payment->job_order_id !== $jobOrder->id) {
            return response()->json(['success' => false, 'message' => 'Payment not found'], 404);
        }

        if ($denied = $this->branchAccessDenied($request, $jobOrder)) {
            return $denied;
        }

        $validated = $request->validate([
            'reason' => 'required|string|max:1000',
        ]);

        try {
            DB::transaction(function () use ($jobOrder, $payment, $validated, $request) {
                $locked = JobOrder::where('id', $jobOrder->id)->lockForUpdate()->firstOrFail();

                // Lock the Payment row too, and re-check idempotency on the
                // freshly-locked instance — checking the outer $payment
                // parameter (loaded before the lock, at request start) would
                // leave a TOCTOU window where two concurrent requests both
                // read rejected_at === null and both apply the reversal.
                $lockedPayment = Payment::where('id', $payment->id)->lockForUpdate()->firstOrFail();

                if ($lockedPayment->rejected_at !== null) {
                    throw new \RuntimeException('This payment has already been rejected.');
                }

                // A payment still pending verification (an unconfirmed GCash/
                // PayMaya screenshot) was never applied to the balance in the
                // first place — pay() left it untouched on purpose. Reversing
                // it here too would double-credit the balance for money that
                // was never actually counted as received.
                if ($lockedPayment->verified_at !== null) {
                    $newBalance = round((float) $locked->balance + (float) $lockedPayment->amount, 2);
                    $hasOtherConfirmedPayments = $locked->payments()
                        ->whereNull('rejected_at')
                        ->whereNotNull('verified_at')
                        ->where('id', '!=', $lockedPayment->id)
                        ->exists();
                    $newPaymentStatus = $newBalance <= 0
                        ? 'paid'
                        : ($hasOtherConfirmedPayments ? 'partial' : 'unpaid');

                    $locked->update([
                        'balance' => $newBalance,
                        'payment_status' => $newPaymentStatus,
                    ]);
                }

                $lockedPayment->update([
                    'rejected_at' => now(),
                    'rejected_reason' => $validated['reason'],
                    'rejected_by' => $request->user()->id,
                ]);

                $store = $locked->store;
                $store->auditLogs()->create([
                    'user_id' => $request->user()->id,
                    'action' => 'payment_rejected',
                    'model_type' => Payment::class,
                    'model_id' => $lockedPayment->id,
                    'payload' => [
                        'job_order_id' => $locked->id,
                        'amount' => (float) $lockedPayment->amount,
                        'reason' => $validated['reason'],
                    ],
                    'ip_address' => $request->ip(),
                ]);
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 400);
        }

        // Notify store owner of the rejection
        if ($request->user()->hasRole('branch_manager')) {
            $store->owner?->notify(new PaymentRejectedNotification($jobOrder, $payment, $request->user()));
        }

        // The customer whose payment this was had no way to find out at
        // all otherwise — PaymentRejectedNotification above only ever
        // reaches the owner, and only for a branch_manager's rejection.
        $jobOrder->customer?->notify(new CustomerPaymentRejectedNotification($jobOrder, $payment, $validated['reason']));

        return response()->json([
            'success' => true,
            'message' => 'Payment rejected.',
            'data' => $jobOrder->fresh(['customer', 'service', 'assignedStaff', 'payments.recordedBy:id,name', 'staffStages']),
        ]);
    }
}
