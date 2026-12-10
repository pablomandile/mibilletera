<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Estadísticas de uso para admins: SOLO TOTALES ANÓNIMOS.
 *
 * La política de privacidad promete no armar perfiles ni analizar cómo usa la
 * app cada persona, y que la administración no muestra movimientos. Por eso acá
 * todo sale agregado —cuántos, nunca quiénes— y nada de montos ni notas. Si
 * algún día se quiere ver algo por usuario, primero hay que cambiar la
 * política y subir `config('legales.version')`.
 *
 * «Activo» = cargó al menos un movimiento a mano en el período. Los que genera
 * la app sola (recurrentes, fijos, cuotas: `recurring_transaction_id`) no
 * cuentan, porque aparecen aunque nadie abra la app.
 */
class AdminStatsController extends Controller
{
    private const SEMANAS = 12;

    public function __invoke(): Response
    {
        $ahora = now();
        $conAcceso = $this->usuariosConAcceso()->pluck('id');
        $total = $conAcceso->count();

        return Inertia::render('Admin/Stats', [
            'kpis' => [
                'users' => $total,
                'pending' => User::whereNull('approved_at')->where('role', '<>', User::ROLE_ADMIN)->count(),
                'newLast30' => User::where('created_at', '>=', $ahora->copy()->subDays(30))->count(),
                'active7' => $this->activos($ahora->copy()->subDays(7)),
                'active30' => $this->activos($ahora->copy()->subDays(30)),
                'movementsLast30' => $this->manuales()->where('created_at', '>=', $ahora->copy()->subDays(30))->count(),
            ],
            'weekly' => $this->semanal($ahora),
            'engagement' => $this->intensidad($conAcceso->all(), $ahora->copy()->subDays(30)),
            'features' => $this->funciones($conAcceso->all()),
            'total' => $total,
        ]);
    }

    /** Las cuentas que pueden usar la app: las pendientes no cuentan. */
    private function usuariosConAcceso()
    {
        return User::query()->where(fn ($q) => $q
            ->whereNotNull('approved_at')
            ->orWhere('role', User::ROLE_ADMIN));
    }

    /** Movimientos cargados por una persona, no generados por la app. */
    private function manuales(): Builder
    {
        return DB::table('transactions')->whereNull('recurring_transaction_id');
    }

    private function activos(Carbon $desde): int
    {
        return $this->manuales()->where('created_at', '>=', $desde)->distinct()->count('user_id');
    }

    /**
     * Movimientos cargados y usuarios activos por semana (lunes a domingo), las
     * últimas 12. Se agrupa en PHP para no depender del dialecto de fechas de
     * cada base (MySQL en el server, SQLite en los tests).
     */
    private function semanal(Carbon $ahora): array
    {
        $inicio = $ahora->copy()->startOfWeek()->subWeeks(self::SEMANAS - 1);

        $filas = $this->manuales()
            ->where('created_at', '>=', $inicio)
            ->get(['user_id', 'created_at']);

        $semanas = [];
        for ($i = 0; $i < self::SEMANAS; $i++) {
            $lunes = $inicio->copy()->addWeeks($i);
            $semanas[$lunes->toDateString()] = [
                'label' => $lunes->translatedFormat('j M'),
                'movements' => 0,
                'users' => [],
            ];
        }

        foreach ($filas as $fila) {
            $clave = Carbon::parse($fila->created_at)->startOfWeek()->toDateString();
            if (isset($semanas[$clave])) {
                $semanas[$clave]['movements']++;
                $semanas[$clave]['users'][$fila->user_id] = true;
            }
        }

        return array_values(array_map(fn ($s) => [
            'label' => $s['label'],
            'movements' => $s['movements'],
            'users' => count($s['users']),
        ], $semanas));
    }

    /**
     * Cuántas personas cargaron 0, 1–9, 10–49 o 50+ movimientos en 30 días.
     * Un histograma, no una lista: dice cuánto se usa sin decir quién.
     */
    private function intensidad(array $ids, Carbon $desde): array
    {
        $porUsuario = $this->manuales()
            ->where('created_at', '>=', $desde)
            ->whereIn('user_id', $ids)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) as n')
            ->pluck('n', 'user_id');

        $tramos = [
            ['label' => 'Ninguno', 'min' => 0, 'max' => 0],
            ['label' => '1 a 9', 'min' => 1, 'max' => 9],
            ['label' => '10 a 49', 'min' => 10, 'max' => 49],
            ['label' => '50 o más', 'min' => 50, 'max' => PHP_INT_MAX],
        ];

        return array_map(function ($t) use ($ids, $porUsuario) {
            $count = collect($ids)->filter(function ($id) use ($t, $porUsuario) {
                $n = (int) ($porUsuario[$id] ?? 0);

                return $n >= $t['min'] && $n <= $t['max'];
            })->count();

            return ['label' => $t['label'], 'count' => $count];
        }, $tramos);
    }

    /**
     * Cuántas personas usaron cada función alguna vez.
     */
    private function funciones(array $ids): array
    {
        $usan = fn (string $tabla, ?callable $filtro = null) => DB::table($tabla)
            ->whereIn("{$tabla}.user_id", $ids)
            ->when($filtro !== null, fn ($q) => $filtro($q))
            ->distinct()
            ->count("{$tabla}.user_id");

        $features = [
            ['label' => 'Más de una cuenta', 'count' => DB::table('accounts')
                ->whereIn('user_id', $ids)->groupBy('user_id')->havingRaw('COUNT(*) > 1')->pluck('user_id')->count()],
            ['label' => 'Transferencias', 'count' => $usan('transactions', fn ($q) => $q->where('type', 'transfer'))],
            ['label' => 'Movimientos en otra moneda', 'count' => $usan('transactions', fn ($q) => $q
                ->join('users', 'users.id', '=', 'transactions.user_id')
                ->whereColumn('transactions.currency_code', '<>', 'users.default_currency'))],
            ['label' => 'Fotos de comprobantes', 'count' => $usan('transactions', fn ($q) => $q->whereNotNull('photo_path'))],
            ['label' => 'Categorías propias', 'count' => $usan('categories', fn ($q) => $q->where('is_system', false))],
            ['label' => 'Supercategorías', 'count' => $usan('supercategories')],
            ['label' => 'Presupuestos', 'count' => $usan('budgets')],
            ['label' => 'Gastos fijos', 'count' => $usan('recurring_transactions', fn ($q) => $q->where('kind', 'fixed'))],
            ['label' => 'Compras en cuotas', 'count' => $usan('recurring_transactions', fn ($q) => $q->where('kind', 'installments'))],
            ['label' => 'Movimientos recurrentes', 'count' => $usan('recurring_transactions', fn ($q) => $q->where('kind', 'manual'))],
            ['label' => 'Recordatorios', 'count' => $usan('reminders')],
            ['label' => 'Uso sin conexión', 'count' => $usan('sync_operations')],
            ['label' => 'Entra con Google', 'count' => DB::table('users')->whereIn('id', $ids)->whereNotNull('google_id')->count()],
        ];

        // De la más usada a la menos: es una lista para comparar.
        usort($features, fn ($a, $b) => $b['count'] <=> $a['count']);

        return $features;
    }
}
