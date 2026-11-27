<?php

namespace Database\Seeders;

use App\Models\SubscriptionPlan;
use Illuminate\Database\Seeder;

class SubscriptionPlanSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // firstOrCreate, not updateOrCreate: these are only the starting
        // values. Once a plan exists, the System Admin's Plans page owns it,
        // and re-running db:seed must not undo their edits.

        // ---------------------------------------------------------------
        // BASIC — ₱299/mo
        // ---------------------------------------------------------------
        SubscriptionPlan::firstOrCreate(
            ['slug' => 'basic'],
            [
                'name' => 'Basic',
                'description' => 'Perfect for independent tailors just getting started online.',
                'price_monthly' => 299.00,
                'price_yearly' => 2990.00,
                'max_staff' => 3,
                'max_branches' => 0, // Main shop only (the Main Shop never counts)
                'max_services' => 10,
                'max_appointments_per_month' => 50,
                'features' => [
                    'Customer & Measurement Records',
                    'Appointment Scheduling',
                    'Job Order & Tracking',
                ],
                'is_active' => true,
            ]
        );

        // ---------------------------------------------------------------
        // PRO — ₱799/mo
        // ---------------------------------------------------------------
        SubscriptionPlan::firstOrCreate(
            ['slug' => 'pro'],
            [
                'name' => 'Pro',
                'description' => 'For growing shops: more staff, catalog designs, reports and customer notifications.',
                'price_monthly' => 799.00,
                'price_yearly' => 7990.00,
                'max_staff' => 7,
                'max_branches' => 0, // Main shop only (the Main Shop never counts)
                'max_services' => 50,
                'max_appointments_per_month' => 200,
                'features' => [
                    'All Basic Plan Features',
                    'Catalog Designs',
                    'Visual Dashboard & Analytics',
                    'Sales & Staff Reports',
                    'SMS/Email Notifications',
                ],
                'is_active' => true,
            ]
        );

        // ---------------------------------------------------------------
        // PREMIUM — ₱1,999/mo
        // ---------------------------------------------------------------
        SubscriptionPlan::firstOrCreate(
            ['slug' => 'premium'],
            [
                'name' => 'Premium',
                'description' => 'For shops with branches: featured listing, branch reports and income exports.',
                'price_monthly' => 1999.00,
                'price_yearly' => 19990.00,
                'max_staff' => 12,
                'max_branches' => 2, // Main shop + up to 2 branch shops
                'max_services' => -1, // Unlimited
                'max_appointments_per_month' => -1, // Unlimited
                'features' => [
                    'All Pro Plan Features',
                    'Multi-Branch Management',
                    'Featured Store Visibility',
                    'Branch Comparison Reports',
                    'Income & Receipt Exports',
                ],
                'is_active' => true,
            ]
        );
    }
}
