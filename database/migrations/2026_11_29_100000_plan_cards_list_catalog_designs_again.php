<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The plan cards say what each plan really unlocks in this system (2026-11-29).
 *
 * The team lead's 2026_11_28_120000_keep_only_real_plan_perks lists his server's
 * perks, where catalog designs are on every plan. Here Catalog Designs and the
 * Home charts are part of Pro (PlanGate on CatalogController; the dashboard locks
 * them below Pro), so the cards go back to the lists of
 * 2026_11_27_100000_update_subscription_plan_features. Prices and limits are not
 * touched. down() restores the team lead's lists.
 */
return new class extends Migration
{
    private const PLANS = [
        'basic' => [
            'description' => 'Perfect for independent tailors just getting started online.',
            'features' => ['Customer & Measurement Records', 'Appointment Scheduling', 'Job Order & Tracking'],
        ],
        'pro' => [
            'description' => 'For growing shops: more staff, catalog designs, reports and customer notifications.',
            'features' => ['All Basic Plan Features', 'Catalog Designs', 'Visual Dashboard & Analytics', 'Sales & Staff Reports', 'SMS/Email Notifications'],
        ],
        'premium' => [
            'description' => 'For shops with branches: featured listing, branch reports and income exports.',
            'features' => ['All Pro Plan Features', 'Multi-Branch Management', 'Featured Store Visibility', 'Branch Comparison Reports', 'Income & Receipt Exports'],
        ],
    ];

    // The team lead's lists (2026_11_28_120000_keep_only_real_plan_perks), for rollback.
    private const TEAM_LEAD = [
        'basic' => [
            'description' => null,
            'features' => ['Customer Management', 'Appointment Scheduling', 'Order Tracking', 'Measurement Recording', 'Standard Search Listing'],
        ],
        'pro' => [
            'description' => 'Sales and staff reports, and text messages to your customers.',
            'features' => ['All Basic Plan Features', 'Sales & Staff Reports', 'SMS Text Notifications'],
        ],
        'premium' => [
            'description' => 'Branch shops, top placement in the shop list, branch reports and exports.',
            'features' => ['All Pro Plan Features', 'Multi-Branch Management', 'Featured Store Visibility (Top Placement)', 'Branch Comparison Reports', 'Income & Receipt Exports'],
        ],
    ];

    public function up(): void
    {
        $this->apply(self::PLANS);
    }

    public function down(): void
    {
        $this->apply(self::TEAM_LEAD);
    }

    private function apply(array $plans): void
    {
        foreach ($plans as $slug => $plan) {
            $fields = ['features' => json_encode($plan['features']), 'updated_at' => now()];
            if ($plan['description'] !== null) {
                $fields['description'] = $plan['description'];
            }
            DB::table('subscription_plans')->where('slug', $slug)->update($fields);
        }
    }
};
