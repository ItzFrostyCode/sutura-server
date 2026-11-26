<?php

namespace App\Support;

use App\Models\Store;

/**
 * One sentence on the plan a shop starts with, for the "your shop is approved" notices:
 * "Your 14-day free trial of Premium has started: every Premium feature until December 10, 2026."
 * or "Your Basic plan is active until December 26, 2026." Null when there is no plan to describe.
 */
final class PlanStartNote
{
    public static function for(Store $store): ?string
    {
        $sub = $store->subscriptions()->with('plan:id,name')->latest()->first();
        if (! $sub || ! $sub->plan) {
            return null;
        }
        $until = $sub->ends_at?->copy()->timezone('Asia/Manila')->format('F j, Y');
        $plan = $sub->plan->name;

        if ($sub->status === 'trial') {
            $days = $sub->starts_at && $sub->ends_at ? (int) round($sub->starts_at->diffInDays($sub->ends_at)) : null;

            return 'Your '.($days ? $days.'-day ' : '').'free trial of '.$plan.' has started: every '.$plan.' feature'
                .($until ? ' until '.$until : '').'. Choose a plan in Billing before it ends to keep your shop open.';
        }

        return 'Your '.$plan.' plan is active'.($until ? ' until '.$until : '').'.';
    }
}
