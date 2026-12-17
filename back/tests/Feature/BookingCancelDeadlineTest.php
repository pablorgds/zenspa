<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BookingCancelDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-09-30 08:00:00';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::NOW);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function booking(User $user, string $startsAt, string $status = Booking::STATUS_PENDING): Booking
    {
        $start = Carbon::parse($startsAt);

        return Booking::create([
            'user_id' => $user->id,
            'service_id' => Service::factory()->create()->id,
            'professional_id' => Professional::factory()->create()->id,
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 100,
        ]);
    }

    private function cancel(User $user, Booking $booking)
    {
        return $this->actingAs($user)->postJson("/api/bookings/{$booking->id}/cancel");
    }

    public function test_cancelling_23_hours_59_minutes_ahead_is_refused(): void
    {
        $user = User::factory()->create();
        $booking = $this->booking($user, '2026-10-01 07:59');

        $this->cancel($user, $booking)->assertStatus(422)
            ->assertJsonPath('message', 'Cancelamento só é permitido com pelo menos 24 horas de antecedência.');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => Booking::STATUS_PENDING]);
    }

    public function test_cancelling_exactly_24_hours_ahead_is_accepted(): void
    {
        $user = User::factory()->create();
        $booking = $this->booking($user, '2026-10-01 08:00');

        $this->cancel($user, $booking)->assertOk()->assertJsonPath('status', Booking::STATUS_CANCELLED);
    }

    public function test_cancelling_a_booking_that_already_started_is_refused(): void
    {
        $user = User::factory()->create();
        $booking = $this->booking($user, '2026-09-30 07:00');

        $this->cancel($user, $booking)->assertStatus(422);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => Booking::STATUS_PENDING]);
    }

    public function test_cancelling_25_hours_ahead_is_accepted_for_pending_and_confirmed(): void
    {
        $user = User::factory()->create();

        foreach ([Booking::STATUS_PENDING, Booking::STATUS_CONFIRMED] as $status) {
            $booking = $this->booking($user, '2026-10-01 09:00', $status);

            $this->cancel($user, $booking)->assertOk()->assertJsonPath('status', Booking::STATUS_CANCELLED);
        }
    }

    public function test_the_hours_come_from_configuration_and_appear_in_the_message(): void
    {
        config()->set('booking.cancel_hours_ahead', 48);
        $user = User::factory()->create();
        $near = $this->booking($user, '2026-10-01 20:00'); // 36 h ahead
        $far = $this->booking($user, '2026-10-02 09:00'); // 49 h ahead

        $this->cancel($user, $near)->assertStatus(422)
            ->assertJsonPath('message', 'Cancelamento só é permitido com pelo menos 48 horas de antecedência.');
        $this->cancel($user, $far)->assertOk();
    }

    public function test_already_cancelled_and_completed_keep_their_messages_before_the_deadline(): void
    {
        $user = User::factory()->create();
        $cancelled = $this->booking($user, '2026-09-30 09:00', Booking::STATUS_CANCELLED);
        $completed = $this->booking($user, '2026-09-30 09:00', Booking::STATUS_COMPLETED);

        $this->cancel($user, $cancelled)->assertStatus(422)->assertJsonPath('message', 'Agendamento já está cancelado.');
        $this->cancel($user, $completed)->assertStatus(422)
            ->assertJsonPath('message', 'Não é possível cancelar um agendamento concluído.');
    }

    public function test_another_user_gets_403_before_the_deadline_and_a_guest_gets_401(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner, '2026-09-30 09:00');

        $this->cancel(User::factory()->create(), $booking)->assertForbidden();
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/bookings/{$booking->id}/cancel")->assertUnauthorized();
    }

    public function test_admin_cancels_an_hour_ahead_by_both_routes(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);
        $client = User::factory()->create();
        $first = $this->booking($client, '2026-09-30 09:00');
        $second = $this->booking($client, '2026-09-30 09:00');

        $this->actingAs($admin)->postJson("/api/admin/bookings/{$first->id}/cancel")->assertOk();
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$second->id}", ['status' => 'cancelado'])->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $first->id, 'status' => Booking::STATUS_CANCELLED]);
        $this->assertDatabaseHas('bookings', ['id' => $second->id, 'status' => Booking::STATUS_CANCELLED]);
    }
}
