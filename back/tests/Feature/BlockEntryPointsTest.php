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
use Tests\TestCase;

class BlockEntryPointsTest extends TestCase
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

    private function block(Professional $pro, string $from, string $to, ?string $reason = null): ProfessionalBlock
    {
        return ProfessionalBlock::create([
            'professional_id' => $pro->id,
            'starts_at' => $from,
            'ends_at' => $to,
            'reason' => $reason,
        ]);
    }

    private function booking(Professional $pro, string $time, string $status, ?Service $service = null): Booking
    {
        return Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => ($service ?? Service::factory()->create(['duration_minutes' => 60]))->id,
            'professional_id' => $pro->id,
            'date' => self::DAY,
            'time' => $time,
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 100,
        ]);
    }

    public function test_admin_post_inside_a_block_is_refused_and_inserts_nothing(): void
    {
        $pro = $this->pro();
        $service = Service::factory()->create(['duration_minutes' => 60]);
        $client = User::factory()->create();
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->postJson('/api/admin/bookings', [
            'user_id' => $client->id,
            'service_id' => $service->id,
            'professional_id' => $pro->id,
            'date' => self::DAY,
            'time' => '13:00',
            'payment_method' => 'dinheiro',
            'status' => 'pendente',
        ])->assertStatus(422)->assertJsonPath('message', 'Horário bloqueado pelo profissional.');

        $this->assertDatabaseCount('bookings', 0);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_admin_put_into_a_block_is_refused_and_keeps_the_previous_slot(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '10:00', Booking::STATUS_PENDING);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$booking->id}", ['time' => '13:00'])
            ->assertStatus(422)->assertJsonPath('message', 'Horário bloqueado pelo profissional.');

        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'time' => '10:00']);
    }

    public function test_admin_put_to_a_free_time_next_to_the_block_is_accepted(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '10:00', Booking::STATUS_PENDING);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$booking->id}", ['time' => '12:00'])
            ->assertOk();
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'time' => '12:00']);
    }

    public function test_status_only_put_on_a_booking_already_inside_a_block_is_accepted(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '13:00', Booking::STATUS_PENDING);
        $this->block($pro, self::DAY.' 13:00', self::DAY.' 14:00');

        $this->actingAs($this->admin())->putJson("/api/admin/bookings/{$booking->id}", ['status' => 'confirmado'])
            ->assertOk()->assertJsonPath('status', 'confirmado');
    }

    public function test_agenda_lists_blocks_of_the_day_and_hides_blocked_points(): void
    {
        $pro = $this->pro();
        $block = $this->block($pro, self::DAY.' 13:00', self::DAY.' 15:00', 'Consulta');

        $row = $this->actingAs($this->admin())->getJson('/api/admin/agenda?date='.self::DAY)
            ->assertOk()->json('professionals.0');

        $this->assertSame(
            [['id' => $block->id, 'starts_at' => self::DAY.' 13:00', 'ends_at' => self::DAY.' 15:00', 'reason' => 'Consulta']],
            $row['blocks']
        );
        $this->assertNotContains('13:00', $row['free_slots']);
        $this->assertNotContains('14:00', $row['free_slots']);
        $this->assertContains('12:00', $row['free_slots']);
        $this->assertContains('15:00', $row['free_slots']);
    }

    public function test_agenda_professional_without_a_block_has_an_empty_blocks_list(): void
    {
        $this->pro();

        $this->actingAs($this->admin())->getJson('/api/admin/agenda?date='.self::DAY)
            ->assertOk()->assertJsonPath('professionals.0.blocks', []);
    }

    public function test_agenda_shows_a_multi_day_block_on_each_covered_day_only(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-04 20:00', '2026-10-06 08:00');
        $admin = $this->admin();

        foreach (['2026-10-04', '2026-10-05', '2026-10-06'] as $day) {
            $this->actingAs($admin)->getJson("/api/admin/agenda?date={$day}")
                ->assertOk()->assertJsonCount(1, 'professionals.0.blocks');
        }
        $this->actingAs($admin)->getJson('/api/admin/agenda?date=2026-10-07')
            ->assertOk()->assertJsonCount(0, 'professionals.0.blocks');
    }

    public function test_agenda_ignores_a_block_that_ends_exactly_at_midnight(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-04 18:00', self::DAY.' 00:00');

        $this->actingAs($this->admin())->getJson('/api/admin/agenda?date='.self::DAY)
            ->assertOk()->assertJsonCount(0, 'professionals.0.blocks');
    }
}
