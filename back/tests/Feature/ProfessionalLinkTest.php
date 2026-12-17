<?php

namespace Tests\Feature;

use App\Models\Professional;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfessionalLinkTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['is_admin' => true]);
    }

    private function payload(array $extra = []): array
    {
        return ['name' => 'Ana', 'role' => 'Massoterapeuta', 'specialties' => ['Massagem']] + $extra;
    }

    private function link(Professional $pro, User $user): void
    {
        $pro->user_id = $user->id;
        $pro->save();
    }

    public function test_put_with_an_email_links_the_user_and_answers_with_it(): void
    {
        $pro = Professional::factory()->create();
        $user = User::factory()->create(['email' => 'ana@example.com']);

        $this->actingAs($this->admin())->putJson("/api/admin/professionals/{$pro->id}", ['user_email' => 'ana@example.com'])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.name', $user->name)
            ->assertJsonPath('user.email', 'ana@example.com');

        $this->assertDatabaseHas('professionals', ['id' => $pro->id, 'user_id' => $user->id]);
    }

    public function test_post_with_an_email_creates_a_linked_professional(): void
    {
        $user = User::factory()->create(['email' => 'bia@example.com']);

        $this->actingAs($this->admin())->postJson('/api/admin/professionals', $this->payload(['user_email' => 'bia@example.com']))
            ->assertCreated()->assertJsonPath('user.id', $user->id);

        $this->assertDatabaseHas('professionals', ['name' => 'Ana', 'user_id' => $user->id]);
    }

    public function test_null_or_empty_email_unlinks_and_an_absent_key_keeps_the_link(): void
    {
        $user = User::factory()->create();
        $pro = Professional::factory()->create();
        $this->link($pro, $user);
        $admin = $this->admin();

        $this->actingAs($admin)->putJson("/api/admin/professionals/{$pro->id}", ['role' => 'Nova função'])
            ->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertDatabaseHas('professionals', ['id' => $pro->id, 'user_id' => $user->id, 'role' => 'Nova função']);

        $this->actingAs($admin)->putJson("/api/admin/professionals/{$pro->id}", ['user_email' => ''])
            ->assertOk()->assertJsonPath('user', null);
        $this->assertDatabaseHas('professionals', ['id' => $pro->id, 'user_id' => null]);

        $this->link($pro->fresh(), $user);
        $this->actingAs($admin)->putJson("/api/admin/professionals/{$pro->id}", ['user_email' => null])
            ->assertOk()->assertJsonPath('user', null);
        $this->assertDatabaseHas('professionals', ['id' => $pro->id, 'user_id' => null]);
    }

    public function test_an_unknown_email_is_refused_and_keeps_the_previous_link(): void
    {
        $user = User::factory()->create();
        $pro = Professional::factory()->create();
        $this->link($pro, $user);

        $this->actingAs($this->admin())->putJson("/api/admin/professionals/{$pro->id}", ['user_email' => 'ninguem@example.com'])
            ->assertStatus(422);

        $this->assertDatabaseHas('professionals', ['id' => $pro->id, 'user_id' => $user->id]);
    }

    public function test_a_user_already_linked_to_another_professional_is_refused(): void
    {
        $user = User::factory()->create(['email' => 'dupla@example.com']);
        $first = Professional::factory()->create();
        $second = Professional::factory()->create();
        $this->link($first, $user);

        $this->actingAs($this->admin())->putJson("/api/admin/professionals/{$second->id}", ['user_email' => 'dupla@example.com'])
            ->assertStatus(422);
        $this->actingAs($this->admin())->postJson('/api/admin/professionals', $this->payload(['user_email' => 'dupla@example.com']))
            ->assertStatus(422);

        $this->assertDatabaseHas('professionals', ['id' => $first->id, 'user_id' => $user->id]);
        $this->assertDatabaseHas('professionals', ['id' => $second->id, 'user_id' => null]);
        $this->assertDatabaseCount('professionals', 2);
    }

    public function test_relinking_the_same_user_to_the_same_professional_is_accepted(): void
    {
        $user = User::factory()->create(['email' => 'mesma@example.com']);
        $pro = Professional::factory()->create();
        $this->link($pro, $user);

        $this->actingAs($this->admin())->putJson("/api/admin/professionals/{$pro->id}", ['user_email' => 'mesma@example.com'])
            ->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_the_public_list_exposes_no_link_data(): void
    {
        $user = User::factory()->create(['email' => 'segredo@example.com', 'name' => 'Nome Secreto']);
        $pro = Professional::factory()->create();
        $this->link($pro, $user);

        $response = $this->getJson('/api/professionals')->assertOk();

        $row = $response->json('0');
        $this->assertArrayNotHasKey('user_id', $row);
        $this->assertArrayNotHasKey('user', $row);
        $this->assertStringNotContainsString('segredo@example.com', $response->getContent());
        $this->assertStringNotContainsString('Nome Secreto', $response->getContent());
    }

    public function test_the_admin_list_returns_each_professional_with_its_user(): void
    {
        $user = User::factory()->create(['email' => 'lista@example.com']);
        $linked = Professional::factory()->create();
        $free = Professional::factory()->create();
        $this->link($linked, $user);

        $rows = collect($this->actingAs($this->admin())->getJson('/api/admin/professionals')->assertOk()->json())->keyBy('id');

        $this->assertSame('lista@example.com', $rows[$linked->id]['user']['email']);
        $this->assertSame($user->id, $rows[$linked->id]['user']['id']);
        $this->assertNull($rows[$free->id]['user']);
    }

    public function test_the_admin_list_is_closed_to_guests_and_non_admins(): void
    {
        $this->getJson('/api/admin/professionals')->assertUnauthorized();
        $this->actingAs(User::factory()->create(['is_admin' => false]))->getJson('/api/admin/professionals')->assertForbidden();
    }

    public function test_login_register_and_me_carry_the_professional_id(): void
    {
        $user = User::factory()->create(['email' => 'login@example.com', 'password' => 'secret-pass-1']);
        $pro = Professional::factory()->create();
        $this->link($pro, $user);

        $this->postJson('/api/login', ['email' => 'login@example.com', 'password' => 'secret-pass-1'])
            ->assertOk()->assertJsonPath('user.professional_id', $pro->id);
        $this->actingAs($user)->getJson('/api/user')->assertOk()->assertJsonPath('professional_id', $pro->id);

        $this->app['auth']->forgetGuards();
        $this->postJson('/api/register', [
            'name' => 'Nova', 'email' => 'nova@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertOk()->assertJsonPath('user.professional_id', null);

        $this->actingAs(User::factory()->create())->getJson('/api/user')->assertOk()->assertJsonPath('professional_id', null);
    }

    public function test_deleting_the_professional_keeps_the_user_and_deleting_the_user_unlinks(): void
    {
        $keeper = User::factory()->create();
        $gone = User::factory()->create();
        $first = Professional::factory()->create();
        $second = Professional::factory()->create();
        $this->link($first, $keeper);
        $this->link($second, $gone);

        $this->actingAs($this->admin())->deleteJson("/api/admin/professionals/{$first->id}")->assertNoContent();
        $this->assertDatabaseHas('users', ['id' => $keeper->id]);

        $gone->delete();
        $this->assertDatabaseHas('professionals', ['id' => $second->id, 'user_id' => null]);
    }

    public function test_the_database_itself_refuses_two_professionals_for_one_user(): void
    {
        $user = User::factory()->create();
        $first = Professional::factory()->create();
        $second = Professional::factory()->create();
        $this->link($first, $user);

        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);

        $this->link($second, $user);
    }
}
