<?php

namespace Tests\Feature\Api\V1;

use App\Models\JobOrder;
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
 * User decisions 2026-11-30: the shop sets, per service (and design), what an online order pays when placed — full
 * payment or a 50% deposit — and a rush order its own rule; the customer does not choose. No weekly or monthly payments.
 * The customer can cancel their own online order within 1 day, before the shop starts on it.
 */
class OrderPaymentRulesTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $customer;

    private Store $store;

    private Service $service;

    private PaymentMethod $gcash;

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
            'owner_id' => $this->owner->id, 'name' => 'Pay Store', 'slug' => 'pay-store',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
        ]);
        StoreBranch::create([
            'store_id' => $this->store->id, 'name' => 'Main', 'slug' => 'pay-main', 'address' => '1 Test St', 'city' => 'Davao City',
            'is_main' => true, 'status' => 'active', 'verification_status' => 'verified',
        ]);
        $this->service = Service::create([
            'store_id' => $this->store->id, 'name' => 'Polo', 'base_price' => 1000,
            'payment_policy' => 'deposit', 'payment_policy_percent' => 50,
            'rush_available' => true, 'rush_fee_mode' => 'percent', 'rush_fee_percent' => 20, 'rush_payment_policy' => 'full',
        ]);
        $this->gcash = PaymentMethod::create(['store_id' => $this->store->id, 'kind' => 'gcash', 'name' => 'GCash', 'account_name' => 'Shop', 'account_number' => '09171234567']);
    }

    private function order(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->customer)->postJson("/api/v1/stores/{$this->store->slug}/service-orders", array_merge([
            'service_id' => $this->service->id, 'contact_phone' => '09171234567', 'order_mode' => 'individual',
            'measure_area' => 'top', 'size' => 'M', 'quantity' => 1, 'material_source' => 'store_supplied',
            'payment_method_id' => $this->gcash->id, 'payment_receipt' => 'receipts/r.png',
        ], $overrides));
    }

    public function test_the_shop_rule_decides_what_is_paid_not_the_customer(): void
    {
        // The customer asks to pay in full; the service says a 50% deposit: the deposit is what is recorded.
        $job = JobOrder::findOrFail($this->order(['payment_term' => 'full'])->assertCreated()->json('data.id'));
        $this->assertEquals(500.0, (float) Payment::where('job_order_id', $job->id)->sum('amount'));
        $this->assertSame('deposit', $job->payment_policy);

        // A full-payment service: the whole price, whatever the customer sends.
        $this->service->update(['payment_policy' => 'full', 'payment_policy_percent' => null]);
        $job2 = JobOrder::findOrFail($this->order(['payment_term' => 'downpayment'])->assertCreated()->json('data.id'));
        $this->assertEquals(1000.0, (float) Payment::where('job_order_id', $job2->id)->sum('amount'));
    }

    public function test_a_rush_order_pays_by_the_services_rush_rule(): void
    {
        $job = JobOrder::findOrFail($this->order(['rush_requested' => true])->assertCreated()->json('data.id'));
        $this->assertTrue((bool) $job->is_rush);
        $this->assertSame('full', $job->payment_policy, 'Rush is set to full payment on this service');
        $this->assertEquals((float) $job->total_amount, (float) Payment::where('job_order_id', $job->id)->sum('amount'));

        $this->actingAs($this->customer)->getJson("/api/v1/stores/{$this->store->slug}/service-order/payment-policy?service_id={$this->service->id}")
            ->assertOk()->assertJsonPath('data.payment_policy', 'deposit')->assertJsonPath('data.rush_payment_policy', 'full');
    }

    public function test_the_customer_can_cancel_within_one_day_before_work_starts(): void
    {
        $id = $this->order()->assertCreated()->json('data.id');
        $this->actingAs($this->customer)->getJson("/api/v1/my-orders/{$id}")->assertOk()->assertJsonPath('data.self_cancel_until', fn ($v) => $v !== null);

        // Someone else's order is not theirs to cancel.
        $other = User::factory()->create();
        $this->actingAs($other)->postJson("/api/v1/my-orders/{$id}/cancel")->assertNotFound();

        $this->actingAs($this->customer)->postJson("/api/v1/my-orders/{$id}/cancel")->assertOk();
        $job = JobOrder::findOrFail($id);
        $this->assertSame('cancelled', $job->status);
        $this->assertTrue($job->custom_order_data['cancellation']['by_customer']);
        $this->assertTrue($this->owner->notifications()->get()->contains(fn ($n) => str_contains(json_encode($n->data), 'cancelled order')), 'The shop owner is told');
    }

    public function test_after_one_day_or_once_work_started_only_the_shop_can_cancel(): void
    {
        $late = $this->order()->assertCreated()->json('data.id');
        $this->travel(25)->hours();
        $this->actingAs($this->customer)->postJson("/api/v1/my-orders/{$late}/cancel")->assertStatus(422);
        $this->assertSame('pending', JobOrder::findOrFail($late)->status);
        $this->travelBack();

        $started = $this->order()->assertCreated()->json('data.id');
        JobOrder::whereKey($started)->update(['status' => 'cutting', 'production_started_at' => now()]);
        $this->actingAs($this->customer)->postJson("/api/v1/my-orders/{$started}/cancel")->assertStatus(422);
    }
}
