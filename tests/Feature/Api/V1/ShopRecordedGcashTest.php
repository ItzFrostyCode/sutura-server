<?php

namespace Tests\Feature\Api\V1;

use App\Models\JobOrder;
use App\Models\Payment;
use App\Models\Role;
use App\Models\Service;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A GCash payment the owner or a branch manager records on the Financials tab counts at once (2026-12-01): they are
 * the one who would verify it, and the receipt is right in front of them. A customer's own "send payment" still waits.
 */
class ShopRecordedGcashTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_recorded_gcash_counts_at_once_and_keeps_the_receipt(): void
    {
        $owner = User::factory()->create();
        $owner->roles()->attach(Role::create(['name' => 'store_owner', 'description' => 'Owner']));
        $store = Store::create([
            'owner_id' => $owner->id, 'name' => 'Pay Shop', 'slug' => 'pay-shop',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
        ]);
        $service = Service::create(['store_id' => $store->id, 'name' => 'Barong', 'base_price' => 2000]);
        $customer = User::factory()->create();
        $job = JobOrder::create([
            'store_id' => $store->id, 'customer_id' => $customer->id, 'service_id' => $service->id, 'order_number' => 'ORD-9001',
            'total_amount' => 2000, 'balance' => 2000, 'payment_status' => 'unpaid', 'status' => 'pending',
        ]);

        $this->actingAs($owner)->postJson("/api/v1/stores/{$store->id}/jobs/{$job->id}/pay", [
            'amount' => 1000, 'payment_method' => 'gcash', 'reference' => '2045667982375', 'receipt_path' => 'stores/1/receipts/r.png',
        ])->assertOk()->assertJsonPath('message', 'GCash payment saved.');

        $job->refresh();
        $this->assertSame(1000.0, (float) $job->balance);
        $this->assertSame('partial', $job->payment_status);
        $pay = Payment::where('job_order_id', $job->id)->firstOrFail();
        $this->assertNotNull($pay->verified_at);
        $this->assertSame($owner->id, $pay->verified_by);
        $this->assertSame('stores/1/receipts/r.png', $pay->receipt_path);
    }
}
