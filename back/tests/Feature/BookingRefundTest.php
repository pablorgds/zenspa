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

class BookingRefundTest extends TestCase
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

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    /** A booking with its entrada, starting in 3 days unless told otherwise. */
    private function booking(User $owner, string $status = Booking::STATUS_PENDING, string $startsAt = '2026-10-03 10:00', ?float $paid = 190.00): Booking
    {
        $start = Carbon::parse($startsAt);
        $booking = Booking::create([
            'user_id' => $owner->id,
            'service_id' => Service::factory()->create(['price' => $paid ?? 100])->id,
            'professional_id' => Professional::factory()->create()->id,
            'date' => $start->toDateString(),
            'time' => $start->format('H:i'),
            'status' => $status,
            'payment_method' => 'pix',
            'price' => $paid ?? 100,
        ]);

        if ($paid !== null) {
            Transaction::create([
                'booking_id' => $booking->id,
                'amount' => $paid,
                'type' => 'entrada',
                'description' => "Agendamento #{$booking->id}",
            ]);
        }

        return $booking;
    }

    private function refunds(Booking $booking)
    {
        return Transaction::query()->where('booking_id', $booking->id)->where('type', 'estorno');
    }

    /** Each way a booking can be cancelled, as [label, callable(User $owner, Booking)]. */
    public static function cancelPaths(): array
    {
        return [
            'client cancel' => ['client'],
            'admin cancel route' => ['admin-route'],
            'admin PUT status' => ['admin-put'],
        ];
    }

    private function cancelBy(string $path, User $owner, Booking $booking): void
    {
        match ($path) {
            'client' => $this->actingAs($owner)->postJson("/api/bookings/{$booking->id}/cancel")->assertOk(),
            'admin-route' => $this->actingAs($this->admin())->postJson("/api/admin/bookings/{$booking->id}/cancel")->assertOk(),
            'admin-put' => $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$booking->id}", ['status' => 'cancelado'])->assertOk(),
        };
    }

    #[DataProvider('cancelPaths')]
    public function test_cancelling_creates_one_estorno_equal_to_the_entrada(string $path): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner);

        $this->cancelBy($path, $owner, $booking);

        $this->assertSame(1, $this->refunds($booking)->count());
        $refund = $this->refunds($booking)->first();
        $this->assertEqualsWithDelta(190.00, (float) $refund->amount, 0.001);
        $this->assertSame("Estorno do agendamento #{$booking->id}", $refund->description);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => Booking::STATUS_CANCELLED]);
    }

    public function test_the_estorno_copies_the_entrada_and_not_the_current_price(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner, paid: 190.00);
        $booking->service->update(['price' => 999]);
        $booking->update(['price' => 999]);

        $this->cancelBy('client', $owner, $booking);

        $this->assertEqualsWithDelta(190.00, (float) $this->refunds($booking)->first()->amount, 0.001);
    }

    public function test_admin_cancelling_a_completed_booking_refunds_it(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner, Booking::STATUS_COMPLETED);

        $this->cancelBy('admin-route', $owner, $booking);

        $this->assertSame(1, $this->refunds($booking)->count());
    }

    public function test_cancelling_twice_by_admin_does_not_refund_twice(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner);

        $this->cancelBy('admin-route', $owner, $booking);
        $this->cancelBy('admin-route', $owner, $booking);
        $this->cancelBy('admin-put', $owner, $booking);

        $this->assertSame(1, $this->refunds($booking)->count());
    }

    public function test_cancel_reactivate_cancel_refunds_only_once(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner);
        $admin = $this->admin();

        $this->cancelBy('admin-route', $owner, $booking);
        $this->actingAs($admin)->putJson("/api/admin/bookings/{$booking->id}", ['status' => 'pendente'])->assertOk();
        $this->cancelBy('admin-route', $owner, $booking);

        $this->assertSame(1, $this->refunds($booking)->count());
        $this->assertSame(1, Transaction::query()->where('booking_id', $booking->id)->where('type', 'entrada')->count());
    }

    #[DataProvider('cancelPaths')]
    public function test_a_booking_without_entrada_is_cancelled_with_no_estorno(string $path): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner, paid: null);

        $this->cancelBy($path, $owner, $booking);

        $this->assertSame(0, Transaction::query()->where('booking_id', $booking->id)->count());
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => Booking::STATUS_CANCELLED]);
    }

    public function test_refused_cancellations_create_no_estorno(): void
    {
        $owner = User::factory()->create();
        $late = $this->booking($owner, startsAt: '2026-09-30 09:00');
        $done = $this->booking($owner, Booking::STATUS_COMPLETED);
        $theirs = $this->booking(User::factory()->create());

        $this->actingAs($owner)->postJson("/api/bookings/{$late->id}/cancel")->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/bookings/{$done->id}/cancel")->assertStatus(422);
        $this->actingAs($owner)->postJson("/api/bookings/{$theirs->id}/cancel")->assertForbidden();

        $this->assertSame(0, Transaction::query()->where('type', 'estorno')->count());
    }

    public function test_client_cancelling_an_already_cancelled_booking_does_not_refund_again(): void
    {
        $owner = User::factory()->create();
        $booking = $this->booking($owner);
        $this->cancelBy('client', $owner, $booking);

        $this->actingAs($owner)->postJson("/api/bookings/{$booking->id}/cancel")->assertStatus(422);

        $this->assertSame(1, $this->refunds($booking)->count());
    }

    public function test_only_the_cancelled_booking_is_refunded(): void
    {
        $owner = User::factory()->create();
        $first = $this->booking($owner);
        $second = $this->booking($owner);

        $this->cancelBy('client', $owner, $first);

        $this->assertSame(1, $this->refunds($first)->count());
        $this->assertSame(0, $this->refunds($second)->count());
    }
}
