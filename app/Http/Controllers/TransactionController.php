<?php

namespace App\Http\Controllers;

use App\Actions\TransactionActions;
use App\Actions\TransactionPaymentActions;
use App\Models\Currency;
use App\Models\Transaction;
use App\Services\DollarRates;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class TransactionController extends Controller
{
    /**
     * Pantalla "Agregar" (calculadora).
     */
    public function create()
    {
        return Inertia::render('Transactions/Create', $this->formProps());
    }

    /**
     * Misma pantalla, precargada con una transacción existente (modo edición).
     */
    public function edit(Transaction $transaction)
    {
        abort_unless($transaction->user_id === Auth::id(), 403);

        return Inertia::render('Transactions/Create', [
            ...$this->formProps(),
            'transaction' => [
                'id' => $transaction->id,
                'type' => $transaction->type,
                'amount' => (float) $transaction->amount,
                'account_id' => $transaction->account_id,
                'category_id' => $transaction->category_id,
                'to_account_id' => $transaction->to_account_id,
                'exchange_rate' => (float) $transaction->exchange_rate,
                'transfer_amount' => $transaction->transfer_amount !== null ? (float) $transaction->transfer_amount : null,
                'note' => $transaction->note,
                'transaction_date' => $transaction->transaction_date->format('Y-m-d'),
                'photo_url' => $transaction->photo_url,
                'currency_code' => $transaction->currency_code,
                'transfer_currency' => $transaction->transfer_currency,
                'is_fixed' => $transaction->isFixed(),
                'fixed_series' => $transaction->recurring?->kind === 'fixed',
                'is_paid' => $transaction->is_paid,
                'installment_number' => $transaction->installment_number,
                'installments_total' => $transaction->installments_total,
            ],
        ]);
    }

    public function store(Request $request, TransactionActions $actions)
    {
        $transaction = $actions->create(Auth::user(), $request->all(), $request->file('photo'));

        return redirect()->route('dashboard')->with('success', $transaction->type === 'transfer' ? 'Transferencia guardada.' : 'Transacción guardada.');
    }

    public function update(Request $request, Transaction $transaction, TransactionActions $actions)
    {
        abort_unless($transaction->user_id === Auth::id(), 403);

        $actions->update(Auth::user(), $transaction, $request->all(), $request->file('photo'));

        return redirect()->route('dashboard')->with('success', $transaction->type === 'transfer' ? 'Transferencia actualizada.' : 'Transacción actualizada.');
    }

    public function paid(Request $request, Transaction $transaction, TransactionPaymentActions $actions)
    {
        abort_unless($transaction->user_id === Auth::id(), 403);

        $actions->update(Auth::user(), $transaction, $request->all());

        return back()->with('success', $transaction->is_paid ? 'Marcado como pagado.' : 'Marcado como impago.');
    }

    public function destroy(Transaction $transaction, TransactionActions $actions)
    {
        abort_unless($transaction->user_id === Auth::id(), 403);

        $actions->delete(Auth::user(), $transaction);

        return back()->with('success', 'Transacción eliminada.');
    }

    /**
     * Buscar ingresos y gastos por la nota, en todas las fechas.
     */
    /**
     * Buscar ingresos y gastos de cualquier fecha: por texto en la nota y, en
     * las opciones avanzadas, por mes y por categoría (o «sin categoría»). Los
     * filtros se combinan; con alguno basta para buscar.
     */
    public function search(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        $query = trim((string) $request->query('q', ''));
        $month = (string) $request->query('month', '');
        $month = preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) ? $month : null;

        $categories = $user->categories()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->get(['id', 'type', 'name']);

        // Una categoría ajena o inexistente se ignora, igual que un mes mal escrito.
        $category = (string) $request->query('category', '');
        if ($category !== 'none' && ! $categories->contains('id', (int) $category)) {
            $category = null;
        }

        $limit = 200;
        $results = collect();
        $totals = null;

        if ($query !== '' || $month !== null || $category !== null) {
            $filtered = $user->transactions()->whereIn('type', ['income', 'expense']);

            if ($query !== '') {
                // % y _ son comodines de LIKE: si los escribe el usuario, se buscan literales.
                // Escape con '!' y no con '\': SQLite no tiene escape por defecto y MySQL
                // interpreta la barra dentro del literal, así que '\' no sirve en los dos.
                $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query).'%';
                $filtered->whereRaw("note like ? escape '!'", [$like]);
            }
            if ($month !== null) {
                $start = Carbon::createFromFormat('!Y-m', $month)->startOfMonth();
                $filtered->whereBetween('transaction_date', [$start, $start->copy()->endOfMonth()]);
            }
            if ($category === 'none') {
                $filtered->whereNull('category_id');
            } elseif ($category !== null) {
                // Con sus subcategorías, si tuviera.
                $filtered->where(fn ($q) => $q
                    ->where('category_id', (int) $category)
                    ->orWhereIn('category_id', $user->categories()->where('parent_id', (int) $category)->select('id')));
            }

            // Totales de todo lo encontrado (no solo de lo que se muestra), en la moneda base.
            $sums = (clone $filtered)
                ->selectRaw('type, sum(amount * exchange_rate) as total')
                ->groupBy('type')
                ->pluck('total', 'type');
            $totals = ['income' => round((float) ($sums['income'] ?? 0), 2), 'expense' => round((float) ($sums['expense'] ?? 0), 2)];

            $results = $filtered
                ->with([
                    'category:id,name,icon_type,icon_value,color',
                    'account:id,name',
                    'toAccount:id,name',
                    'recurring:id,kind,is_active',
                ])
                ->orderByDesc('transaction_date')
                ->orderByDesc('id')
                ->limit($limit + 1)
                ->get();
        }

        // Meses para elegir: desde el primer movimiento hasta hoy (o el último, si hay futuros).
        $range = $user->transactions()->toBase()->selectRaw('min(transaction_date) as first, max(transaction_date) as last')->first();
        $from = $range?->first ? Carbon::parse($range->first)->startOfMonth() : now()->startOfMonth();
        $to = $range?->last ? max(Carbon::parse($range->last)->startOfMonth(), now()->startOfMonth()) : now()->startOfMonth();
        $months = [];
        for ($m = $to->copy(); $m->gte($from); $m->subMonth()) {
            $months[] = $m->format('Y-m');
        }

        $symbols = Currency::pluck('symbol', 'code');

        return Inertia::render('Transactions/Search', [
            'query' => $query,
            'month' => $month,
            'category' => $category,
            'months' => $months,
            'categories' => $categories,
            'totals' => $totals,
            'transactions' => $results->take($limit)->map->toListItem()->values(),
            'truncated' => $results->count() > $limit,
            'baseSymbol' => $symbols[$user->default_currency] ?? '$',
            'symbols' => $symbols,
        ]);
    }

    // ----------------------------------------------------------------------

    private function formProps(): array
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        return [
            'categories' => $user->categories()
                ->whereNull('parent_id')
                ->orderBy('sort_order')
                ->get(['id', 'type', 'name', 'icon_type', 'icon_value', 'color']),
            'accounts' => $user->accounts()
                ->where('is_archived', false)
                ->orderBy('sort_order')
                ->get(['id', 'name', 'type', 'currency_code', 'color', 'icon', 'accepts_installments']),
            'currencies' => Currency::orderBy('code')->get(['code', 'name', 'symbol']),
            'defaultCurrency' => $user->default_currency,
            // El dólar que se precarga en un gasto y en un ingreso (Ajustes → Cotización del dólar).
            'dollarTypes' => [
                'expense' => DollarRates::typeFor('expense', $user),
                'income' => DollarRates::typeFor('income', $user),
            ],
        ];
    }
}
