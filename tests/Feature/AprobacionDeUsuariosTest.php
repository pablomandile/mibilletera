<?php

namespace Tests\Feature;

use App\Models\Alert;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AprobacionDeUsuariosTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_registro_deja_la_cuenta_pendiente(): void
    {
        $this->post('/register', [
            'name' => 'Nueva',
            'email' => 'nueva@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'terminos' => true,
        ]);

        $user = User::where('email', 'nueva@example.com')->firstOrFail();

        $this->assertNull($user->approved_at);
        $this->assertFalse($user->isApproved());
    }

    public function test_una_cuenta_pendiente_no_puede_usar_la_app(): void
    {
        $user = User::factory()->pendiente()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('cuenta.pendiente'));
        $this->actingAs($user)->get('/accounts')->assertRedirect(route('cuenta.pendiente'));
        $this->actingAs($user)->postJson('/sync', [])->assertForbidden();
    }

    public function test_una_cuenta_pendiente_ve_la_pantalla_de_espera_y_puede_salir(): void
    {
        $user = User::factory()->pendiente()->create();

        $this->actingAs($user)->get('/cuenta/pendiente')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->component('Cuenta/Pendiente')->where('email', $user->email));

        $this->actingAs($user)->post('/logout')->assertRedirect('/');
    }

    public function test_una_cuenta_aprobada_que_vuelve_a_la_espera_va_a_la_app(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/cuenta/pendiente')->assertRedirect(route('dashboard'));
        $this->actingAs($user)->get('/dashboard')->assertOk();
    }

    public function test_un_admin_siempre_esta_aprobado(): void
    {
        $admin = User::factory()->pendiente()->create(['role' => 'admin']);

        $this->actingAs($admin)->get('/dashboard')->assertOk();
    }

    public function test_los_admins_reciben_un_aviso_cuando_alguien_se_registra(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        User::factory()->pendiente()->create(['email' => 'nueva@example.com']);

        $alert = Alert::where('user_id', $admin->id)->sole();
        $this->assertStringContainsString('nueva@example.com', $alert->body);
    }

    public function test_el_admin_aprueba_una_cuenta(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->pendiente()->create();

        $this->actingAs($admin)
            ->get('/admin/users')
            ->assertInertia(fn ($page) => $page->where('users.0.id', $user->id)->where('users.0.approved', false));

        $this->actingAs($admin)->post(route('admin.users.approve', $user))->assertRedirect();

        $this->assertNotNull($user->fresh()->approved_at);
        $this->actingAs($user->fresh())->get('/dashboard')->assertOk();
    }

    public function test_el_admin_suspende_el_acceso(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $this->actingAs($admin)->post(route('admin.users.revoke', $user))->assertRedirect();

        $this->assertNull($user->fresh()->approved_at);
        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_no_se_le_suspende_el_acceso_a_un_admin(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $otro = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->post(route('admin.users.revoke', $otro))->assertSessionHasErrors('role');

        $this->assertNotNull($otro->fresh()->approved_at);
    }

    public function test_el_admin_rechaza_una_cuenta_pendiente(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->pendiente()->create();

        $this->actingAs($admin)->delete(route('admin.users.reject', $user))->assertRedirect();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
    }

    public function test_no_se_rechaza_una_cuenta_en_uso(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create();

        $this->actingAs($admin)->delete(route('admin.users.reject', $user))->assertSessionHasErrors('role');

        $this->assertDatabaseHas('users', ['id' => $user->id]);
    }

    public function test_hacer_admin_a_una_cuenta_pendiente_la_aprueba(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->pendiente()->create();

        $this->actingAs($admin)->patch(route('admin.users.role', $user), ['role' => 'admin']);
        $this->actingAs($admin)->patch(route('admin.users.role', $user), ['role' => 'user']);

        $this->assertTrue($user->fresh()->isApproved());
    }

    public function test_un_usuario_comun_no_puede_aprobar(): void
    {
        $user = User::factory()->create();
        $pendiente = User::factory()->pendiente()->create();

        $this->actingAs($user)->post(route('admin.users.approve', $pendiente))->assertForbidden();
        $this->actingAs($user)->delete(route('admin.users.reject', $pendiente))->assertForbidden();

        $this->assertNull($pendiente->fresh()->approved_at);
    }

    public function test_el_admin_ve_cuantas_cuentas_esperan(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        User::factory()->pendiente()->count(2)->create();

        $this->actingAs($admin)->get('/settings')->assertInertia(fn ($page) => $page->where('pendingUsers', 2));
    }
}
