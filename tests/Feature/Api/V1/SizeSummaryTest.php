<?php

namespace Tests\Feature\Api\V1;

use App\Models\JobOrder;
use App\Models\Measurement;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\SizingResource;
use App\Models\StaffProfile;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Models\User;
use App\Support\JobOrderRosterService;
use App\Support\OrderReadiness;
use App\Support\SizeSummary;
use App\Support\StandardSizeCharts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The size counts (2026-12-02): kept apart by part, cut and size; chart sizes apart from measured ones; sets apart from
 * pieces; one rule for which orders count; sizes checked against the shop's chart for each cut.
 */
class SizeSummaryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $staff;

    private User $customer;

    private Store $store;

    private StoreBranch $branch;

    private PaymentMethod $gcash;

    private Service $uniform;

    private ServicePricing $set;

    private ServicePricing $top;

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

        // Men's and Ladies' rows go to L; Kids rows stop at M.
        $rows = [];
        foreach (["Men's" => ['S', 'M', 'L', 'XL'], "Ladies'" => ['S', 'M', 'L'], 'Kids' => ['XS', 'S', 'M']] as $cut => $sizes) {
            foreach ($sizes as $size) {
                $rows[] = ['size' => $size, 'cut' => $cut, 'values' => []];
            }
        }
        $this->store = Store::create([
            'owner_id' => $this->owner->id, 'name' => 'Size Shop', 'slug' => 'size-shop', 'address' => '1 St', 'city' => 'Davao',
            'province' => 'Davao del Sur', 'status' => 'approved',
            'standard_size_chart' => ['unit' => 'in', 'rows' => $rows],
        ]);
        $this->branch = $this->store->branches()->create([
            'name' => 'Main', 'slug' => 'size-main', 'address' => '1 St', 'city' => 'Davao City', 'is_main' => true,
            'status' => 'active', 'is_active' => true, 'verification_status' => 'verified',
        ]);
        StaffProfile::create(['user_id' => $this->staff->id, 'store_id' => $this->store->id, 'store_branch_id' => $this->branch->id, 'role' => 'tailor']);
        $this->gcash = PaymentMethod::create([
            'store_id' => $this->store->id, 'store_branch_id' => $this->branch->id, 'kind' => 'gcash', 'name' => 'GCash',
            'account_name' => 'Size Shop', 'account_number' => '09170000001', 'is_active' => true,
        ]);
        $this->uniform = Service::create([
            'store_id' => $this->store->id, 'name' => 'Office Uniform', 'base_price' => 500, 'status' => Service::STATUS_PUBLISHED,
            'capabilities' => ['bulk_orders'], 'min_order_qty' => 3,
            'measurement_config' => ['profile' => 'top_bottom', 'fields' => ['chest' => 'required', 'waist' => 'required'], 'sizing' => ['custom', 'standard'], 'sleeve_styles' => []],
        ]);
        $this->set = ServicePricing::create(['service_id' => $this->uniform->id, 'label' => 'Complete set', 'amount' => 900, 'covers' => 'both', 'sold_as' => 'set']);
        $this->top = ServicePricing::create(['service_id' => $this->uniform->id, 'label' => 'Top only', 'amount' => 500, 'covers' => 'top', 'sold_as' => 'garment']);
    }

    private function order(string $status = 'confirmed', array $extra = []): JobOrder
    {
        return JobOrder::create(array_merge([
            'order_number' => 'JO-'.Str::random(8), 'store_id' => $this->store->id, 'store_branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id, 'service_id' => $this->uniform->id, 'status' => $status,
            'payment_status' => 'unpaid', 'total_amount' => 1000, 'balance' => 1000,
        ], $extra));
    }

    /** Saves people on an order through the same path every order uses. */
    private function people(JobOrder $job, array $recipients): array
    {
        $prepared = JobOrderRosterService::prepare($this->uniform, $this->store, $this->customer->id, ['recipients' => $recipients], $this->set, 'store_owner', false, false);
        $this->assertNull($prepared['error_message'], (string) $prepared['error_message']);

        return JobOrderRosterService::persist($job, $this->store, $this->uniform, $prepared, true);
    }

    private function group(array $summary, string $component, string $cut): array
    {
        foreach ($summary['sizes']['services'][0]['groups'] as $g) {
            if ($g['component'] === $component && $g['cut'] === $cut) {
                return $g;
            }
        }
        $this->fail("No {$component} / {$cut} group");
    }

    private function sizes(array $group): array
    {
        return array_column($group['standard']['sizes'], 'pieces', 'size');
    }

    public function test_top_and_bottom_sizes_are_counted_apart_for_each_cut(): void
    {
        $summary = $this->people($this->order(), [
            ['name' => 'Ana', 'cut' => "Ladies'", 'items' => [['pricing_id' => $this->set->id, 'quantity' => 2, 'standard_size' => 'M', 'standard_size_bottom' => 'L']]],
            ['name' => 'Ben', 'cut' => "Men's", 'items' => [['pricing_id' => $this->set->id, 'quantity' => 1, 'standard_size' => 'M', 'standard_size_bottom' => 'XL']]],
            ['name' => 'Cy', 'cut' => "Men's", 'items' => [['pricing_id' => $this->top->id, 'quantity' => 3, 'standard_size' => 'M']]],
        ]);

        // A Men's M is never added to a Ladies' M, and a top M never to a bottom M.
        $this->assertSame(['M' => 4], $this->sizes($this->group($summary, 'top', "Men's")));
        $this->assertSame(['XL' => 1], $this->sizes($this->group($summary, 'bottom', "Men's")));
        $this->assertSame(['M' => 2], $this->sizes($this->group($summary, 'top', "Ladies'")));
        $this->assertSame(['L' => 2], $this->sizes($this->group($summary, 'bottom', "Ladies'")));

        // 3 sets (6 pieces) and 3 single tops: 9 physical pieces, never 3 + 9.
        $totals = $summary['sizes']['totals'];
        $this->assertSame(3, $totals['sets']);
        $this->assertSame(3, $totals['single_garments']);
        $this->assertSame(9, $totals['physical_pieces']);
        $this->assertSame(9, $totals['sized_pieces']);
        $this->assertSame(3, $totals['people']);
    }

    public function test_a_set_can_have_a_chart_top_and_a_measured_bottom_and_saved_and_shop_sizes_stay_apart(): void
    {
        $profile = Measurement::create([
            'store_id' => $this->store->id, 'customer_id' => $this->customer->id, 'profile_name' => 'Dee', 'version' => 1, 'metrics' => ['chest' => '38'],
        ]);
        $summary = $this->people($this->order(), [
            // Chart top, measured bottom.
            ['name' => 'Ana', 'cut' => "Men's", 'items' => [['pricing_id' => $this->set->id, 'standard_size' => 'M', 'standard_size_bottom' => 'Custom Fit', 'metrics' => ['waist' => '32']]]],
            ['name' => 'Ben', 'cut' => "Men's", 'items' => [['pricing_id' => $this->set->id, 'sizing_method' => 'shop']]],
            ['name' => 'Dee', 'cut' => "Men's", 'items' => [['pricing_id' => $this->top->id, 'measurement_id' => $profile->id]]],
        ]);

        $top = $this->group($summary, 'top', "Men's");
        $this->assertSame(['M' => 1], $this->sizes($top), 'Only the chart top is a chart size');
        $this->assertSame(['typed' => 0, 'saved' => 1, 'total' => 1], $top['measured'], 'A saved profile is measured, never a chart size');
        $this->assertSame(1, $top['shop']);

        $bottom = $this->group($summary, 'bottom', "Men's");
        $this->assertSame([], $this->sizes($bottom));
        $this->assertSame(1, $bottom['measured']['typed']);
        $this->assertSame(1, $bottom['shop'], '"Measure at shop" is not a size');
        $this->assertSame(0, $bottom['missing']);
    }

    public function test_sizes_are_checked_against_the_chart_for_each_cut(): void
    {
        $kidsXl = JobOrderRosterService::prepare($this->uniform, $this->store, null, ['recipients' => [
            ['name' => 'Kim', 'cut' => 'Kids', 'items' => [['pricing_id' => $this->top->id, 'standard_size' => 'XL']]],
        ]], $this->set, 'store_owner', false, false);
        $this->assertStringContainsString('not on the shop\'s chart for Kids (XS, S, M)', (string) $kidsXl['error_message']);

        $mensXl = JobOrderRosterService::prepare($this->uniform, $this->store, null, ['recipients' => [
            ['name' => 'Lou', 'cut' => "Men's", 'items' => [['pricing_id' => $this->top->id, 'standard_size' => 'xl']]],
        ]], $this->set, 'store_owner', false, false);
        $this->assertNull($mensXl['error_message']);
        $this->assertSame('XL', $mensXl['items'][0]['standard_size'], 'Written in the chart\'s own spelling');
        // What XL meant for Men's when the order was placed is kept on the line (a later chart edit never changes it).
        $this->assertSame(['size' => 'XL', 'cut' => "Men's", 'values' => []], $mensXl['items'][0]['measurement_snapshot']['chart_sizes']['pieces']['top']);

        $this->assertSame(['XS', 'S', 'M'], StandardSizeCharts::sizesForCut(StandardSizeCharts::resolve($this->store, $this->uniform)['standard_size_chart'], 'kids'));
    }

    public function test_no_chart_means_no_made_up_sizes(): void
    {
        $this->store->update(['standard_size_chart' => null]);
        $resolved = StandardSizeCharts::resolve($this->store->fresh(), $this->uniform);
        $this->assertFalse($resolved['has_shop_chart']);
        $this->assertSame([], $resolved['available_sizes']);

        $prepared = JobOrderRosterService::prepare($this->uniform, $this->store->fresh(), null, ['recipients' => [
            ['name' => 'Ana', 'items' => [['pricing_id' => $this->top->id, 'standard_size' => 'M']]],
        ]], $this->set, 'store_owner', false, false);
        $this->assertStringContainsString('no size chart yet', (string) $prepared['error_message']);
    }

    public function test_a_chart_from_the_sizing_library_is_the_one_sizes_are_checked_against(): void
    {
        $this->store->update(['standard_size_chart' => null]);
        $resource = SizingResource::create([
            'store_id' => $this->store->id, 'name' => 'Uniform chart', 'kind' => 'size_chart',
            'standard_size_chart' => ['unit' => 'in', 'rows' => [['size' => '28', 'cut' => 'Unisex', 'values' => []], ['size' => '30', 'cut' => 'Unisex', 'values' => []]]],
        ]);
        $this->uniform->sizingResources()->sync([$resource->id]);

        $resolved = StandardSizeCharts::resolve($this->store->fresh(), $this->uniform->fresh());
        $this->assertTrue($resolved['has_shop_chart']);
        $this->assertSame(['28', '30'], $resolved['available_sizes']);
    }

    public function test_sizes_and_quantities_only_need_no_names(): void
    {
        $res = $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", [
            'service_id' => $this->uniform->id, 'contact_phone' => '09171234567', 'order_mode' => 'bulk', 'pricing_id' => $this->set->id,
            'material_source' => 'store_supplied', 'payment_method' => 'gcash', 'payment_method_id' => $this->gcash->id, 'payment_receipt' => '/uploads/r.jpg',
            'items' => [
                ['cut' => "Men's", 'quantity' => 100, 'sizing_method' => 'standard', 'standard_size' => 'M', 'standard_size_bottom' => 'L'],
                ['cut' => "Men's", 'quantity' => 150, 'sizing_method' => 'standard', 'standard_size' => 'L', 'standard_size_bottom' => 'L'],
                ['cut' => "Ladies'", 'quantity' => 80, 'sizing_method' => 'standard', 'standard_size' => 'S', 'standard_size_bottom' => 'S', 'pricing_id' => $this->top->id],
            ],
        ])->assertStatus(201);

        $job = JobOrder::findOrFail($res->json('data.id'));
        $this->assertSame(0, $job->recipients()->count(), 'No person records for a size-and-quantity order');
        $summary = $job->roster_summary;
        $this->assertSame(['M' => 100, 'L' => 150], $this->sizes($this->group($summary, 'top', "Men's")));
        $this->assertSame(['L' => 250], $this->sizes($this->group($summary, 'bottom', "Men's")));
        $this->assertSame(['S' => 80], $this->sizes($this->group($summary, 'top', "Ladies'")));
        $this->assertSame(250, $summary['sizes']['totals']['sets']);
        $this->assertSame(3, $summary['sizes']['totals']['unnamed_lines']);
        $this->assertNull($job->custom_order_data['team_roster'] ?? null);

        // A line without a name can't be measured, and every line needs its sizes.
        $base = ['service_id' => $this->uniform->id, 'contact_phone' => '09171234567', 'order_mode' => 'bulk', 'pricing_id' => $this->set->id, 'material_source' => 'store_supplied', 'payment_method' => 'gcash', 'payment_method_id' => $this->gcash->id, 'payment_receipt' => '/uploads/r.jpg'];
        $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", $base + ['items' => [
            ['cut' => "Men's", 'quantity' => 5, 'sizing_method' => 'custom', 'standard_size' => 'Custom Fit'],
        ]])->assertStatus(422);
        $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", $base + ['items' => [
            ['cut' => "Men's", 'quantity' => 5, 'sizing_method' => 'standard', 'standard_size' => 'M'],
        ]])->assertStatus(422)->assertJsonPath('message', 'Line 1 is missing a size (a set needs its top and bottom size).');
        $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", $base + ['items' => [
            ['cut' => "Men's", 'quantity' => 2, 'sizing_method' => 'standard', 'standard_size' => 'M', 'standard_size_bottom' => 'M'],
        ]])->assertStatus(422)->assertJsonPath('message', 'A group order of this service needs at least 3. Your lines add up to 2.');
    }

    public function test_a_one_person_order_gets_one_line_and_keeps_its_own_checks(): void
    {
        $res = $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", [
            'service_id' => $this->uniform->id, 'contact_phone' => '09171234567', 'order_mode' => 'individual', 'pricing_id' => $this->set->id,
            'measure_area' => 'both', 'cut' => "Men's", 'measurement_source' => 'standard', 'size' => 'M', 'size_bottom' => 'L', 'quantity' => 2,
            'material_source' => 'store_supplied', 'payment_method' => 'gcash', 'payment_method_id' => $this->gcash->id, 'payment_receipt' => '/uploads/r.jpg',
        ])->assertStatus(201);

        $job = JobOrder::findOrFail($res->json('data.id'));
        $this->assertTrue(JobOrderRosterService::isItemizedSingle($job));
        $this->assertSame(1, $job->orderItems()->count());
        $this->assertSame(['M' => 2], $this->sizes($this->group($job->roster_summary, 'top', "Men's")));
        $this->assertSame(['L' => 2], $this->sizes($this->group($job->roster_summary, 'bottom', "Men's")));
        $this->assertSame([2, 4], [$job->orderedQuantity(), $job->garmentCount()], 'Two sets are four pieces');
        $this->assertTrue(OrderReadiness::measurementsRecorded($job), 'Checked the one-person way: it has its sizes');
        $this->assertFalse($job->isBulkOrder());
    }

    public function test_the_sizes_page_counts_accepted_orders_and_keeps_the_other_groups_apart(): void
    {
        $line = fn (string $size) => [['name' => 'P'.Str::random(4), 'cut' => "Men's", 'items' => [['pricing_id' => $this->top->id, 'quantity' => 1, 'standard_size' => $size]]]];
        $this->people($this->order('confirmed'), $line('M'));
        $this->people($this->order('sewing'), $line('M'));
        $finishing = $this->order('qc_ironing');
        $this->people($finishing, $line('L'));
        $this->people($this->order('pending'), $line('XL'));
        $this->people($this->order('ready_for_fitting'), $line('S'));
        $this->people($this->order('completed'), $line('S'));
        $this->people($this->order('cancelled'), $line('S'));
        $this->order('sewing'); // an order with no lines: listed apart, never guessed

        $res = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/size-summary")->assertOk();
        $groups = $res->json('data.sizes.services.0.groups');
        $this->assertSame(['M' => 2, 'L' => 1], array_column($groups[0]['standard']['sizes'], 'pieces', 'size'), 'Confirmed, production and QC & ironing only');
        $this->assertSame(1, $res->json('data.not_itemized.count'));
        $cards = collect($res->json('data.cards'))->keyBy('key');
        $this->assertSame(1, $cards['pending']['pieces']);
        $this->assertSame(1, $cards['fitting']['orders']);
        $this->assertSame(1, $cards['finishing']['pieces']);
        $this->assertFalse($cards['pending']['accepted']);

        // Finishing alone is its own view; QC & ironing is never shown as still to make.
        $fin = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/size-summary?category=finishing")->assertOk();
        $this->assertSame(['L' => 1], array_column($fin->json('data.sizes.services.0.groups.0.standard.sizes'), 'pieces', 'size'));

        // The orders behind one number.
        $behind = $this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/size-summary?component=top&kind=standard&cut=".urlencode("Men's").'&size=M')->assertOk();
        $this->assertCount(2, $behind->json('data.orders_behind'));

        // Plain staff only see the orders assigned to them, the same as the Orders list.
        $finishing->update(['assigned_staff_id' => $this->staff->id]);
        $mine = $this->actingAs($this->staff)->getJson("/api/v1/stores/{$this->store->id}/size-summary")->assertOk();
        $this->assertSame(['L' => 1], array_column($mine->json('data.sizes.services.0.groups.0.standard.sizes'), 'pieces', 'size'));
        $this->assertStringNotContainsString('amount', json_encode($mine->json('data')));
    }

    public function test_the_order_page_opens_the_people_behind_one_number(): void
    {
        $job = $this->order();
        $this->people($job, [
            ['name' => 'Ana', 'cut' => "Men's", 'items' => [['pricing_id' => $this->set->id, 'standard_size' => 'M', 'standard_size_bottom' => 'Custom Fit', 'metrics' => ['waist' => '32']]]],
            ['name' => 'Ben', 'cut' => "Men's", 'items' => [['pricing_id' => $this->set->id, 'standard_size' => 'M', 'standard_size_bottom' => 'M']]],
        ]);
        $names = fn (string $query) => collect($this->actingAs($this->owner)->getJson("/api/v1/stores/{$this->store->id}/jobs/{$job->id}/roster?{$query}")->assertOk()->json('data'))->pluck('name')->all();

        $this->assertSame(['Ana'], $names('component=bottom&kind=measured'));
        $this->assertSame(['Ana', 'Ben'], $names('component=top&kind=standard&size=M'));
        $this->assertSame(['Ben'], $names('component=bottom&kind=standard&size=M'));
    }

    public function test_the_kind_of_a_piece_is_the_same_in_php_and_sql(): void
    {
        foreach ([['Custom Fit', 'custom', 'top'], ['Measure at shop', 'shop', 'both'], ['To be measured', 'standard', 'both'], [null, 'saved', 'top'], ['M', 'standard', 'top'], ['M', 'custom', 'both'], ['', 'standard', 'top']] as [$label, $method, $part]) {
            $sql = \DB::selectOne('SELECT '.SizeSummary::kindSql('?', '?', '?').' AS k', [$label, $label, $method, $label, $label, $method, $part, $method, $method, $method]);
            $this->assertSame(SizeSummary::kindOf($label, $method, $part), $sql->k, json_encode([$label, $method, $part]));
        }
    }
}
