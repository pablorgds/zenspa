<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Models\Service;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancialNetTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-15 12:00:00');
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

    private function booking(): Booking
    {
        return Booking::create([
            'user_id' => User::factory()->create()->id,
            'service_id' => Service::factory()->create()->id,
            'professional_id' => Professional::factory()->create()->id,
            'date' => '2026-11-20',
            'time' => '10:00',
            'status' => Booking::STATUS_PENDING,
            'payment_method' => 'pix',
            'price' => 100,
        ]);
    }

    private function tx(string $type, float $amount, string $createdAt): void
    {
        $tx = Transaction::create([
            'booking_id' => $this->booking()->id,
            'amount' => $amount,
            'type' => $type,
            'description' => $type,
        ]);
        $tx->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
    }

    private function summary(string $period)
    {
        return $this->actingAs($this->admin())->getJson("/api/admin/financial/summary?period={$period}")->assertOk();
    }

    public function test_daily_revenue_is_todays_entradas_minus_todays_estornos(): void
    {
        $this->tx('entrada', 100, '2026-10-15 09:00:00');
        $this->tx('entrada', 50, '2026-10-15 10:00:00');
        $this->tx('estorno', 100, '2026-10-15 11:00:00');

        $this->assertEqualsWithDelta(50.0, $this->summary('daily')->json('revenue'), 0.001);
    }

    public function test_an_entrada_without_estorno_counts_in_full(): void
    {
        $this->tx('entrada', 100, '2026-10-15 09:00:00');

        $this->assertEqualsWithDelta(100.0, $this->summary('daily')->json('revenue'), 0.001);
    }

    public function test_entrada_and_estorno_of_the_same_day_net_to_zero(): void
    {
        $this->tx('entrada', 100, '2026-10-15 09:00:00');
        $this->tx('estorno', 100, '2026-10-15 09:30:00');

        $this->assertEqualsWithDelta(0.0, $this->summary('daily')->json('revenue'), 0.001);
    }

    public function test_an_estorno_counts_on_its_own_day_even_when_the_entrada_is_older(): void
    {
        $this->tx('entrada', 100, '2026-10-14 09:00:00');
        $this->tx('estorno', 100, '2026-10-15 09:00:00');

        $this->assertEqualsWithDelta(-100.0, $this->summary('daily')->json('revenue'), 0.001);
    }

    public function test_other_days_do_not_leak_into_daily_revenue(): void
    {
        $this->tx('entrada', 100, '2026-10-14 23:59:00');
        $this->tx('estorno', 40, '2026-10-16 00:00:00');
        $this->tx('entrada', 70, '2026-10-15 00:00:00');

        $this->assertEqualsWithDelta(70.0, $this->summary('daily')->json('revenue'), 0.001);
    }

    public function test_monthly_revenue_covers_this_month_only(): void
    {
        $this->tx('entrada', 200, '2026-10-02 09:00:00');
        $this->tx('estorno', 50, '2026-10-10 09:00:00');
        $this->tx('entrada', 999, '2026-09-30 23:00:00');
        $this->tx('estorno', 999, '2026-11-01 00:00:00');

        $this->assertEqualsWithDelta(150.0, $this->summary('monthly')->json('revenue'), 0.001);
    }

    public function test_total_revenue_is_all_entradas_minus_all_estornos(): void
    {
        $this->tx('entrada', 200, '2026-08-02 09:00:00');
        $this->tx('entrada', 100, '2026-10-15 09:00:00');
        $this->tx('estorno', 120, '2026-09-10 09:00:00');

        $this->assertEqualsWithDelta(180.0, $this->summary('daily')->json('total_revenue'), 0.001);
    }

    public function test_transactions_list_includes_the_estorno_row(): void
    {
        $this->tx('entrada', 100, '2026-10-15 09:00:00');
        $this->tx('estorno', 100, '2026-10-15 11:00:00');

        $types = array_column($this->actingAs($this->admin())->getJson('/api/admin/financial/transactions')->assertOk()->json('data'), 'type');

        $this->assertContains('estorno', $types);
        $this->assertContains('entrada', $types);
    }

    public function test_summary_is_closed_to_guests_and_non_admins(): void
    {
        $this->getJson('/api/admin/financial/summary')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))
            ->getJson('/api/admin/financial/summary')->assertForbidden();
    }
}
