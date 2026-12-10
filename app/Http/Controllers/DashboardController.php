<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        $month = $request->query('month');
        $date = $month
            ? Carbon::createFromFormat('!Y-m', $month)->startOfMonth()
            : now()->startOfMonth();

        $start = $date->copy()->startOfMonth();
        $end = $date->copy()->endOfMonth();

        // Filtro del listado (los totales siguen siendo los del mes completo).
        // `unpaid`: solo los gastos fijos que falta pagar (segundo toque en Gastos).
        // `uncategorized`: gastos e ingresos sin categoría (p. ej. recién importados).
        $filter = $request->query('type');
        if (! in_array($filter, ['income', 'expense', 'transfer', 'unpaid', 'uncategorized'], true)) {
            $filter = null;
        }

        $transactions = $user->transactions()
            ->with([
                'category:id,name,icon_type,icon_value,color',
                'account:id,name',
                'toAccount:id,name',
                'recurring:id,kind,is_active',
            ])
            ->whereBetween('transaction_date', [$start, $end])
            ->orderByDesc('transaction_date')
            ->orderByDesc('id')
            ->get();

        // Totales convertidos a la moneda base (amount * exchange_rate).
        $income = (float) $transactions->where('type', 'income')->sum(fn ($t) => $t->base_amount);
        $expense = (float) $transactions->where('type', 'expense')->sum(fn ($t) => $t->base_amount);

        // Subtotales del separador de cada día. Se calculan sobre la colección sin
        // filtrar: igual que los totales del mes, el filtro del listado no los toca.
        $dayTotals = $transactions
            ->groupBy(fn ($t) => $t->transaction_date->format('Y-m-d'))
            ->map(fn ($ofDay) => [
                'income' => (float) $ofDay->where('type', 'income')->sum(fn ($t) => $t->base_amount),
                'expense' => (float) $ofDay->where('type', 'expense')->sum(fn ($t) => $t->base_amount),
            ]);

        $symbols = Currency::pluck('symbol', 'code');

        $visible = match ($filter) {
            null => $transactions,
            'unpaid' => $transactions
                ->filter(fn ($t) => $t->type === 'expense' && $t->inFixedSeries() && ! $t->is_paid)
                ->values(),
            'uncategorized' => $transactions
                ->filter(fn ($t) => $t->type !== 'transfer' && $t->category_id === null)
                ->values(),
            default => $transactions->where('type', $filter)->values(),
        };

        return Inertia::render('Dashboard', [
            'transactions' => $visible->map->toListItem(),
            'period' => [
                'month' => $date->format('Y-m'),
                'label' => ucfirst($date->translatedFormat('F Y')),
                'prev' => $date->copy()->subMonth()->format('Y-m'),
                'next' => $date->copy()->addMonth()->format('Y-m'),
                'isCurrent' => $date->isSameMonth(now()),
            ],
            'totals' => [
                'income' => $income,
                'expense' => $expense,
                'balance' => $income - $expense,
            ],
            'dayTotals' => $dayTotals,
            'filter' => $filter,
            'uncategorizedCount' => $transactions
                ->filter(fn ($t) => $t->type !== 'transfer' && $t->category_id === null)
                ->count(),
            'baseSymbol' => $symbols[$user->default_currency] ?? '$',
            'symbols' => $symbols,
        ]);
    }
}
