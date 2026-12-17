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

class ProfessionalBlockTest extends TestCase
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

    /**
     * Grid 09:00-18:00 in 60 minute slots on the given weekdays (2026-10-05 is a Monday).
     * Keep the days apart when a test counts slots: availability lookups also match the
     * previous weekday on an enum column (see LESSONS L-002).
     */
    private function pro(array $days = [1]): Professional
    {
        $pro = Professional::factory()->create();
        foreach ($days as $day) {
            Availability::create([
                'professional_id' => $pro->id,
                'day_of_week' => (string) $day,
                'start_time' => '09:00:00',
                'end_time' => '18:00:00',
                'slot_duration' => 60,
            ]);
        }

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

    private function slots(Professional $pro, string $date): array
    {
        return $this->getJson("/api/professionals/{$pro->id}/slots?date={$date}")->assertOk()->json();
    }

    public function test_admin_creates_a_whole_day_block_with_plain_datetimes(): void
    {
        $pro = $this->pro();

        $response = $this->actingAs($this->admin())->postJson("/api/admin/professionals/{$pro->id}/blocks", [
            'starts_at' => '2026-10-05 00:00',
            'ends_at' => '2026-10-05 23:59',
        ]);

        $response->assertCreated()->assertJsonPath('starts_at', '2026-10-05 00:00')
            ->assertJsonPath('ends_at', '2026-10-05 23:59')
            ->assertJsonPath('reason', null);
        $this->assertDatabaseCount('professional_blocks', 1);
    }

    public function test_whole_day_block_empties_that_day_only(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-05 00:00', '2026-10-05 23:59');

        $this->assertSame([], $this->slots($pro, '2026-10-05'));
        $this->assertContains('09:00', $this->slots($pro, '2026-10-12'));
        $this->assertCount(9, $this->slots($pro, '2026-10-12'));
    }

    public function test_partial_block_hides_only_the_reached_points(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-05 13:00', '2026-10-05 15:00');

        $slots = $this->slots($pro, '2026-10-05');

        $this->assertNotContains('13:00', $slots);
        $this->assertNotContains('14:00', $slots);
        $this->assertContains('12:00', $slots);
        $this->assertContains('15:00', $slots);
    }

    public function test_block_touching_the_slot_end_keeps_the_previous_point(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-05 13:00', '2026-10-05 14:00');

        $slots = $this->slots($pro, '2026-10-05');

        $this->assertContains('12:00', $slots);
        $this->assertNotContains('13:00', $slots);
        $this->assertContains('14:00', $slots);
    }

    public function test_block_starting_inside_a_slot_hides_that_slot(): void
    {
        $pro = $this->pro();
        $this->block($pro, '2026-10-05 12:30', '2026-10-05 13:00');

        $slots = $this->slots($pro, '2026-10-05');

        $this->assertNotContains('12:00', $slots);
        $this->assertContains('13:00', $slots);
    }

    public function test_multi_day_block_empties_each_day_it_covers(): void
    {
        $pro = $this->pro([4, 5, 6, 0]);
        $this->block($pro, '2026-12-24 00:00', '2026-12-26 23:59');

        foreach (['2026-12-24', '2026-12-25', '2026-12-26'] as $date) {
            $this->assertSame([], $this->slots($pro, $date));
        }
        $this->assertNotEmpty($this->slots($pro, '2026-12-27'));
    }

    public function test_blocks_of_another_professional_do_not_hide_slots(): void
    {
        $pro = $this->pro();
        $other = $this->pro();
        $this->block($other, '2026-10-05 00:00', '2026-10-05 23:59');

        $this->assertCount(9, $this->slots($pro, '2026-10-05'));
    }

    public function test_index_lists_only_that_professional_ordered_by_start(): void
    {
        $pro = $this->pro();
        $other = $this->pro();
        $this->block($pro, '2026-10-07 09:00', '2026-10-07 10:00', 'later');
        $this->block($pro, '2026-10-05 09:00', '2026-10-05 10:00', 'first');
        $this->block($other, '2026-10-06 09:00', '2026-10-06 10:00', 'foreign');

        $response = $this->actingAs($this->admin())->getJson("/api/admin/professionals/{$pro->id}/blocks");

        $response->assertOk();
        $this->assertSame(['first', 'later'], array_column($response->json(), 'reason'));
    }

    public function test_client_booking_inside_a_block_is_refused(): void
    {
        $pro = $this->pro();
        $service = Service::factory()->create(['duration_minutes' => 60]);
        $this->block($pro, '2026-10-05 13:00', '2026-10-05 14:00');

        $response = $this->actingAs(User::factory()->create())->postJson('/api/bookings', [
            'service_id' => $service->id,
            'professional_id' => $pro->id,
            'date' => '2026-10-05',
            'time' => '13:00',
            'payment_method' => 'pix',
        ]);

        $response->assertStatus(422)->assertJsonPath('message', 'Horário bloqueado pelo profissional.');
        $this->assertDatabaseCount('bookings', 0);
    }

    public function test_long_service_that_runs_into_a_block_is_refused_but_one_that_ends_at_it_is_not(): void
    {
        $pro = $this->pro();
        $service = Service::factory()->create(['duration_minutes' => 120]);
        $this->block($pro, '2026-10-05 13:00', '2026-10-05 14:00');
        $user = User::factory()->create();
        $payload = [
            'service_id' => $service->id,
            'professional_id' => $pro->id,
            'date' => '2026-10-05',
            'payment_method' => 'pix',
        ];

        $this->actingAs($user)->postJson('/api/bookings', $payload + ['time' => '12:00'])
            ->assertStatus(422)->assertJsonPath('message', 'Horário bloqueado pelo profissional.');
        $this->actingAs($user)->postJson('/api/bookings', $payload + ['time' => '11:00'])
            ->assertCreated();
    }

    public function test_delete_returns_204_and_the_slots_come_back(): void
    {
        $pro = $this->pro();
        $block = $this->block($pro, '2026-10-05 00:00', '2026-10-05 23:59');
        $this->assertSame([], $this->slots($pro, '2026-10-05'));

        $this->actingAs($this->admin())->deleteJson("/api/admin/professionals/{$pro->id}/blocks/{$block->id}")
            ->assertNoContent();

        $this->assertCount(9, $this->slots($pro, '2026-10-05'));
    }

    public function test_invalid_inputs_are_422(): void
    {
        $pro = $this->pro();
        $admin = $this->admin();
        $url = "/api/admin/professionals/{$pro->id}/blocks";

        $this->actingAs($admin)->postJson($url, ['starts_at' => '2026-10-05 10:00', 'ends_at' => '2026-10-05 10:00'])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['starts_at' => '2026-10-05 11:00', 'ends_at' => '2026-10-05 10:00'])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['starts_at' => '2026-10-05T10:00', 'ends_at' => '2026-10-05T11:00'])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['starts_at' => '2026-10-05 10:00', 'ends_at' => '2026-10-05 11:00', 'reason' => str_repeat('a', 256)])->assertStatus(422);
        $this->actingAs($admin)->postJson($url, ['starts_at' => '2026-10-05 10:00', 'ends_at' => '2026-10-05 11:00', 'reason' => str_repeat('a', 255)])->assertCreated();
    }

    public function test_guest_gets_401_and_non_admin_gets_403_on_every_block_route(): void
    {
        $pro = $this->pro();
        $block = $this->block($pro, '2026-10-05 09:00', '2026-10-05 10:00');
        $user = User::factory()->create(['is_admin' => false]);
        $base = "/api/admin/professionals/{$pro->id}/blocks";
        $routes = [
            ['getJson', $base],
            ['postJson', $base],
            ['deleteJson', "{$base}/{$block->id}"],
        ];

        foreach ($routes as [$method, $url]) {
            $this->{$method}($url)->assertUnauthorized();
        }

        $this->actingAs($user);
        foreach ($routes as [$method, $url]) {
            $this->{$method}($url)->assertForbidden();
        }
    }
}
