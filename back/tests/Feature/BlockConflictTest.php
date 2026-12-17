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

class BlockConflictTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-05';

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

    private function booking(Professional $pro, string $time, string $status, int $minutes = 60): Booking
    {
        return Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => Service::factory()->create(['duration_minutes' => $minutes])->id,
            'professional_id' => $pro->id,
            'date' => self::DAY,
            'time' => $time,
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 100,
        ]);
    }

    private function url(Professional $pro, string $suffix = ''): string
    {
        return "/api/admin/professionals/{$pro->id}/blocks{$suffix}";
    }

    private function postBlock(Professional $pro, string $from, string $to, array $extra = [])
    {
        return $this->actingAs($this->admin())->postJson($this->url($pro), ['starts_at' => $from, 'ends_at' => $to] + $extra);
    }

    public static function occupyingStatuses(): array
    {
        return [['pendente'], ['confirmado'], ['concluído']];
    }

    #[DataProvider('occupyingStatuses')]
    public function test_block_over_an_active_booking_is_refused_with_its_id(string $status): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '13:00', $status);

        $this->postBlock($pro, self::DAY.' 12:30', self::DAY.' 13:30')
            ->assertStatus(422)
            ->assertJsonPath('message', 'Existem agendamentos ativos nesse intervalo.')
            ->assertJsonPath('booking_ids', [$booking->id]);

        $this->assertDatabaseCount('professional_blocks', 0);
        $this->assertDatabaseHas('bookings', ['id' => $booking->id, 'status' => $status]);
    }

    public function test_cancelled_booking_in_the_interval_does_not_stop_the_block(): void
    {
        $pro = $this->pro();
        $this->booking($pro, '13:00', Booking::STATUS_CANCELLED);

        $this->postBlock($pro, self::DAY.' 12:00', self::DAY.' 15:00')->assertCreated();
    }

    public function test_booking_that_ends_exactly_where_the_block_starts_does_not_conflict(): void
    {
        $pro = $this->pro();
        $this->booking($pro, '12:00', Booking::STATUS_PENDING);

        $this->postBlock($pro, self::DAY.' 13:00', self::DAY.' 14:00')->assertCreated();
    }

    public function test_long_booking_that_runs_into_the_block_conflicts(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '11:00', Booking::STATUS_CONFIRMED, 120);

        $this->postBlock($pro, self::DAY.' 12:30', self::DAY.' 13:30')
            ->assertStatus(422)->assertJsonPath('booking_ids', [$booking->id]);
    }

    public function test_only_bookings_that_have_not_ended_count(): void
    {
        Carbon::setTestNow(self::DAY.' 15:00:00');
        $pro = $this->pro();
        $this->booking($pro, '09:00', Booking::STATUS_COMPLETED);
        $upcoming = $this->booking($pro, '16:00', Booking::STATUS_CONFIRMED);

        $this->postBlock($pro, self::DAY.' 00:00', self::DAY.' 23:59')
            ->assertStatus(422)->assertJsonPath('booking_ids', [$upcoming->id]);

        $upcoming->update(['status' => Booking::STATUS_CANCELLED]);
        $this->postBlock($pro, self::DAY.' 00:00', self::DAY.' 23:59')->assertCreated();
    }

    public function test_booking_of_another_professional_does_not_conflict(): void
    {
        $pro = $this->pro();
        $this->booking($this->pro(), '13:00', Booking::STATUS_PENDING);

        $this->postBlock($pro, self::DAY.' 13:00', self::DAY.' 14:00')->assertCreated();
    }

    public function test_multi_day_block_conflicts_with_a_booking_on_any_covered_day(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '10:00', Booking::STATUS_PENDING);

        $this->postBlock($pro, '2026-10-04 00:00', '2026-10-06 23:59')
            ->assertStatus(422)->assertJsonPath('booking_ids', [$booking->id]);
    }

    public function test_put_applies_the_same_rule_to_the_new_interval(): void
    {
        $pro = $this->pro();
        $booking = $this->booking($pro, '13:00', Booking::STATUS_PENDING);
        $block = ProfessionalBlock::create([
            'professional_id' => $pro->id,
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 10:00',
        ]);
        $admin = $this->admin();

        $this->actingAs($admin)->putJson($this->url($pro, "/{$block->id}"), ['ends_at' => self::DAY.' 14:00'])
            ->assertStatus(422)->assertJsonPath('booking_ids', [$booking->id]);
        $this->assertDatabaseHas('professional_blocks', ['id' => $block->id, 'ends_at' => self::DAY.' 10:00']);

        $this->actingAs($admin)->putJson($this->url($pro, "/{$block->id}"), [
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 12:00',
            'reason' => 'Reunião',
        ])->assertOk()->assertJsonPath('ends_at', self::DAY.' 12:00')->assertJsonPath('reason', 'Reunião');
    }

    public function test_put_does_not_conflict_with_its_own_interval_and_reason_only_is_accepted(): void
    {
        $pro = $this->pro();
        $block = ProfessionalBlock::create([
            'professional_id' => $pro->id,
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 10:00',
        ]);
        $this->booking($pro, '13:00', Booking::STATUS_PENDING);

        $this->actingAs($this->admin())->putJson($this->url($pro, "/{$block->id}"), ['reason' => 'Novo motivo'])
            ->assertOk()->assertJsonPath('reason', 'Novo motivo');
    }

    public function test_put_rejects_an_interval_that_is_not_increasing(): void
    {
        $pro = $this->pro();
        $block = ProfessionalBlock::create([
            'professional_id' => $pro->id,
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 10:00',
        ]);

        $this->actingAs($this->admin())->putJson($this->url($pro, "/{$block->id}"), ['starts_at' => self::DAY.' 11:00'])
            ->assertStatus(422);
        $this->assertDatabaseHas('professional_blocks', ['id' => $block->id, 'starts_at' => self::DAY.' 09:00']);
    }

    public function test_put_and_delete_of_another_professionals_block_are_404(): void
    {
        $pro = $this->pro();
        $other = $this->pro();
        $block = ProfessionalBlock::create([
            'professional_id' => $other->id,
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 10:00',
        ]);
        $admin = $this->actingAs($this->admin());

        $admin->putJson($this->url($pro, "/{$block->id}"), ['reason' => 'x'])->assertNotFound();
        $admin->deleteJson($this->url($pro, "/{$block->id}"))->assertNotFound();
        $this->assertDatabaseHas('professional_blocks', ['id' => $block->id, 'reason' => null]);
    }

    public function test_missing_professional_is_404_on_every_route(): void
    {
        $admin = $this->actingAs($this->admin());

        $admin->getJson('/api/admin/professionals/999999/blocks')->assertNotFound();
        $admin->postJson('/api/admin/professionals/999999/blocks', ['starts_at' => self::DAY.' 09:00', 'ends_at' => self::DAY.' 10:00'])->assertNotFound();
        $admin->putJson('/api/admin/professionals/999999/blocks/1', ['reason' => 'x'])->assertNotFound();
        $admin->deleteJson('/api/admin/professionals/999999/blocks/1')->assertNotFound();
    }

    public function test_put_route_is_closed_to_guests_and_non_admins(): void
    {
        $pro = $this->pro();
        $block = ProfessionalBlock::create([
            'professional_id' => $pro->id,
            'starts_at' => self::DAY.' 09:00',
            'ends_at' => self::DAY.' 10:00',
        ]);
        $url = $this->url($pro, "/{$block->id}");

        $this->putJson($url, ['reason' => 'x'])->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))->putJson($url, ['reason' => 'x'])->assertForbidden();
    }
}
