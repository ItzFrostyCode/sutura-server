<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\JobOrder;
use App\Notifications\StoreActivityNotification;
use App\Support\SafeNotify;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The customer cancels their own online order (2026-11-30): within 1 day (24 hours) of placing it, and only while the shop
 * has not started on it. The shop is told; it returns what was paid in person or by GCash (SUTURA never moves money).
 * After the day, or once work has started, only the shop can cancel it (OrderCancelController, with the customer's say).
 */
class CustomerOrderCancelController extends Controller
{
    public const WINDOW_HOURS = 24;

    /** Until when this customer may cancel the order themselves, or null when they can't (anymore). */
    public static function cancellableUntil(JobOrder $job): ?CarbonInterface
    {
        if ($job->intake_channel !== 'online' || ! in_array($job->status, JobOrder::PRE_PRODUCTION_STATUSES, true) || $job->production_started_at) {
            return null;
        }
        $until = $job->created_at?->copy()->addHours(self::WINDOW_HOURS);

        return $until && $until->isFuture() ? $until : null;
    }

    public function cancel(Request $request, JobOrder $jobOrder): JsonResponse
    {
        if ($jobOrder->customer_id !== $request->user()->id) {
            return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
        }
        $v = $request->validate(['note' => ['nullable', 'string', 'max:300']]);
        if (! self::cancellableUntil($jobOrder)) {
            return response()->json(['success' => false, 'message' => $jobOrder->status === 'cancelled'
                ? 'This order is already cancelled.'
                : 'This order can no longer be cancelled online: the 1-day window has passed or the shop has started on it. Talk to the shop.'], 422);
        }

        DB::transaction(function () use ($jobOrder, $v, $request) {
            $data = $jobOrder->custom_order_data ?? [];
            $data['cancellation'] = [
                'agreed_via' => 'online', 'by_customer' => true, 'note' => $v['note'] ?? null,
                'by' => $request->user()->id, 'at' => now()->toIso8601String(),
                'previous_status' => $jobOrder->status,
                'production_status' => $jobOrder->production_started_at ? 'started' : 'not_started',
                'total_amount' => (float) $jobOrder->total_amount,
                'paid_amount' => (float) $jobOrder->payments()->whereNull('rejected_at')->whereNotNull('verified_at')->sum('amount'),
                'branch_id' => $jobOrder->store_branch_id,
            ];
            $jobOrder->update(['status' => 'cancelled', 'cancellation_reason' => 'customer_request', 'custom_order_data' => $data]);
        });

        $store = $jobOrder->store;
        if ($store) {
            $paid = (float) $jobOrder->payments()
                ->whereNull('rejected_at')
                ->whereNotNull('verified_at')
                ->sum('amount');
            $owed = round($paid - (float) $jobOrder->refunds()->sum('approved_amount'), 2);
            $owed = max(0.0, $owed);
            $message = "{$request->user()->name} cancelled order {$jobOrder->order_number} within the 1-day window."
                .($owed > 0.009 ? ' Return ₱'.number_format($owed, 2).' they paid.' : '');
            $notify = new StoreActivityNotification('order_cancelled_by_customer', 'Order cancelled by the customer', $message, "/dashboard/jobs/{$jobOrder->id}");
            SafeNotify::send($store->owner, $notify);
            if ($jobOrder->store_branch_id) {
                $manager = \App\Models\StaffProfile::where('store_branch_id', $jobOrder->store_branch_id)->where('is_branch_manager', true)->with('user')->first()?->user;
                if ($manager && $manager->id !== $store->owner_id) {
                    SafeNotify::send($manager, $notify);
                }
            }
            $store->auditLogs()->create([
                'user_id' => $request->user()->id, 'action' => 'order_cancelled_by_customer', 'model_type' => JobOrder::class,
                'model_id' => $jobOrder->id, 'payload' => ['owed_back' => round($owed, 2), 'note' => $v['note'] ?? null], 'ip_address' => $request->ip(),
            ]);
        }

        return response()->json(['success' => true, 'message' => 'Order cancelled. The shop has been told and returns what you paid.']);
    }
}
