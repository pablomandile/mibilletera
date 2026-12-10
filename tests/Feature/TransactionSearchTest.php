<?php

namespace Tests\Feature;

use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionSearchTest extends TestCase
{
    use RefreshDatabase;

    private function addTransaction(User $user, string $type, string $note, string $date = '2026-07-17', array $extra = []): void
    {
        $account = $user->accounts()->first();
        $category = $user->categories()->where('type', $type === 'transfer' ? 'expense' : $type)->first();

        $user->transactions()->create([
            'account_id' => $account->id,
            'category_id' => $type === 'transfer' ? null : $category->id,
            'type' => $type,
            'amount' => 1000,
            'currency_code' => 'ARS',
            'exchange_rate' => 1,
            'note' => $note,
            'transaction_date' => $date,
            ...$extra,
        ]);
    }

    public function test_finds_income_and_expenses_by_note_across_months(): void
    {
        $user = User::factory()->create();
        $this->addTransaction($user, 'expense', 'Supermercado Coto', '2025-03-02');
        $this->addTransaction($user, 'income', 'Reintegro supermercado', '2026-07-17');
        $this->addTransaction($user, 'expense', 'Nafta');
        $this->addTransaction($user, 'transfer', 'Supermercado a ahorro', '2026-07-17', [
            'to_account_id' => $user->accounts()->create(['name' => 'Ahorro', 'type' => 'bank', 'currency_code' => 'ARS'])->id,
        ]);

        $this->actingAs($user)
            ->get('/transactions/search?q=supermercado')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Transactions/Search')
                ->where('query', 'supermercado')
                ->has('transactions', 2)
                ->where('transactions.0.note', 'Reintegro supermercado')
                ->where('transactions.1.note', 'Supermercado Coto'));
    }

    public function test_does_not_show_other_users_transactions(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->addTransaction($other, 'expense', 'Supermercado');

        $this->actingAs($user)
            ->get('/transactions/search?q=supermercado')
            ->assertInertia(fn (Assert $page) => $page->has('transactions', 0));
    }

    public function test_like_wildcards_are_searched_literally(): void
    {
        $user = User::factory()->create();
        $this->addTransaction($user, 'expense', 'Descuento 10% off');
        $this->addTransaction($user, 'expense', 'Cualquier cosa');

        $this->actingAs($user)
            ->get('/transactions/search?q=%25')
            ->assertInertia(fn (Assert $page) => $page
                ->has('transactions', 1)
                ->where('transactions.0.note', 'Descuento 10% off'));
    }

    public function test_empty_query_returns_no_results(): void
    {
        $user = User::factory()->create();
        $this->addTransaction($user, 'expense', 'Supermercado');

        $this->actingAs($user)
            ->get('/transactions/search')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('query', '')->has('transactions', 0));
    }
    public function test_filters_by_month_and_category_with_or_without_text(): void
    {
        $user = User::factory()->create();
        [$super, $otra] = $user->categories()->where('type', 'expense')->take(2)->get()->all();
        $this->addTransaction($user, 'expense', 'Coto', '2026-11-03', ['category_id' => $super->id, 'amount' => 500]);
        $this->addTransaction($user, 'expense', 'Coto', '2026-11-30 21:00:00', ['category_id' => $super->id, 'amount' => 10, 'currency_code' => 'USD', 'exchange_rate' => 1500]);
        $this->addTransaction($user, 'expense', 'Coto', '2026-10-31', ['category_id' => $super->id]);
        $this->addTransaction($user, 'expense', 'Farmacia', '2026-11-05', ['category_id' => $otra->id]);
        $this->addTransaction($user, 'income', 'Sueldo', '2026-11-01');

        $this->actingAs($user);

        // Solo el mes: todos los ingresos y gastos de noviembre, con los totales en pesos.
        $this->get('/transactions/search?month=2026-11')->assertInertia(fn (Assert $page) => $page
            ->where('month', '2026-11')
            ->has('transactions', 4)
            ->where('totals.expense', 1000 + 500 + 15000)
            ->where('totals.income', 1000));

        // Mes y categoría.
        $this->get('/transactions/search?month=2026-11&category='.$super->id)->assertInertia(fn (Assert $page) => $page
            ->where('category', (string) $super->id)
            ->has('transactions', 2)
            ->where('totals.expense', 15500));

        // Categoría con texto, de cualquier mes.
        $this->get('/transactions/search?q=coto&category='.$super->id)->assertInertia(fn (Assert $page) => $page->has('transactions', 3));
        $this->get('/transactions/search?q=coto&category='.$otra->id)->assertInertia(fn (Assert $page) => $page->has('transactions', 0));
    }

    public function test_filters_uncategorized_and_ignores_invalid_filters(): void
    {
        $user = User::factory()->create();
        $this->addTransaction($user, 'expense', 'Importado', '2026-11-03', ['category_id' => null]);
        $this->addTransaction($user, 'expense', 'Con categoría', '2026-11-03');
        $ajena = User::factory()->create()->categories()->first();

        $this->actingAs($user)->get('/transactions/search?category=none')->assertInertia(fn (Assert $page) => $page
            ->where('category', 'none')
            ->has('transactions', 1)
            ->where('transactions.0.note', 'Importado'));

        // Una categoría ajena o un mes inválido no filtran: sin texto, no se busca nada.
        $this->get('/transactions/search?category='.$ajena->id.'&month=2026-13')->assertInertia(fn (Assert $page) => $page
            ->where('category', null)
            ->where('month', null)
            ->where('totals', null)
            ->has('transactions', 0));
    }

    public function test_offers_the_months_from_the_first_movement(): void
    {
        $this->travelTo('2026-12-31 10:00:00');
        $user = User::factory()->create();
        $this->addTransaction($user, 'expense', 'Viejo', '2026-09-15');

        // El 31, «2026-02» sigue siendo febrero (no se desborda a marzo).
        $this->actingAs($user)->get('/transactions/search?month=2026-02')->assertInertia(fn (Assert $page) => $page
            ->where('months', ['2026-12', '2026-11', '2026-10', '2026-09'])
            ->where('month', '2026-02')
            ->has('transactions', 0));
    }
}
