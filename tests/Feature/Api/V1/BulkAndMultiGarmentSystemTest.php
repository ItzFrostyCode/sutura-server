<?php

namespace Tests\Feature\Api\V1;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\JobOrderRecipient;
use App\Models\Measurement;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\StaffProfile;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Models\User;
use App\Support\OrderBatches;
use App\Support\OrderReadiness;
use App\Support\RosterImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BulkAndMultiGarmentSystemTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private User $customer;

    private Store $store;

    private StoreBranch $branch;

    private PaymentMethod $gcash;

    private Service $service;

    private ServicePricing $topOption;

    private ServicePricing $bottomOption;

    private ServicePricing $setOption;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['store_owner', 'branch_manager', 'staff', 'customer'] as $r) {
            Role::firstOrCreate(['name' => $r]);
        }

        $this->owner = User::factory()->create();
        $this->owner->roles()->syncWithoutDetaching([Role::where('name', 'store_owner')->first()->id]);

        $this->staff = User::factory()->create();
        $this->staff->roles()->syncWithoutDetaching([Role::where('name', 'staff')->first()->id]);

        $this->customer = User::factory()->create(['phone' => '09171234567']);
        $this->customer->roles()->syncWithoutDetaching([Role::where('name', 'customer')->first()->id]);

        $this->store = Store::create([
            'owner_id' => $this->owner->id,
            'name' => 'Atelier Sutura',
            'slug' => 'atelier-sutura',
            'address' => '123 Tailor St',
            'city' => 'Manila',
            'province' => 'Metro Manila',
            'status' => 'approved',
            'is_hidden' => false,
            'measurement_requirement' => 'existing',
        ]);

        $this->branch = $this->store->branches()->create([
            'name' => 'Main',
            'slug' => 'main',
            'address' => '123 Tailor St',
            'city' => 'Manila',
            'is_main' => true,
            'status' => 'active',
            'is_active' => true,
            'verification_status' => 'verified',
        ]);

        StaffProfile::create([
            'user_id' => $this->staff->id,
            'store_id' => $this->store->id,
            'store_branch_id' => $this->branch->id,
            'role' => 'tailor',
        ]);

        $this->gcash = PaymentMethod::create([
            'store_id' => $this->store->id,
            'store_branch_id' => $this->branch->id,
            'kind' => 'gcash',
            'name' => 'Shop GCash',
            'account_name' => 'Atelier Sutura',
            'account_number' => '09170000001',
            'is_active' => true,
        ]);

        $this->service = Service::create([
            'store_id' => $this->store->id,
            'name' => 'Corporate & School Uniforms',
            'base_price' => 450,
            'status' => Service::STATUS_PUBLISHED,
            'service_types' => [Service::TYPE_CUSTOM_TAILORING, Service::TYPE_BULK_SUBLIMATION],
            'capabilities' => ['bulk_orders'],
            'min_order_qty' => 3,
            'measurement_config' => [
                'profile' => 'top_bottom',
                'fields' => [
                    'chest' => 'required',
                    'shoulders' => 'optional',
                    'top_length' => 'optional',
                    'waist' => 'required',
                    'hips' => 'optional',
                    'pants_length' => 'optional',
                ],
                'sizing' => ['custom', 'standard'],
                'sleeve_styles' => [],
            ],
            'size_chart_rows' => [
                ['size' => 'XS', 'values' => ['34']],
                ['size' => 'S', 'values' => ['36']],
                ['size' => 'M', 'values' => ['38']],
                ['size' => 'L', 'values' => ['41']],
                ['size' => 'XL', 'values' => ['44']],
                ['size' => 'XXL', 'values' => ['47']],
            ],
        ]);

        $this->topOption = ServicePricing::create([
            'service_id' => $this->service->id,
            'label' => 'Top only',
            'amount' => 350,
            'covers' => 'top',
            'sold_as' => 'garment',
        ]);
        $this->bottomOption = ServicePricing::create([
            'service_id' => $this->service->id,
            'label' => 'Bottom only',
            'amount' => 300,
            'covers' => 'bottom',
            'sold_as' => 'garment',
        ]);
        $this->setOption = ServicePricing::create([
            'service_id' => $this->service->id,
            'label' => 'Uniform set',
            'amount' => 600,
            'covers' => 'both',
            'sold_as' => 'set',
        ]);
    }

    public function test_individual_multi_garment_order_reuses_profiles_and_preserves_immutable_snapshots(): void
    {
        $topProfile = Measurement::create([
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
            'service_id' => $this->service->id,
            'profile_name' => 'Joshua Top Profile',
            'version' => 1,
            'source' => 'customer',
            'metrics' => ['unit' => 'in', 'chest' => '38', 'shoulders' => '17', 'garment' => 'top'],
            'status' => 'finalized',
        ]);
        $bottomProfile = Measurement::create([
            'store_id' => $this->store->id,
            'customer_id' => $this->customer->id,
            'service_id' => $this->service->id,
            'profile_name' => 'Joshua Bottom Profile',
            'version' => 1,
            'source' => 'customer',
            'metrics' => ['unit' => 'in', 'waist' => '32', 'pants_length' => '40', 'garment' => 'bottom'],
            'status' => 'finalized',
        ]);

        // Customer orders 2 Tops (using topProfile) + 1 Bottom (using bottomProfile) + 3 extra Tops (Standard L) inside ONE order.
        $res = $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", [
            'service_id' => $this->service->id,
            'contact_phone' => '09171234567',
            'order_mode' => 'individual',
            'material_source' => 'store_supplied',
            'payment_term' => 'full',
            'payment_method' => 'gcash',
            'payment_method_id' => $this->gcash->id,
            'payment_receipt' => '/uploads/receipt.jpg',
            'items' => [
                [
                    'pricing_id' => $this->topOption->id,
                    'garment_part' => 'top',
                    'quantity' => 2,
                    'cut' => "Men's",
                    'sizing_method' => 'saved',
                    'measurement_id' => $topProfile->id,
                ],
                [
                    'pricing_id' => $this->bottomOption->id,
                    'garment_part' => 'bottom',
                    'quantity' => 1,
                    'cut' => "Men's",
                    'sizing_method' => 'saved',
                    'measurement_id' => $bottomProfile->id,
                ],
                [
                    'pricing_id' => $this->topOption->id,
                    'garment_part' => 'top',
                    'quantity' => 3,
                    'cut' => 'Unisex',
                    'sizing_method' => 'standard',
                    'standard_size' => 'L',
                ],
            ],
        ])->assertStatus(201);

        $job = JobOrder::findOrFail($res->json('data.id'));
        $this->assertTrue($job->uses_normalized_items);
        $this->assertFalse($job->isBulkOrder(), 'Single customer multi-garment order stays non-bulk');
        $this->assertSame(6, $job->orderedQuantity());
        $this->assertSame(6, $job->garmentCount());
        // Total = (2 * 350) + (1 * 300) + (3 * 350) = 2050
        $this->assertSame(2050.0, (float) $job->total_amount);

        // No duplicate Measurement profiles should have been created!
        $this->assertSame(2, Measurement::where('customer_id', $this->customer->id)->count());

        // Customer updates Top Profile to v2 with chest = 42.
        $this->actingAs($this->customer)->putJson("/api/v1/my-measurements/{$topProfile->id}", [
            'metrics' => ['unit' => 'in', 'chest' => '42', 'shoulders' => '18', 'garment' => 'top'],
        ])->assertOk();

        // Historical order item snapshot MUST keep original chest = 38!
        $item = JobOrderItem::where('job_order_id', $job->id)->where('measurement_id', $topProfile->id)->firstOrFail();
        $this->assertSame('38', $item->measurement_snapshot['metrics']['chest']);

        // Measurement listing reports accurate usage stats for original version cleanly!
        $list = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/measurements?search=Joshua%20Top")
            ->assertOk();
        $v1Row = collect($list->json('data'))->firstWhere('id', $topProfile->id);
        $this->assertSame(1, $v1Row['used_in_orders_count']);
        $this->assertSame(2, $v1Row['used_garments_count']);
    }

    public function test_same_size_cloning_enforces_distinct_name_and_optionally_adds_bottom(): void
    {
        $orderRes = $this->actingAs($this->owner)->postJson("/api/v1/stores/{$this->store->id}/jobs", [
            'customer_id' => $this->customer->id,
            'service_id' => $this->service->id,
            'pricing_id' => $this->topOption->id,
            'confirm_below_minimum' => true,
            'total_amount' => 350,
            'balance' => 350,
            'recipients' => [
                [
                    'name' => 'Ana Santos',
                    'cut' => "Ladies'",
                    'items' => [[
                        'pricing_id' => $this->topOption->id,
                        'garment_part' => 'top',
                        'quantity' => 2,
                        'sizing_method' => 'custom',
                        'metrics' => ['unit' => 'in', 'chest' => '36', 'shoulders' => '16'],
                    ]],
                ],
            ],
        ])->assertStatus(201);

        $jobId = $orderRes->json('data.id');
        $recipientId = JobOrderRecipient::where('job_order_id', $jobId)->value('id');

        // Same name is rejected cleanly.
        $this->actingAs($this->owner)->postJson("/api/v1/stores/{$this->store->id}/jobs/{$jobId}/roster/{$recipientId}/duplicate", [
            'name' => 'Ana Santos',
            'add_bottom' => true,
        ])->assertStatus(422);

        // Different name clones Top measurements AND adds Bottom garment line.
        $cloneRes = $this->actingAs($this->owner)->postJson("/api/v1/stores/{$this->store->id}/jobs/{$jobId}/roster/{$recipientId}/duplicate", [
            'name' => 'Bea Cruz',
            'add_bottom' => true,
            'bottom_pricing_id' => $this->bottomOption->id,
            'bottom_size' => 'M',
            'bottom_quantity' => 1,
        ])->assertStatus(201);

        $this->assertSame('Bea Cruz', $cloneRes->json('data.name'));
        $this->assertCount(2, $cloneRes->json('data.items'));
        $job = JobOrder::findOrFail($jobId);
        // Ana: 2 tops; Bea: 2 tops + 1 bottom = 5 units / 5 garments.
        $this->assertSame(2, $job->peopleCount());
        $this->assertSame(5, $job->orderedQuantity());
        $this->assertSame(5, $job->garmentCount());
    }

    public function test_spreadsheet_validation_reports_duplicates_invalid_sizes_and_conditional_measurements(): void
    {
        $template = $this->actingAs($this->customer)->getJson("/api/v1/public/services/{$this->service->id}/roster-template?format=json")
            ->assertOk();
        $this->assertContains('XS', $template->json('data.available_sizes'));
        $this->assertContains('XXL', $template->json('data.available_sizes'));

        $preview = $this->actingAs($this->customer)->postJson("/api/v1/public/stores/{$this->store->slug}/roster-imports/preview", [
            'service_id' => $this->service->id,
            'pricing_id' => $this->setOption->id,
            'filename' => 'team-roster.xlsx',
            'rows' => [
                // 1. Valid Standard Size (no body measurements needed!)
                ['Recipient Name' => 'Alex', 'Garment Selection' => 'Top only', 'Quantity' => '2', 'Cut' => "Men's", 'Sizing Method' => 'Standard Size', 'Top / Primary Size' => 'M'],
                // 2. Valid Custom Fit Top only (needs Chest, NOT Waist since Bottom wasn't ordered!)
                ['Recipient Name' => 'Beth', 'Garment Selection' => 'Top only', 'Quantity' => '1', 'Cut' => 'ladies', 'Sizing Method' => 'Custom Fit', 'Chest (in)' => '35'],
                // 3. Invalid duplicate name + same part
                ['Recipient Name' => 'Alex', 'Garment Selection' => 'Top only', 'Quantity' => '1', 'Sizing Method' => 'Standard Size', 'Top / Primary Size' => 'L'],
                // 4. Invalid non-chart size
                ['Recipient Name' => 'Carl', 'Garment Selection' => 'Top only', 'Quantity' => '1', 'Sizing Method' => 'Standard Size', 'Top / Primary Size' => 'XXXL'],
                // 5. Missing required Chest on Custom Fit Top
                ['Recipient Name' => 'Dana', 'Garment Selection' => 'Top only', 'Quantity' => '1', 'Cut' => 'Kids', 'Sizing Method' => 'Custom Fit', 'Shoulder Width (in)' => '16'],
                // 6. No cut: the cut is required (the shop cuts a different pattern for each)
                ['Recipient Name' => 'Eli', 'Garment Selection' => 'Top only', 'Quantity' => '1', 'Sizing Method' => 'Standard Size', 'Top / Primary Size' => 'S'],
            ],
        ])->assertOk();

        $this->assertSame(6, $preview->json('data.total_rows'));
        $this->assertSame(2, $preview->json('data.valid_rows'));
        $this->assertSame(4, $preview->json('data.error_rows'));

        $importId = $preview->json('data.import_id');
        $errCsv = $this->actingAs($this->customer)->get("/api/v1/public/stores/{$this->store->slug}/roster-imports/{$importId}/errors");
        $errCsv->assertOk();
        $body = $errCsv->getContent();
        $this->assertStringContainsString('is already on row 2 for the top', $body);
        $this->assertStringContainsString('XXXL', $body);
        $this->assertStringContainsString('is not on the shop\'s chart', $body);
        $this->assertStringContainsString('Missing measurements for the top: Chest', $body);
    }

    public function test_template_columns_follow_what_is_ordered_and_only_ask_required_measurements(): void
    {
        $labels = fn ($res) => array_column($res->json('data.columns'), 'label');

        // No option chosen yet: each person says what they get, and the file has top and bottom columns.
        $mixed = $this->getJson("/api/v1/public/services/{$this->service->id}/roster-template?format=json")->assertOk();
        $this->assertContains('Garment Selection', $labels($mixed));
        $this->assertContains('Chest (in)', $labels($mixed));
        $this->assertContains('Waist (in)', $labels($mixed));
        $this->assertContains('Bottom Size', $labels($mixed));
        // Optional measurements are not columns when the shop marked some as required.
        $this->assertNotContains('Shoulder Width (in)', $labels($mixed));
        $this->assertNotContains('Pants Length (in)', $labels($mixed));

        // Top only for everyone: no garment column, no bottom size, no waist.
        $top = $this->getJson("/api/v1/public/services/{$this->service->id}/roster-template?format=json&pricing_id={$this->topOption->id}")->assertOk();
        $this->assertNotContains('Garment Selection', $labels($top));
        $this->assertNotContains('Bottom Size', $labels($top));
        $this->assertNotContains('Waist (in)', $labels($top));
        $this->assertContains('Chest (in)', $labels($top));

        // Bottom only: no chest.
        $bottom = $this->getJson("/api/v1/public/services/{$this->service->id}/roster-template?format=json&pricing_id={$this->bottomOption->id}")->assertOk();
        $this->assertNotContains('Chest (in)', $labels($bottom));
        $this->assertContains('Waist (in)', $labels($bottom));
    }

    public function test_barong_import_never_asks_for_or_keeps_pants_measurements(): void
    {
        $barong = Service::create([
            'store_id' => $this->store->id,
            'name' => 'Barong Tagalog',
            'base_price' => 2500,
            'status' => Service::STATUS_PUBLISHED,
            'service_types' => [Service::TYPE_CUSTOM_TAILORING],
            'capabilities' => ['bulk_orders'],
            'min_order_qty' => 1,
            'measurement_config' => [
                'profile' => 'top',
                'fields' => ['chest' => 'required', 'shoulders' => 'required', 'top_length' => 'required', 'sleeve' => 'required', 'neck' => 'optional'],
                'sizing' => ['custom'],
                'sleeve_styles' => [],
            ],
        ]);

        $template = $this->getJson("/api/v1/public/services/{$barong->id}/roster-template?format=json")->assertOk();
        $labels = array_column($template->json('data.columns'), 'label');
        $this->assertSame(['Chest (in)', 'Shoulder Width (in)', 'Top Length (in)', 'Sleeve Length (in)'], array_values(array_filter($labels, fn ($l) => str_ends_with($l, '(in)'))));
        $this->assertNotContains('Size', $labels, 'No size chart, so no size column');
        $this->assertNotContains('Garment Selection', $labels);

        $import = RosterImportService::stageImport($this->store, $barong, $this->customer, [
            // Sizing way left blank: typed measurements mean "Measurements". The pants length is not part of a barong.
            ['Recipient Name *' => 'Jose', 'Cut *' => "Men's", 'Chest (in) *' => '40', 'Shoulder Width (in)' => '17', 'Top Length (in)' => '29', 'Sleeve Length (in)' => '24', 'Pants Length (in)' => '41'],
            ['Recipient Name' => 'Pedro', 'Cut' => "Men's", 'Chest (in)' => '42'],
        ], 'barong.csv', 'csv');

        $this->assertSame(1, $import->valid_rows);
        $this->assertSame(1, $import->error_rows);
        $metrics = $import->staged_rows[0]['items'][0]['metrics'];
        $this->assertSame('40', $metrics['chest']);
        $this->assertArrayNotHasKey('pants_length', $metrics);
        $this->assertStringContainsString('Missing measurements for the top: Shoulder Width, Top Length, Sleeve Length', $import->errors_summary[0]['message']);
    }

    public function test_bulk_order_handles_1500_garments_with_pagination_search_export_and_batch_split(): void
    {
        $rows = [];
        $sizes = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
        $cuts = ["Men's", "Ladies'", 'Kids'];
        // 1,200 people, some with qty=2 -> 1,500+ total physical garments!
        for ($i = 1; $i <= 1200; $i++) {
            $qty = ($i <= 300) ? 2 : 1; // 300*2 + 900*1 = 1500 ordered units!
            $isCustom = ($i % 50 === 0);
            $rows[] = [
                'Recipient Name' => "Member {$i}",
                'Garment Selection' => $this->topOption->label,
                'Quantity' => (string) $qty,
                'Cut' => $cuts[$i % 3],
                'Sizing Method' => $isCustom ? 'Custom Fit' : 'Standard Size',
                'Top / Primary Size' => $isCustom ? 'Custom Fit' : $sizes[$i % 6],
                'Chest (in)' => $isCustom ? '39' : '',
            ];
        }

        $import = RosterImportService::stageImport(
            $this->store,
            $this->service,
            $this->customer,
            $rows,
            'org-1500.xlsx',
            'xlsx',
            $this->topOption->id
        );

        $this->assertSame(1200, $import->valid_rows);
        $this->assertSame(0, $import->error_rows);
        $this->assertSame(1500, $import->summary['ordered_quantity']);

        $res = $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", [
            'service_id' => $this->service->id,
            'contact_phone' => '09171234567',
            'order_mode' => 'bulk',
            'team_name' => 'City University 1500 Batch',
            'roster_import_id' => $import->id,
            'material_source' => 'store_supplied',
            'payment_term' => 'downpayment',
            'payment_method' => 'gcash',
            'payment_method_id' => $this->gcash->id,
            'payment_receipt' => '/uploads/bulk-receipt.jpg',
        ])->assertStatus(201);

        $job = JobOrder::findOrFail($res->json('data.id'));
        $this->assertTrue($job->uses_normalized_items);
        $this->assertTrue($job->isBulkOrder());
        $this->assertNull($job->custom_order_data['team_roster'] ?? null, 'Large >100 orders must not bloat custom_order_data JSON');
        $this->assertSame(1200, $job->peopleCount());
        $this->assertSame(1500, $job->orderedQuantity());
        $this->assertSame(1500, $job->garmentCount());
        $this->assertTrue(OrderReadiness::measurementsRecorded($job));

        // Paginated roster query returns page 1 (25 rows) + filters accurately in SQL!
        $pageRes = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/jobs/{$job->id}/roster?page=2&per_page=25")
            ->assertOk();
        $this->assertCount(25, $pageRes->json('data'));
        $this->assertSame(1200, $pageRes->json('meta.total'));
        $this->assertSame(48, $pageRes->json('meta.last_page'));

        $filtered = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/jobs/{$job->id}/roster?search=Member%201199")
            ->assertOk();
        $this->assertCount(1, $filtered->json('data'));

        // Staff plain view hides unit_price / line_total!
        $staffRes = $this->actingAs($this->staff)->getJson("/api/v1/stores/{$this->store->id}/jobs/{$job->id}/roster")
            ->assertOk();
        $this->assertArrayNotHasKey('unit_price', $staffRes->json('data.0.items.0'));

        // Streaming CSV export works across all 1,200 rows.
        $csvRes = $this->actingAs($this->owner)->get("/api/v1/stores/{$this->store->id}/jobs/{$job->id}/roster/export")
            ->assertOk();
        $this->assertStringContainsString('Member 1200', $csvRes->getContent());

        // Batch splitting works cleanly for normalized recipients!
        $split = OrderBatches::split($this->store, $job, [
            ['people' => [0, 1], 'paid_by_name' => 'Department A'],
        ], $this->owner);
        $this->assertTrue($split['ok']);
        $this->assertCount(1, $split['children']);
        $this->assertSame(1198, $job->fresh()->peopleCount());
    }

    public function test_shop_owner_can_manage_standard_size_chart_and_visual_size_guide(): void
    {
        // Before the shop sets a chart: no made-up sizes are offered, only the starting template for the editor.
        $pubBefore = $this->getJson("/api/v1/public/stores/{$this->store->slug}/sizing-standards")
            ->assertOk();
        $this->assertFalse($pubBefore->json('data.has_shop_chart'));
        $this->assertSame([], $pubBefore->json('data.available_sizes'));
        $this->assertNotEmpty($pubBefore->json('data.standard_size_chart.rows'));
        $this->assertNotEmpty($pubBefore->json('data.size_guide.steps'));

        // Plain staff cannot modify shop sizing standards
        $this->actingAs($this->staff)->putJson("/api/v1/stores/{$this->store->id}/sizing-standards", [
            'standard_size_chart' => ['unit' => 'cm', 'rows' => [['size' => 'M', 'values' => ['chest' => 98]]]],
        ])->assertStatus(403);

        // Shop owner customizes XS-XXL chart and Size Guide
        $this->actingAs($this->owner)->putJson("/api/v1/stores/{$this->store->id}/sizing-standards", [
            'standard_size_chart' => [
                'unit' => 'cm',
                'columns' => [['key' => 'chest', 'label' => 'Chest', 'part' => 'top']],
                'rows' => [
                    ['size' => 'XS', 'cut' => 'Unisex', 'values' => ['chest' => 86]],
                    ['size' => 'S', 'cut' => 'Unisex', 'values' => ['chest' => 92]],
                    ['size' => 'M', 'cut' => 'Unisex', 'values' => ['chest' => 98]],
                    ['size' => 'L', 'cut' => 'Unisex', 'values' => ['chest' => 104]],
                    ['size' => 'XL', 'cut' => 'Unisex', 'values' => ['chest' => 112]],
                    ['size' => 'XXL', 'cut' => 'Unisex', 'values' => ['chest' => 120]],
                ],
            ],
            'size_guide' => [
                'title' => 'Atelier Sutura Measuring Guide',
                'intro' => 'Keep the tape horizontal and relaxed.',
                'fit_tip' => 'Size up for loose barong fit.',
                'steps' => [
                    ['key' => 'chest', 'label' => 'Chest', 'area' => 'top', 'instruction' => 'Around fullest chest.'],
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.standard_size_chart.unit', 'cm')
            ->assertJsonPath('data.size_guide.title', 'Atelier Sutura Measuring Guide');

        // Storefront receives updated standards cleanly
        $this->getJson("/api/v1/public/stores/{$this->store->slug}/sizing-standards")
            ->assertOk()
            ->assertJsonPath('data.standard_size_chart.unit', 'cm')
            ->assertJsonPath('data.size_guide.title', 'Atelier Sutura Measuring Guide');
    }
}
