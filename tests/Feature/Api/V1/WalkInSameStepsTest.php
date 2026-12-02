<?php

namespace Tests\Feature\Api\V1;

use App\Models\JobOrder;
use App\Models\JobOrderItem;
use App\Models\Measurement;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServicePricing;
use App\Models\Store;
use App\Models\StoreBranch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The counter's new job order uses the online order's steps (2026-12-01) and sends what the order page reads to the
 * shop's own endpoint (POST /stores/{id}/jobs). These are the payloads WalkInOrder builds (walkInSubmit.ts).
 */
class WalkInSameStepsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private Store $store;

    private Service $service;

    private ServicePricing $option;

    protected function setUp(): void
    {
        parent::setUp();
        $ownerRole = Role::create(['name' => 'store_owner', 'description' => 'Owner']);
        $customerRole = Role::create(['name' => 'customer', 'description' => 'Customer']);
        $this->owner = User::factory()->create();
        $this->owner->roles()->attach($ownerRole);
        $this->customer = User::factory()->create();
        $this->customer->roles()->attach($customerRole);
        $this->store = Store::create([
            'owner_id' => $this->owner->id, 'name' => 'Counter Shop', 'slug' => 'counter-shop',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
            // The shop's own size chart (since 2026-12-02 sizes are only taken from a chart the shop set).
            'standard_size_chart' => ['unit' => 'in', 'rows' => array_map(fn ($s) => ['size' => $s, 'cut' => 'Unisex', 'values' => []], ['XS', 'S', 'M', 'L', 'XL', 'XXL'])],
        ]);
        StoreBranch::create([
            'store_id' => $this->store->id, 'name' => 'Main', 'slug' => 'counter-main', 'address' => '1 Test St', 'city' => 'Davao City',
            'is_main' => true, 'status' => 'active', 'verification_status' => 'verified',
        ]);
        $this->service = Service::create(['store_id' => $this->store->id, 'name' => 'Barong', 'base_price' => 1500]);
        $this->option = ServicePricing::create(['service_id' => $this->service->id, 'label' => 'Jusi barong', 'amount' => 2800]);
    }

    private function walkIn(array $extra): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->owner)->postJson("/api/v1/stores/{$this->store->id}/jobs", array_merge([
            'intake_channel' => 'walk_in', 'fulfillment_type' => 'pickup', 'customer_id' => $this->customer->id,
            'service_id' => $this->service->id, 'pricing_id' => $this->option->id, 'quantity' => 1,
            'total_amount' => '2800.00', 'discount_amount' => 0, 'balance' => '1400.00', 'payment_method' => 'cash',
            'due_date' => now()->addDays(10)->toDateString(), 'material_source' => 'store_supplied', 'is_rush' => false, 'rush_fee' => 0,
        ], $extra));
    }

    public function test_one_person_by_chart_size_keeps_the_cut_size_and_the_deposit_paid_now(): void
    {
        $r = $this->walkIn(['custom_order_data' => [
            'cut' => 'Unisex', 'measurement_source' => 'standard', 'measure_area' => 'top', 'standard_size' => 'M',
            'option' => 'Jusi barong', 'add_ons' => 'Lining (+₱200.00 each)', 'add_on_items' => [['label' => 'Lining', 'amount' => 200]],
        ]])->assertStatus(201);
        $job = JobOrder::findOrFail($r->json('data.id'));
        $this->assertSame('walk_in', $job->intake_channel);
        $this->assertSame('Unisex', $job->custom_order_data['cut']);
        $this->assertSame('M', $job->custom_order_data['standard_size']);
        $this->assertSame('Jusi barong', $job->custom_order_data['option']);
        $this->assertSame(1400.0, (float) $job->balance);
        $pay = Payment::where('job_order_id', $job->id)->firstOrFail();
        $this->assertSame(1400.0, (float) $pay->amount, 'The deposit taken at the counter');
        $this->assertNotNull($pay->verified_at, 'Money in hand counts at once');
    }

    public function test_one_person_with_typed_measurements_gets_a_profile(): void
    {
        $r = $this->walkIn(['custom_order_data' => [
            'cut' => "Men's", 'measurement_source' => 'own', 'measure_area' => 'top',
            'individual_measurements' => ['unit' => 'in', 'chest' => '40', 'top_length' => '29', 'sleeve' => '24'],
        ]])->assertStatus(201);
        $job = JobOrder::findOrFail($r->json('data.id'));
        $this->assertSame('29', $job->custom_order_data['individual_measurements']['top_length']);
        $this->assertNotNull($job->measurement_id, 'The typed measurements become the customer\'s profile');
        $this->assertTrue(Measurement::where('customer_id', $this->customer->id)->where('profile_name', 'Body measurements')->exists());
    }

    public function test_several_garments_go_as_items(): void
    {
        $r = $this->walkIn(['quantity' => 2, 'total_amount' => '5600.00', 'balance' => '5600.00', 'payment_method' => null, 'items' => [
            ['pricing_id' => $this->option->id, 'garment_part' => 'top', 'quantity' => 1, 'cut' => "Men's", 'sizing_method' => 'standard', 'standard_size' => 'L'],
            ['pricing_id' => $this->option->id, 'garment_part' => 'top', 'quantity' => 1, 'cut' => "Ladies'", 'sizing_method' => 'custom', 'standard_size' => 'Custom Fit',
                'metrics' => ['unit' => 'in', 'chest' => '36', 'top_length' => '26'], 'wearer_name' => 'Ana'],
        ]])->assertStatus(201);
        $items = JobOrderItem::where('job_order_id', $r->json('data.id'))->orderBy('sort_order')->get();
        $this->assertCount(2, $items);
        $this->assertSame('L', $items[0]->standard_size);
        $this->assertSame('26', $items[1]->measurement_snapshot['metrics']['top_length'] ?? null);
        $this->assertSame(0, Payment::where('job_order_id', $r->json('data.id'))->count(), 'Nothing paid now: no payment');
    }
}
