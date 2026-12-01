<?php

namespace Tests\Feature\Api\V1;

use App\Models\Measurement;
use App\Models\Store;
use App\Models\User;
use App\Support\JobMeasurementSync;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * One "Body measurements" profile per person (2026-11-30): the body numbers (chest, waist, neck, shoulders…) are the
 * same for every garment, so they are kept once; lengths stay in each garment's profile. Customers measured before
 * this get one made from their garment profiles, newest number first.
 */
class BodyMeasurementProfileTest extends TestCase
{
    use RefreshDatabase;

    private Store $store;

    private User $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->create();
        $this->customer = User::factory()->create();
        $this->store = Store::create([
            'owner_id' => $owner->id, 'name' => 'Body Shop', 'slug' => 'body-shop',
            'address' => '1 Test St', 'city' => 'Davao', 'province' => 'Davao del Sur', 'status' => 'approved',
        ]);
    }

    private function body(string $name = JobMeasurementSync::BODY_PROFILE): ?Measurement
    {
        return Measurement::where('customer_id', $this->customer->id)->where('profile_name', $name)->whereNull('superseded_at')->first();
    }

    public function test_body_profile_keeps_body_numbers_only_and_versions_on_change(): void
    {
        JobMeasurementSync::updateBodyProfile($this->store, $this->customer->id, '', ['chest' => '40', 'neck' => '15.5', 'length' => '29', 'sleeve' => '24'], 'in', 'customer', 'first');
        $v1 = $this->body();
        $this->assertNotNull($v1);
        $this->assertSame(['chest' => '40', 'neck' => '15.5', 'unit' => 'in', 'garment' => 'body'], $v1->metrics, 'Lengths stay with the garment');

        // Same numbers: no new version.
        JobMeasurementSync::updateBodyProfile($this->store, $this->customer->id, '', ['chest' => '40'], 'in', 'customer', 'same');
        $this->assertSame($v1->id, $this->body()->id);

        // A new waist and a new chest: next version, neck kept.
        JobMeasurementSync::updateBodyProfile($this->store, $this->customer->id, '', ['chest' => '41', 'waist' => '32', 'inseam' => '30'], 'in', 'customer', 'bottom');
        $v2 = $this->body();
        $this->assertSame(2, $v2->version);
        $this->assertSame(['chest' => '41', 'neck' => '15.5', 'waist' => '32', 'unit' => 'in', 'garment' => 'body'], $v2->metrics);

        // Measured in cm: the kept numbers are converted, not mixed.
        JobMeasurementSync::updateBodyProfile($this->store, $this->customer->id, '', ['hips' => '100'], 'cm', 'customer', 'cm');
        $this->assertSame(['chest' => '104.1', 'neck' => '39.4', 'waist' => '81.3', 'hips' => '100', 'unit' => 'cm', 'garment' => 'body'], $this->body()->metrics);

        // Someone the customer orders for gets their own.
        JobMeasurementSync::updateBodyProfile($this->store, $this->customer->id, 'Ana', ['chest' => '34'], 'in', 'customer', 'ana');
        $this->assertSame('34', $this->body('Ana — Body measurements')->metrics['chest']);
        $this->assertSame('104.1', $this->body()->metrics['chest'], "Ana's numbers never touch the customer's");
    }

    public function test_existing_garment_profiles_make_one_body_profile_once(): void
    {
        $make = fn (string $name, array $metrics, string $at) => Measurement::forceCreate([
            'store_id' => $this->store->id, 'customer_id' => $this->customer->id, 'source' => 'customer', 'profile_name' => $name,
            'version' => 1, 'status' => 'finalized', 'metrics' => $metrics, 'photo_urls' => [], 'created_at' => $at, 'updated_at' => $at,
        ]);
        $make('Barong Profile', ['chest' => '40', 'neck' => '15.5', 'length' => '29', '_unit' => 'in'], '2026-11-01 10:00:00');
        $make('Slacks Profile', ['waist' => '32', 'hips' => '38', 'inseam' => '30', 'chest' => '42', '_unit' => 'in'], '2026-11-20 10:00:00');

        JobMeasurementSync::ensureBodyProfiles($this->store, $this->customer->id);
        $body = $this->body();
        $this->assertSame(['chest' => '42', 'neck' => '15.5', 'waist' => '32', 'hips' => '38', 'unit' => 'in', 'garment' => 'body'], $body->metrics, 'Newest number wins');

        JobMeasurementSync::ensureBodyProfiles($this->store, $this->customer->id);
        $this->assertSame(1, Measurement::where('profile_name', JobMeasurementSync::BODY_PROFILE)->count(), 'Made once');
    }
}
