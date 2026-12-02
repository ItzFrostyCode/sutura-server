<?php

namespace Tests\Feature\Api\V1;

use App\Models\CatalogItem;
use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Service;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The four ordering fixes approved after the post-defence audit (2026-12-01):
 *  1. The share paid when ordering is the configured one (50%, 70%, full, a design's own, a rush rule), from the server.
 *  2. Every measurement of the part is kept (top_length, pants_length, thigh, leg_opening, armhole, the ones added with
 *     "Add a measurement", the old "length"); other keys are left out; a bad value is refused; mixed garments the same.
 *  3. The four cuts (Men's, Ladies', Kids, Unisex) work for one person, each garment and each person; others are refused.
 *  4. The fabric follows the service: labor-only = the customer's own; "either" = the customer's pick with the shop's
 *     deduction; any other service = the shop's.
 */
class OrderCriticalFixesTest extends TestCase
{
    use RefreshDatabase;

    private User $customer;

    private Store $store;

    private PaymentMethod $gcash;

    protected function setUp(): void
    {
        parent::setUp();
        $ownerRole = Role::create(['name' => 'store_owner', 'description' => 'Owner']);
        $customerRole = Role::create(['name' => 'customer', 'description' => 'Customer']);
        $owner = User::factory()->create();
        $owner->roles()->attach($ownerRole);
        $this->customer = User::factory()->create();
        $this->customer->roles()->attach($customerRole);
        $this->store = Store::create([
            'owner_id' => $owner->id, 'name' => 'Fix Store', 'slug' => 'fix-store',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
            // The shop's own size chart (since 2026-12-02 sizes are only taken from a chart the shop set).
            'standard_size_chart' => ['unit' => 'in', 'rows' => array_map(fn ($s) => ['size' => $s, 'cut' => 'Unisex', 'values' => []], ['XS', 'S', 'M', 'L', 'XL', 'XXL'])],
        ]);
        StoreBranch::create([
            'store_id' => $this->store->id, 'name' => 'Main', 'slug' => 'fix-main', 'address' => '1 Test St', 'city' => 'Davao City',
            'is_main' => true, 'status' => 'active', 'verification_status' => 'verified',
        ]);
        $this->gcash = PaymentMethod::create(['store_id' => $this->store->id, 'kind' => 'gcash', 'name' => 'GCash', 'account_name' => 'Shop', 'account_number' => '09171234567']);
    }

    private function service(array $attrs = []): Service
    {
        return Service::create(array_merge([
            'store_id' => $this->store->id, 'name' => 'Polo', 'base_price' => 1000,
            'payment_policy' => 'deposit', 'payment_policy_percent' => 50,
        ], $attrs));
    }

    private function order(Service $service, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", array_merge([
            'service_id' => $service->id, 'contact_phone' => '09171234567', 'order_mode' => 'individual',
            'measure_area' => 'top', 'quantity' => 1, 'material_source' => 'store_supplied',
            'payment_method_id' => $this->gcash->id, 'payment_receipt' => 'receipts/r.png',
        ], $overrides));
    }

    private function policy(Service $service, array $params = []): array
    {
        return $this->actingAs($this->customer)
            ->getJson("/api/v1/stores/{$this->store->slug}/service-order/payment-policy?".http_build_query(['service_id' => $service->id] + $params))
            ->assertOk()->json('data');
    }

    private function paidNow(int $jobId): float
    {
        return (float) Payment::where('job_order_id', $jobId)->value('amount');
    }

    // 1. Deposit ────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_percent_paid_now_is_the_configured_one(): void
    {
        $half = $this->service();
        $gown = $this->service(['name' => 'Gown', 'payment_policy_percent' => 70]);
        $full = $this->service(['name' => 'Filipiniana', 'payment_policy' => 'full', 'payment_policy_percent' => null]);

        $this->assertSame(50, $this->policy($half)['deposit_percent']);
        $this->assertSame(70, $this->policy($gown)['deposit_percent'], 'Not a fixed 50%');
        $this->assertSame(100, $this->policy($full)['deposit_percent']);

        // The order asks for exactly that share (₱1,000 each).
        $this->assertSame(500.0, $this->paidNow($this->order($half, ['size' => 'M'])->assertStatus(201)->json('data.id')));
        $this->assertSame(700.0, $this->paidNow($this->order($gown, ['size' => 'M'])->assertStatus(201)->json('data.id')));
        $this->assertSame(1000.0, $this->paidNow($this->order($full, ['size' => 'M'])->assertStatus(201)->json('data.id')));
    }

    public function test_a_design_and_a_rush_rule_change_the_percent_the_same_way_on_both_sides(): void
    {
        $gown = $this->service(['name' => 'Gown', 'payment_policy_percent' => 70, 'rush_available' => true,
            'rush_fee_mode' => 'percent', 'rush_fee_percent' => 20]);
        $design = CatalogItem::create(['store_id' => $this->store->id, 'service_id' => $gown->id, 'name' => 'Ivory gown',
            'price' => 0, 'is_active' => true, 'payment_policy' => 'full']);

        // A design's own rule comes first.
        $this->assertSame(100, $this->policy($gown, ['catalog_item_id' => $design->id])['deposit_percent']);
        $this->assertSame(1000.0, $this->paidNow($this->order($gown, ['size' => 'M', 'catalog_item_id' => $design->id])->assertStatus(201)->json('data.id')));

        // No rush rule: a rush order pays the usual 70%, of the total with the 20% rush fee (₱1,200 → ₱840).
        $data = $this->policy($gown);
        $this->assertSame(70, $data['rush_deposit_percent']);
        $this->assertSame(840.0, $this->paidNow($this->order($gown, ['size' => 'M', 'rush_requested' => true])->assertStatus(201)->json('data.id')));

        // A rush rule of full payment: the whole ₱1,200.
        $gown->update(['rush_payment_policy' => 'full']);
        $this->assertSame(100, $this->policy($gown)['rush_deposit_percent']);
        $this->assertSame(70, $this->policy($gown)['deposit_percent'], 'The usual share is unchanged');
        $this->assertSame(1200.0, $this->paidNow($this->order($gown, ['size' => 'M', 'rush_requested' => true])->assertStatus(201)->json('data.id')));
    }

    // 2. Measurements ───────────────────────────────────────────────────────────────────────────────────────────

    public function test_every_measurement_of_the_part_is_kept_for_a_service_with_no_saved_config(): void
    {
        $service = $this->service();
        $top = $this->order($service, ['measurement_source' => 'own', 'individual_measurements' => [
            'unit' => 'in', 'chest' => '40', 'top_length' => '29', 'armhole' => '18', 'waist' => '32', 'length' => '28',
            'favorite_color' => 'blue',
        ]])->assertStatus(201);
        $m = JobOrder::findOrFail($top->json('data.id'))->custom_order_data['individual_measurements'];
        ksort($m);
        $this->assertSame(['armhole' => '18', 'chest' => '40', 'length' => '28', 'top_length' => '29', 'unit' => 'in', 'waist' => '32'], $m,
            'top_length, armhole and waist are kept; the old length stays as its own key; a non-measurement is left out');

        $bottom = $this->order($service, ['measure_area' => 'bottom', 'measurement_source' => 'own', 'individual_measurements' => [
            'unit' => 'cm', 'waist' => '81', 'pants_length' => '102', 'thigh' => '58', 'leg_opening' => '38', 'inseam' => '76',
        ]])->assertStatus(201);
        $m = JobOrder::findOrFail($bottom->json('data.id'))->custom_order_data['individual_measurements'];
        foreach (['pants_length' => '102', 'thigh' => '58', 'leg_opening' => '38', 'inseam' => '76'] as $key => $value) {
            $this->assertSame($value, $m[$key] ?? null, "$key is kept");
        }
        $this->assertSame('cm', $m['unit']);
    }

    public function test_a_configured_service_keeps_an_added_measurement_and_still_needs_its_required_ones(): void
    {
        $service = $this->service(['measurement_config' => [
            'profile' => 'top', 'fields' => ['chest' => 'required', 'top_length' => 'required'], 'sizing' => ['custom'], 'sleeve_styles' => [],
        ]]);
        // bicep is not in the config: the customer added it with "Add a measurement".
        $r = $this->order($service, ['measurement_source' => 'own', 'individual_measurements' => ['unit' => 'in', 'chest' => '40', 'top_length' => '29', 'bicep' => '13']])
            ->assertStatus(201);
        $this->assertSame('13', JobOrder::findOrFail($r->json('data.id'))->custom_order_data['individual_measurements']['bicep'] ?? null);

        $this->order($service, ['measurement_source' => 'own', 'individual_measurements' => ['unit' => 'in', 'chest' => '40']])
            ->assertStatus(422)->assertJsonValidationErrors('individual_measurements.top_length');
    }

    public function test_a_bad_measurement_value_is_refused_for_one_person_and_for_a_garment(): void
    {
        $service = $this->service();
        $this->order($service, ['measurement_source' => 'own', 'individual_measurements' => ['unit' => 'in', 'top_length' => 'abc']])
            ->assertStatus(422)->assertJsonValidationErrors('individual_measurements.top_length');
        $this->order($service, ['measurement_source' => 'own', 'individual_measurements' => ['unit' => 'in', 'chest' => '400']])
            ->assertStatus(422)->assertJsonValidationErrors('individual_measurements.chest');

        $this->order($service, ['measure_area' => null, 'quantity' => null, 'items' => [
            ['garment_part' => 'top', 'quantity' => 1, 'cut' => "Men's", 'sizing_method' => 'custom', 'metrics' => ['unit' => 'in', 'top_length' => 'abc']],
        ]])->assertStatus(422)->assertJsonValidationErrors('items.0.metrics.top_length');
    }

    public function test_a_mixed_order_keeps_the_same_measurements_as_a_single_one(): void
    {
        $service = $this->service();
        $r = $this->order($service, ['measure_area' => null, 'quantity' => null, 'items' => [
            ['garment_part' => 'top', 'quantity' => 1, 'cut' => "Men's", 'sizing_method' => 'custom',
                'metrics' => ['unit' => 'in', 'chest' => '40', 'top_length' => '29', 'armhole' => '18', 'favorite_color' => 'blue']],
            ['garment_part' => 'bottom', 'quantity' => 1, 'cut' => "Men's", 'sizing_method' => 'custom',
                'metrics' => ['unit' => 'in', 'waist' => '32', 'pants_length' => '40', 'thigh' => '23', 'leg_opening' => '15']],
        ]])->assertStatus(201);
        $items = JobOrderItem::where('job_order_id', $r->json('data.id'))->orderBy('sort_order')->get();
        $top = $items[0]->measurement_snapshot['metrics'];
        $bottom = $items[1]->measurement_snapshot['metrics'];
        $this->assertSame('29', $top['top_length'] ?? null);
        $this->assertSame('18', $top['armhole'] ?? null);
        $this->assertArrayNotHasKey('favorite_color', $top);
        foreach (['pants_length' => '40', 'thigh' => '23', 'leg_opening' => '15'] as $key => $value) {
            $this->assertSame($value, $bottom[$key] ?? null, "$key is kept on the bottom");
        }
    }

    // 3. Cut ────────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_the_four_cuts_work_for_one_person_and_each_garment_and_others_are_refused(): void
    {
        $service = $this->service();
        foreach (["Men's", "Ladies'", 'Kids', 'Unisex'] as $cut) {
            $r = $this->order($service, ['size' => 'M', 'cut' => $cut])->assertStatus(201);
            $this->assertSame($cut, JobOrder::findOrFail($r->json('data.id'))->custom_order_data['cut'] ?? null);
        }
        $this->order($service, ['size' => 'M', 'cut' => 'Boys'])->assertStatus(422)->assertJsonValidationErrors('cut');

        $line = ['garment_part' => 'top', 'quantity' => 1, 'sizing_method' => 'standard', 'standard_size' => 'M'];
        $r = $this->order($service, ['measure_area' => null, 'quantity' => null, 'items' => [$line + ['cut' => 'Unisex']]])->assertStatus(201);
        $this->assertSame('Unisex', JobOrderItem::where('job_order_id', $r->json('data.id'))->value('cut'));
        $this->order($service, ['measure_area' => null, 'quantity' => null, 'items' => [$line + ['cut' => 'Boys']]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.cut');
        $this->order($service, ['order_mode' => 'bulk', 'roster' => [['player_name' => 'Ana', 'size' => 'M', 'cut' => 'Boys']]])
            ->assertStatus(422)->assertJsonValidationErrors('roster.0.cut');
        $this->order($service, ['order_mode' => 'bulk', 'recipients' => [['name' => 'Ana', 'cut' => 'Boys']]])
            ->assertStatus(422)->assertJsonValidationErrors('recipients.0.cut');
    }

    // 4. Fabric ─────────────────────────────────────────────────────────────────────────────────────────────────

    public function test_a_labor_only_service_sews_the_customers_own_fabric_at_its_labor_price(): void
    {
        $labor = $this->service(['name' => 'Sewing With Your Own Fabric', 'base_price' => 350, 'capabilities' => ['labor_only', 'made_to_measure']]);
        $this->assertSame(['accepts_own' => true, 'own_required' => true, 'deduction' => 0.0], $labor->fabricRule());

        $r = $this->order($labor, ['size' => 'M', 'material_source' => 'customer_supplied', 'material_description' => 'Navy cotton, 3 m'])->assertStatus(201);
        $job = JobOrder::findOrFail($r->json('data.id'));
        $this->assertSame('customer_supplied', $job->material_source);
        $this->assertSame(350.0, (float) $job->total_amount, 'The labor price, with no deduction');
        $this->assertArrayNotHasKey('own_fabric_deduction', $job->custom_order_data);
        $this->assertSame('Navy cotton, 3 m', $job->custom_order_data['customer_fabric'] ?? null);

        $this->order($labor, ['size' => 'M', 'material_source' => 'store_supplied'])
            ->assertStatus(422)->assertJsonValidationErrors('material_source');
    }

    public function test_a_service_that_takes_either_fabric_takes_its_deduction_once_per_piece(): void
    {
        $polo = $this->service(['capabilities' => ['labor_only', 'made_to_measure'], 'own_fabric_deduction' => 200]);
        $this->assertSame(['accepts_own' => true, 'own_required' => false, 'deduction' => 200.0], $polo->fabricRule());

        $own = JobOrder::findOrFail($this->order($polo, ['size' => 'M', 'quantity' => 2, 'material_source' => 'customer_supplied'])->assertStatus(201)->json('data.id'));
        $this->assertSame(1600.0, (float) $own->total_amount, '2 × (1,000 − 200)');
        $this->assertSame('400.00', $own->custom_order_data['own_fabric_deduction']);

        $shop = JobOrder::findOrFail($this->order($polo, ['size' => 'M', 'quantity' => 2])->assertStatus(201)->json('data.id'));
        $this->assertSame(2000.0, (float) $shop->total_amount);
        $this->assertSame('store_supplied', $shop->material_source);
    }

    public function test_any_other_service_uses_the_shops_fabric(): void
    {
        $plain = $this->service();
        $this->assertSame(['accepts_own' => false, 'own_required' => false, 'deduction' => 0.0], $plain->fabricRule());
        $this->order($plain, ['size' => 'M', 'material_source' => 'customer_supplied'])
            ->assertStatus(422)->assertJsonValidationErrors('material_source');
        $r = $this->order($plain, ['size' => 'M'])->assertStatus(201);
        $this->assertSame('store_supplied', JobOrder::findOrFail($r->json('data.id'))->material_source);
    }
}
