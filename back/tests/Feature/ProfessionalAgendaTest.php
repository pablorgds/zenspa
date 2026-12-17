<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Professional;
use App\Models\ProfessionalBlock;
use App\Models\Service;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfessionalAgendaTest extends TestCase
{
    use RefreshDatabase;

    private const DAY = '2026-10-05';

    /** A user linked to a fresh professional. */
    private function professionalUser(string $name = 'Ana'): array
    {
        $user = User::factory()->create(['name' => $name.' Usuária']);
        $pro = Professional::factory()->create(['name' => $name]);
        $pro->user_id = $user->id;
        $pro->save();

        return [$user, $pro];
    }

    private function booking(Professional $pro, string $time, string $status = Booking::STATUS_CONFIRMED, ?string $client = null, string $service = 'Massagem'): Booking
    {
        $client ??= 'Cliente'.uniqid();
        return Booking::create([
            'user_id' => User::factory()->create(['name' => $client, 'email' => strtolower($client).'@example.com'])->id,
            'service_id' => Service::factory()->create(['name' => $service, 'price' => 123])->id,
            'professional_id' => $pro->id,
            'date' => self::DAY,
            'time' => $time,
            'status' => $status,
            'payment_method' => 'pix',
            'price' => 123,
        ]);
    }

    private function agenda(User $user, string $date = self::DAY)
    {
        return $this->actingAs($user)->getJson('/api/professional/agenda?date='.$date);
    }

    public function test_the_day_lists_only_my_bookings_ordered_by_time(): void
    {
        [$user, $pro] = $this->professionalUser();
        [, $other] = $this->professionalUser('Bruno');
        $late = $this->booking($pro, '11:00', Booking::STATUS_PENDING, 'Carla', 'Drenagem');
        $early = $this->booking($pro, '09:00', Booking::STATUS_COMPLETED, 'Davi', 'Massagem');
        $this->booking($other, '10:00', Booking::STATUS_CONFIRMED, 'Estranho');

        $response = $this->agenda($user)->assertOk()
            ->assertJsonPath('date', self::DAY)
            ->assertJsonPath('professional.id', $pro->id)
            ->assertJsonPath('professional.name', 'Ana');

        $rows = $response->json('bookings');
        $this->assertSame([$early->id, $late->id], array_column($rows, 'id'));
        $this->assertSame(['09:00', '11:00'], array_column($rows, 'time'));
        $this->assertSame(['concluído', 'pendente'], array_column($rows, 'status'));
        $this->assertSame(['Davi', 'Carla'], array_column($rows, 'client_name'));
        $this->assertSame(['davi@example.com', 'carla@example.com'], array_column($rows, 'client_email'));
        $this->assertSame(['Massagem', 'Drenagem'], array_column($rows, 'service_name'));
    }

    public function test_cancelled_bookings_and_other_days_are_left_out(): void
    {
        [$user, $pro] = $this->professionalUser();
        $this->booking($pro, '09:00', Booking::STATUS_CANCELLED);
        $other = $this->booking($pro, '10:00');
        $other->update(['date' => '2026-10-06']);

        $this->agenda($user)->assertOk()->assertJsonCount(0, 'bookings');
    }

    public function test_each_booking_carries_only_the_allowed_fields(): void
    {
        [$user, $pro] = $this->professionalUser();
        $this->booking($pro, '09:00');

        $row = $this->agenda($user)->assertOk()->json('bookings.0');

        $this->assertEqualsCanonicalizing(['id', 'time', 'status', 'client_name', 'client_email', 'service_name'], array_keys($row));
    }

    public function test_the_response_contains_no_money_or_payment_data(): void
    {
        [$user, $pro] = $this->professionalUser();
        $this->booking($pro, '09:00');

        $body = $this->agenda($user)->assertOk()->getContent();

        foreach (['price', 'payment_method', '"123', 'pix'] as $leak) {
            $this->assertStringNotContainsString($leak, $body);
        }
    }

    public function test_the_blocks_of_the_day_are_listed_read_only(): void
    {
        [$user, $pro] = $this->professionalUser();
        [, $other] = $this->professionalUser('Bruno');
        $block = ProfessionalBlock::create(['professional_id' => $pro->id, 'starts_at' => self::DAY.' 13:00', 'ends_at' => self::DAY.' 15:00', 'reason' => 'Consulta']);
        ProfessionalBlock::create(['professional_id' => $other->id, 'starts_at' => self::DAY.' 09:00', 'ends_at' => self::DAY.' 10:00']);
        ProfessionalBlock::create(['professional_id' => $pro->id, 'starts_at' => '2026-10-09 09:00', 'ends_at' => '2026-10-09 10:00']);

        $this->agenda($user)->assertOk()->assertExactJson([
            'date' => self::DAY,
            'professional' => ['id' => $pro->id, 'name' => 'Ana'],
            'bookings' => [],
            'blocks' => [['id' => $block->id, 'starts_at' => self::DAY.' 13:00', 'ends_at' => self::DAY.' 15:00', 'reason' => 'Consulta']],
        ]);
    }

    public function test_an_invalid_or_missing_date_is_422(): void
    {
        [$user] = $this->professionalUser();

        foreach (['', '2026-02-30', '05/10/2026', 'abc'] as $bad) {
            $this->agenda($user, $bad)->assertStatus(422)->assertJsonPath('message', 'Data inválida.');
        }
        $this->actingAs($user)->getJson('/api/professional/agenda')->assertStatus(422)->assertJsonPath('message', 'Data inválida.');
    }

    public function test_a_past_date_is_accepted(): void
    {
        [$user] = $this->professionalUser();

        $this->agenda($user, '2020-01-06')->assertOk();
    }

    public function test_guests_get_401(): void
    {
        $this->getJson('/api/professional/agenda?date='.self::DAY)->assertUnauthorized();
    }

    public function test_an_ordinary_user_and_an_admin_without_link_get_403(): void
    {
        $this->agenda(User::factory()->create(['is_admin' => false]))->assertForbidden();
        $this->agenda(User::factory()->create(['is_admin' => true]))->assertForbidden();
    }

    public function test_an_admin_with_a_link_sees_only_that_professionals_day(): void
    {
        [$user, $pro] = $this->professionalUser();
        $user->forceFill(['is_admin' => true])->save();
        $mine = $this->booking($pro, '09:00');
        [, $other] = $this->professionalUser('Bruno');
        $this->booking($other, '10:00');

        $this->agenda($user)->assertOk()->assertJsonCount(1, 'bookings')->assertJsonPath('bookings.0.id', $mine->id);
    }

    public function test_the_admin_panel_still_works_for_the_admin(): void
    {
        $admin = User::factory()->create(['is_admin' => true]);

        $this->actingAs($admin)->getJson('/api/admin/agenda?date='.self::DAY)->assertOk();
        $this->actingAs($admin)->getJson('/api/admin/professionals')->assertOk();
    }

    public function test_unlinking_closes_the_agenda_on_the_next_request(): void
    {
        [$user, $pro] = $this->professionalUser();
        $this->agenda($user)->assertOk();

        $pro->user_id = null;
        $pro->save();

        $this->agenda($user)->assertForbidden();
    }
}
