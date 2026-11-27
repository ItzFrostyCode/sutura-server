<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Plan cards list only what the system really does (2026-11-27):
 * staff 3 / 7 / 12, Premium up to 2 branch shops, and no lines for things
 * that aren't built (boosted search, portfolio gallery, direct inquiries,
 * text-only profile, custom branding). "Up to N staff accounts" and the
 * branch line are added from the limits by SubscriptionPlan::display_features.
 */
return new class extends Migration
{
    private const PLANS = [
        'basic' => [
            'description' => 'Perfect for independent tailors just getting started online.',
            'max_staff' => 3,
            'max_branches' => 0,
            'features' => [
                'Customer & Measurement Records',
                'Appointment Scheduling',
                'Job Order & Tracking',
            ],
        ],
        'pro' => [
            'description' => 'For growing shops: more staff, catalog designs, reports and customer notifications.',
            'max_staff' => 7,
            'max_branches' => 0,
            'features' => [
                'All Basic Plan Features',
                'Catalog Designs',
                'Visual Dashboard & Analytics',
                'Sales & Staff Reports',
                'SMS/Email Notifications',
            ],
        ],
        'premium' => [
            'description' => 'For shops with branches: featured listing, branch reports and income exports.',
            'max_staff' => 12,
            'max_branches' => 2,
            'features' => [
                'All Pro Plan Features',
                'Multi-Branch Management',
                'Featured Store Visibility',
                'Branch Comparison Reports',
                'Income & Receipt Exports',
            ],
        ],
    ];

    // The seeder's values before this change, for rollback.
    private const PREVIOUS = [
        'basic' => [
            'description' => 'Perfect for independent tailors just getting started online.',
            'max_staff' => 2,
            'max_branches' => 0,
            'features' => ['Customer Management', 'Appointment Scheduling', 'Order Tracking', 'Measurement Recording', 'Text-Only Profile', 'Manual Updates (Web Portal)', 'Standard Search Listing'],
        ],
        'pro' => [
            'description' => 'Grow faster with visibility tools, portfolio, and team management.',
            'max_staff' => 5,
            'max_branches' => 0,
            'features' => ['All Basic Plan Features', 'Boosted Search Visibility', 'Visual Portfolio Gallery', 'Direct Customer Inquiries', 'Visual Dashboard & Analytics', 'Sales & Staff Reports', 'SMS/Email Notifications', 'Measurement History', 'Multi-User Access', 'Staff Management'],
        ],
        'premium' => [
            'description' => 'Top-tier visibility, custom branding, and advanced reporting for serious stores.',
            'max_staff' => -1,
            'max_branches' => -1,
            'features' => ['All Pro Plan Features', 'Multi-Branch Management', 'Custom Branding', 'Featured Store Visibility (Top Placement)', 'Branch Comparison Reports', 'Income & Receipt Exports'],
        ],
    ];

    public function up(): void
    {
        $this->apply(self::PLANS);
    }

    public function down(): void
    {
        $this->apply(self::PREVIOUS);
    }

    private function apply(array $plans): void
    {
        foreach ($plans as $slug => $values) {
            DB::table('subscription_plans')->where('slug', $slug)->update([
                'description' => $values['description'],
                'max_staff' => $values['max_staff'],
                'max_branches' => $values['max_branches'],
                'features' => json_encode($values['features']),
                'updated_at' => now(),
            ]);
        }
    }
};
