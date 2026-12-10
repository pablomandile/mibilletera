<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminStatsTest extends TestCase
{
    use RefreshDatabase;

    private function movimiento(User $user, array $extra = []): void
    {
        $user->transactions()->create([
            'account_id' => $user->accounts()->first()->id,
            'category_id' => $user->categories()->where('type', 'expense')->first()->id,
            'type' => 'expense',
            'amount' => 98765.43,
            'currency_code' => 'ARS',
            'exchange_rate' => 1,
            'transaction_date' => now(),
            'note' => 'nota-secreta',
            ...$extra,
        ]);
    }

    public function test_solo_un_admin_ve_las_estadisticas(): void
    {
        $this->actingAs(User::factory()->create())->get('/admin/stats')->assertForbidden();
        $this->actingAs(User::factory()->create(['role' => 'admin']))->get('/admin/stats')->assertOk();
    }

    public function test_cuenta_activos_movimientos_y_funciones(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $ana = User::factory()->create();
        $beto = User::factory()->create();
        User::factory()->pendiente()->create();

        // Ana: 12 movimientos esta semana, uno en dólares, y un presupuesto.
        foreach (range(1, 11) as $i) {
            $this->movimiento($ana);
        }
        $this->movimiento($ana, ['currency_code' => 'USD']);
        $ana->budgets()->create(['amount' => 1000, 'currency_code' => 'ARS', 'period' => 'monthly']);

        // Beto: uno hace 20 días, y uno que generó la app (no cuenta).
        $this->travelTo(now()->subDays(20), fn () => $this->movimiento($beto));
        $serie = $beto->recurringTransactions()->create([
            'account_id' => $beto->accounts()->first()->id, 'type' => 'expense', 'amount' => 10,
            'currency_code' => 'ARS', 'exchange_rate' => 1, 'frequency' => 'monthly', 'interval' => 1,
            'next_run_date' => now()->addMonth()->toDateString(), 'kind' => 'fixed',
        ]);
        $this->movimiento($beto, ['recurring_transaction_id' => $serie->id]);

        $this->actingAs($admin)->get('/admin/stats')->assertInertia(fn ($page) => $page
            ->component('Admin/Stats')
            ->where('kpis.users', 3)
            ->where('kpis.pending', 1)
            ->where('kpis.active7', 1)
            ->where('kpis.active30', 2)
            ->where('kpis.movementsLast30', 13)
            ->where('total', 3)
            ->where('weekly', fn ($w) => count($w) === 12 && $w[11]['movements'] === 12 && $w[11]['users'] === 1)
            ->where('engagement', fn ($e) => collect($e)->pluck('count', 'label')->all() === [
                'Ninguno' => 1, '1 a 9' => 1, '10 a 49' => 1, '50 o más' => 0,
            ])
            ->where('features', fn ($f) => ($c = collect($f)->pluck('count', 'label'))
                && $c['Presupuestos'] === 1
                && $c['Movimientos en otra moneda'] === 1
                && $c['Gastos fijos'] === 1
                && $c['Recordatorios'] === 0)
        );
    }

    /**
     * La política de privacidad promete no analizar a cada persona: la página
     * no puede llevar nombres, emails, montos ni notas.
     */
    public function test_no_expone_datos_de_ninguna_persona(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $user = User::factory()->create(['name' => 'Zoe Persona', 'email' => 'zoe@example.com']);
        $this->movimiento($user);

        $props = json_encode($this->actingAs($admin)->get('/admin/stats')->viewData('page')['props']);

        foreach (['Zoe Persona', 'zoe@example.com', '98765', 'nota-secreta'] as $dato) {
            $this->assertStringNotContainsString($dato, str_replace($admin->email, '', $props));
        }
    }
}
