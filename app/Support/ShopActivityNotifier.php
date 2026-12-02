<?php

namespace App\Support;

use App\Models\Appointment;
use App\Models\JobOrder;
use App\Models\Store;
use App\Models\User;
use App\Notifications\StoreActivityNotification;

/**
 * Tells the shop owner, and the managers of the branch involved, what someone just did on a job order or an
 * appointment. Nobody is told about their own action. Used by JobOrderController and AppointmentController.
 *
 * $payload keys: type, title, message, url, and extra (optional).
 * The bell's cache is cleared by the NotificationSent listener in AppServiceProvider.
 */
class ShopActivityNotifier
{
    public static function send(User $actor, Store $store, array $payload, JobOrder|Appointment|null $about = null): void
    {
        $notification = fn () => new StoreActivityNotification(
            $payload['type'],
            $payload['title'],
            $payload['message'],
            $payload['url'],
            $payload['extra'] ?? []
        );

        if ($store->owner && (int) $actor->id !== (int) $store->owner_id) {
            $store->owner->notify($notification());
        }

        $branchId = $about?->store_branch_id;
        if (! $branchId) {
            return;
        }

        User::whereHas('staffProfile', fn ($q) => $q
            ->where('store_id', $store->id)
            ->where('store_branch_id', $branchId)
            ->where('is_branch_manager', true))
            ->where('id', '!=', $actor->id)
            ->get()
            ->each(fn (User $manager) => $manager->notify($notification()));
    }

    /**
     * Branch managers see an order a customer placed online (the owner and the floor staff are told elsewhere): the
     * order's branch's managers, or every manager when it has no branch. One notice each, never doubled with "New order".
     */
    public static function onlineRequest(Store $store, JobOrder $jobOrder): void
    {
        User::whereHas('staffProfile', fn ($q) => $q->where('store_id', $store->id)->where('is_branch_manager', true)
            ->when($jobOrder->store_branch_id, fn ($q2) => $q2->where('store_branch_id', $jobOrder->store_branch_id)))
            ->get()
            ->each(fn (User $m) => SafeNotify::send($m, new StoreActivityNotification(
                'job_new_request', 'New online request',
                "{$jobOrder->order_number} from {$jobOrder->customer?->name} is waiting for your review.",
                '/dashboard/jobs/'.$jobOrder->id, ['job_order_id' => $jobOrder->id],
            )));
    }
}
