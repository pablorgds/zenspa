<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProfessionalBookingUpdateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 08:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function professionalUser(string $name = 'Ana'): array
    {
        $user = User::factory()->create();
        $pro = Professional::factory()->create(['name' => $name]);
        $pro->user_id = $user->id;
        $pro->save();

        return [$user, $pro];
    }

    /** A booking with its entrada of 190.00. Starts in 3 days unless told otherwise. */
    private function booking(Professional $pro, string $status = Booking::STATUS_CONFIRMED, string $startsAt = '2026-10-03 10:00'): Booking
    {
        $start = Carbon::parse($startsAt);
        $booking = Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => Service::factory()->create(['price' => 190])->id,
            'professional_id' => $pro->id,
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 190,
        ]);
        Transaction::create(['booking_id' => $booking->id, 'amount' => 190, 'type' => 'entrada', 'description' => 'x']);

        return $booking;
    }

    private function patchBooking(User $user, Booking $booking, array $body)
    {
        return $this->actingAs($user)->patchJson("/api/professional/bookings/{$booking->id}", $body);
    }

    private function refunds(Booking $booking): int
    {
        return Transaction::query()->where('booking_id', $booking->id)->where('type', 'estorno')->count();
    }

    public function test_concluding_a_confirmed_booking_works_at_any_time_and_never_touches_the_cash(): void
    {
        [$user, $pro] = $this->professionalUser();
        $future = $this->booking($pro, startsAt: '2026-10-03 10:00');
        $past = $this->booking($pro, startsAt: '2026-09-29 10:00');

        $this->patchBooking($user, $future, ['status' => 'concluído'])->assertOk()->assertJsonPath('status', 'concluído');
        $this->patchBooking($user, $past, ['status' => 'concluído'])->assertOk()->assertJsonPath('status', 'concluído');

        $this->assertDatabaseHas('bookings', ['id' => $future->id, 'status' => 'concluído']);
        $this->assertSame(0, Transaction::query()->where('type', 'estorno')->count());
    }

    #[DataProvider('invalidTransitions')]
    public function test_forbidden_transitions_are_422_and_change_nothing(string $from, string $to): void
    {
        [$user, $pro] = $this->professionalUser();
        $booking = $this->booking($pro, $from);

        $this->patchBooking($user, $booking, ['status' => $to])->assertStatus(422);

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => $from]);
        $this->assertSame(0, $this->refunds($booking));
    }

    public static function invalidTransitions(): array
    {
        return [
            'pending to concluded' => ['pendente', 'concluído'],
            'concluded to concluded' => ['concluído', 'concluído'],
            'concluded to cancelled' => ['concluído', 'cancelado'],
            'cancelled to concluded' => ['cancelado', 'concluído'],
            'cancelled to cancelled' => ['cancelado', 'cancelado'],
            'confirmed to confirmed' => ['confirmado', 'confirmado'],
            'pending to confirmed' => ['pendente', 'confirmado'],
            'confirmed to pending' => ['confirmado', 'pendente'],
            'confirmed to nonsense' => ['confirmado', 'qualquer'],
        ];
    }

    public function test_a_missing_status_is_422(): void
    {
        [$user, $pro] = $this->professionalUser();
        $booking = $this->booking($pro);

        $this->patchBooking($user, $booking, [])->assertStatus(422);
    }

    public function test_cancelling_pending_and_confirmed_refunds_once_with_no_time_limit(): void
    {
        [$user, $pro] = $this->professionalUser();
        $soon = $this->booking($pro, Booking::STATUS_PENDING, '2026-09-30 09:00');
        $started = $this->booking($pro, Booking::STATUS_CONFIRMED, '2026-09-29 10:00');

        $this->patchBooking($user, $soon, ['status' => 'cancelado'])->assertOk()->assertJsonPath('status', 'cancelado');
        $this->patchBooking($user, $started, ['status' => 'cancelado'])->assertOk()->assertJsonPath('status', 'cancelado');

        foreach ([$soon, $started] as $booking) {
            $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelado']);
            $this->assertSame(1, $this->refunds($booking));
            $this->assertEqualsWithDelta(190.0, (float) Transaction::query()->where('booking_id', $booking->id)->where('type', 'estorno')->value('amount'), 0.001);
        }
    }

    public function test_cancelling_twice_does_not_refund_twice(): void
    {
        [$user, $pro] = $this->professionalUser();
        $booking = $this->booking($pro);

        $this->patchBooking($user, $booking, ['status' => 'cancelado'])->assertOk();
        $this->patchBooking($user, $booking, ['status' => 'cancelado'])->assertStatus(422);

        $this->assertSame(1, $this->refunds($booking));
    }

    public function test_a_booking_of_another_professional_is_403_and_unchanged(): void
    {
        [$user] = $this->professionalUser();
        [, $other] = $this->professionalUser('Bruno');
        $theirs = $this->booking($other);

        $this->patchBooking($user, $theirs, ['status' => 'concluído'])->assertForbidden();
        $this->patchBooking($user, $theirs, ['status' => 'cancelado'])->assertForbidden();
        // the owner check comes before the body is read
        $this->patchBooking($user, $theirs, ['status' => 'nonsense'])->assertForbidden();

        $this->assertDatabaseHas('bookings', ['id' => $theirs->id, 'status' => 'confirmado']);
        $this->assertSame(0, $this->refunds($theirs));
    }

    public function test_a_missing_booking_is_404(): void
    {
        [$user] = $this->professionalUser();

        $this->actingAs($user)->patchJson('/api/professional/bookings/999999', ['status' => 'concluído'])->assertNotFound();
    }

    public function test_guests_get_401_and_users_without_link_get_403(): void
    {
        [, $pro] = $this->professionalUser();
        $booking = $this->booking($pro);

        $this->patchJson("/api/professional/bookings/{$booking->id}", ['status' => 'concluído'])->assertUnauthorized();
        $this->patchBooking(User::factory()->create(), $booking, ['status' => 'concluído'])->assertForbidden();
        $this->patchBooking(User::factory()->create(['is_admin' => true]), $booking, ['status' => 'concluído'])->assertForbidden();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'confirmado']);
    }

    public function test_every_field_but_status_is_ignored(): void
    {
        [$user, $pro] = $this->professionalUser();
        [, $other] = $this->professionalUser('Bruno');
        $booking = $this->booking($pro);
        $otherService = Service::factory()->create();

        $this->patchBooking($user, $booking, [
            'status' => 'concluído',
            'price' => 1,
            'service_id' => $otherService->id,
            'professional_id' => $other->id,
            'user_id' => $user->id,
            'date' => '2030-01-01',
            'time' => '23:00',
            'payment_method' => 'dinheiro',
        ])->assertOk();

        $fresh = $booking->fresh();
        $this->assertEquals(190, $fresh->price);
        $this->assertSame($booking->service_id, $fresh->service_id);
        $this->assertSame($pro->id, $fresh->professional_id);
        $this->assertNotSame($user->id, $fresh->user_id);
        $this->assertSame('2026-10-03', Carbon::parse($fresh->date)->toDateString());
        $this->assertSame('10:00', Carbon::parse($fresh->time)->format('H:i'));
        $this->assertSame('pix', $fresh->payment_method);
    }

    public function test_the_answer_carries_only_the_allowed_fields(): void
    {
        [$user, $pro] = $this->professionalUser();
        $booking = $this->booking($pro);

        $row = $this->patchBooking($user, $booking, ['status' => 'concluído'])->assertOk()->json();

        $this->assertEqualsCanonicalizing(['id', 'time', 'status', 'client_name', 'client_email', 'service_name'], array_keys($row));
    }

    public function test_the_admin_can_still_cancel_a_concluded_booking_by_the_admin_route(): void
    {
        [$user, $pro] = $this->professionalUser();
        $booking = $this->booking($pro);
        $this->patchBooking($user, $booking, ['status' => 'concluído'])->assertOk();

        $this->actingAs(User::factory()->create(['is_admin' => true]))
            ->postJson("/api/admin/bookings/{$booking->id}/cancel")->assertOk();

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => 'cancelado']);
        $this->assertSame(1, $this->refunds($booking));
    }
}
