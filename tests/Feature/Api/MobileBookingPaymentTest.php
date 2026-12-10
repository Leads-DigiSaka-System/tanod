<?php

namespace Tests\Feature\Api;

use App\Events\BookingCreated;
use App\Models\Booking;
use App\Models\Tractor;
use App\Models\TractorDistribution;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class MobileBookingPaymentTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('super-admin');
        Role::findOrCreate('sub-admin');
        Role::findOrCreate('farmer');
        Role::findOrCreate('fca');
    }

    public function test_a_signup_declaration_does_not_grant_no_fee_booking(): void
    {
        $farmer = User::factory()->create([
            'is_active' => true,
            'declared_association_member' => true,
            'declared_association_name' => 'Sample Irrigators Association',
            'declared_da_rcef_tractor_recipient' => true,
        ]);
        $farmer->assignRole('farmer');
        $tractor = Tractor::create(['no_plate' => 'TR-001']);
        Sanctum::actingAs($farmer);

        $data = [
            'tractor_id' => $tractor->id,
            'booking_date' => now()->addDay()->toDateString(),
            'purpose' => 'Land preparation',
        ];

        $this->postJson('/api/v1/bookings', $data + ['payment_type' => Booking::ASSOCIATION_NO_FEE])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_type');

        Event::fake([BookingCreated::class]);
        $this->postJson('/api/v1/bookings', $data + ['payment_type' => Booking::PAYMENT_REQUIRED])
            ->assertCreated()
            ->assertJsonPath('data.payment_type', Booking::PAYMENT_REQUIRED);
        $this->postJson('/api/v1/bookings', $data)
            ->assertCreated()
            ->assertJsonPath('data.payment_type', null);
    }

    public function test_verified_association_booking_is_free_and_cannot_switch_to_an_unrelated_tractor(): void
    {
        $association = User::factory()->create(['is_active' => true]);
        $association->assignRole('fca');
        $farmer = User::factory()->create(['is_active' => true, 'fca_id' => $association->id]);
        $farmer->assignRole('farmer');
        $tractor = Tractor::create(['no_plate' => 'TR-002']);
        $otherTractor = Tractor::create(['no_plate' => 'TR-003']);
        TractorDistribution::create([
            'tractor_id' => $tractor->id,
            'distributed_to' => $association->id,
            'distributed_by' => $association->id,
            'distribution_date' => now()->toDateString(),
            'status' => 'distributed',
        ]);

        Sanctum::actingAs($farmer);
        Event::fake([BookingCreated::class]);

        $response = $this->postJson('/api/v1/bookings', [
            'tractor_id' => $tractor->id,
            'booking_date' => now()->addDay()->toDateString(),
            'purpose' => 'Land preparation',
            'payment_type' => Booking::ASSOCIATION_NO_FEE,
            'cost' => 999,
        ])->assertCreated()
            ->assertJsonPath('data.payment_type', Booking::ASSOCIATION_NO_FEE);

        $booking = Booking::findOrFail($response->json('data.id'));
        $this->assertSame(0.0, $booking->cost);

        $this->putJson("/api/v1/bookings/{$booking->id}", ['tractor_id' => $otherTractor->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_type');

        $this->assertEquals($tractor->id, $booking->refresh()->tractor_id);
    }
}
