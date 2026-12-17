<?php

namespace Tests\Feature;

use App\Models\Availability;
use App\Models\Booking;
use App\Models\Professional;
use App\Models\ProfessionalBlock;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BlockReactivationTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-05'; // a Monday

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

    private function pro(): Professional
    {
        $pro = Professional::factory()->create();
        Availability::create([
            'professional_id' => $pro->id,
            'day_of_week' => '1',
            'start_time' => '09:00:00',
            'end_time' => '18:00:00',
            'slot_duration' => 60,
        ]);

        return $pro;
    }

    private function booking(Professional $pro, string $time, string $status): Booking
    {
        return Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => Service::factory()->create(['duration_minutes' => 60])->id,
            'professional_id' => $pro->id,
            'date' => self::DAY,
            'time' => $time,
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 100,
        ]);
    }

    private function block(Professional $pro, string $from, string $to): void
    {
        ProfessionalBlock::create(['professional_id' => $pro->id, 'starts_at' => $from, 'ends_at' => $to]);
    }

    public static function occupyingStatuses(): array
    {
        return [['pendente'], ['confirmado'], ['concluído']];
    }

    #[DataProvider('occupyingStatuses')]
    public function test_reactivating_a_cancelled_booking_inside_a_block_is_refused(string $status): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '13:00', Booking::STATUS_CANCELLED);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$booking->id}", ['status' => $status])
            ->assertStatus(422)->assertJsonPath('message', 'Horário bloqueado pelo profissional.');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => Booking::STATUS_CANCELLED]);
    }

    public function test_reactivating_over_another_active_booking_is_refused(): void
    {
        $pro = $this->pro();
        $cancelled = $this->booking($pro, '10:00', Booking::STATUS_CANCELLED);
        $this->booking($pro, '10:00', Booking::STATUS_CONFIRMED);

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$cancelled->id}", ['status' => 'pendente'])
            ->assertStatus(422)->assertJsonPath('message', 'Horário já reservado.');

        $this->assertDatabaseHas('bookings', ['id' => $cancelled->id, 'status' => Booking::STATUS_CANCELLED]);
    }

    public function test_reactivating_a_free_interval_is_accepted(): void
    {
        $pro = $this->pro();
        $cancelled = $this->booking($pro, '10:00', Booking::STATUS_CANCELLED);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$cancelled->id}", ['status' => 'confirmado'])
            ->assertOk()->assertJsonPath('status', 'confirmado');
        $this->assertDatabaseHas('bookings', ['id' => $cancelled->id, 'status' => 'confirmado']);
    }

    public function test_reactivating_does_not_require_the_grid_window_to_still_exist(): void
    {
        $pro = $this->pro();
        $cancelled = $this->booking($pro, '20:00', Booking::STATUS_CANCELLED);

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$cancelled->id}", ['status' => 'pendente'])
            ->assertOk();
    }

    public function test_keeping_a_cancelled_booking_cancelled_inside_a_block_is_accepted(): void
    {
        $pro = $this->pro();
        $cancelled = $this->booking($pro, '13:00', Booking::STATUS_CANCELLED);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$cancelled->id}", ['status' => 'cancelado'])
            ->assertOk();
    }

    public function test_confirming_a_pending_booking_beside_a_later_block_is_accepted(): void
    {
        $pro = $this->pro();
        $pending = $this->booking($pro, '10:00', Booking::STATUS_PENDING);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$pending->id}", ['status' => 'confirmado'])
            ->assertOk()->assertJsonPath('status', 'confirmado');
    }
}
