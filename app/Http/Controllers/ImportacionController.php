<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\MerchantCategory;
use App\Services\Importacion\MercadoPagoCsv;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Importar movimientos desde el reporte de Mercado Pago, en tres pasos:
 * subir el archivo (index → leer), revisar lo nuevo (revisar) e importar
 * (confirmar). Lo leído queda en la sesión entre el segundo y el tercer paso,
 * así los importes y las fechas nunca vienen del navegador.
 *
 * Reglas en BUSINESS_RULES.md §13.
 */
class ImportacionController extends Controller
{
    private const SOURCE = 'mercadopago';

    private const SESION = 'importacion.mp';

    public function index(Request $request): Response
    {
        $cuentas = $request->user()->accounts()
            ->where('is_archived', false)
            ->orderBy('sort_order')
            ->get(['id', 'name', 'currency_code']);

        $sugerida = $cuentas->first(fn ($c) => str_contains(mb_strtolower($c->name), 'mercado'));

        return Inertia::render('Importar/Index', [
            'accounts' => $cuentas,
            'defaultAccountId' => $sugerida?->id,
        ]);
    }

    public function leer(Request $request, MercadoPagoCsv $lector): RedirectResponse
    {
        $user = $request->user();

        $data = $request->validate([
            'archivo' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
            'account_id' => ['required', Rule::exists('accounts', 'id')->where('user_id', $user->id)],
            'preguntar' => ['nullable', 'boolean'],
        ], [
            'archivo.required' => 'Elegí el archivo CSV que bajaste de Mercado Pago.',
            'archivo.mimes' => 'El archivo tiene que ser un CSV.',
            'account_id.required' => 'Elegí a qué cuenta van los movimientos.',
        ]);

        $cuenta = Account::where('user_id', $user->id)->findOrFail($data['account_id']);
        if ($cuenta->currency_code !== 'ARS') {
            throw ValidationException::withMessages([
                'account_id' => 'El reporte de Mercado Pago está en pesos: elegí una cuenta en ARS.',
            ]);
        }

        $filas = $lector->parse(
            $request->file('archivo')->get(),
            $user->timezone ?: 'America/Argentina/Buenos_Aires',
        );

        $yaImportadas = $user->importedMovements()
            ->where('source', self::SOURCE)
            ->whereIn('external_id', array_column($filas, 'external_id'))
            ->get()
            ->keyBy('external_id');

        $nuevas = array_values(array_filter($filas, fn ($f) => ! $yaImportadas->has($f['external_id'])));
        $completados = $this->completarNombres($user, $filas, $yaImportadas);
        $avisoCompletados = $completados === 0 ? null : ($completados === 1
            ? 'Se completó el nombre de 1 movimiento que ya estaba importado.'
            : "Se completó el nombre de {$completados} movimientos que ya estaban importados.");

        if ($nuevas === []) {
            return back()->with('success', trim('No hay movimientos nuevos en este archivo: ya estaban todos importados. '.$avisoCompletados));
        }

        $request->session()->put(self::SESION, [
            'account_id' => $cuenta->id,
            'preguntar' => (bool) ($data['preguntar'] ?? false),
            'repetidas' => count($filas) - count($nuevas),
            'filas' => $nuevas,
        ]);

        return redirect()->route('importar.revisar')->with('success', $avisoCompletados);
    }

    /**
     * Si una operación ya importada (p. ej. desde el reporte de liquidaciones, que
     * no trae nombres) llega ahora con el nombre del comercio, se lo agrega: a la
     * nota, si sigue siendo la que puso la importación, y a lo recordado, si el
     * movimiento ya tiene categoría.
     */
    private function completarNombres($user, array $filas, $yaImportadas): int
    {
        $completados = 0;

        DB::transaction(function () use ($user, $filas, $yaImportadas, &$completados) {
            foreach ($filas as $fila) {
                $registro = $yaImportadas->get($fila['external_id']);
                if (! $registro || $registro->comercio !== null || $fila['comercio'] === null) {
                    continue;
                }

                $registro->update(['comercio' => $fila['comercio']]);
                $movimiento = $registro->transaction;
                if (! $movimiento) {
                    continue;
                }

                $op = ' · op. '.strstr($fila['external_id'], ':', true);
                if ($movimiento->note !== null && str_ends_with($movimiento->note, $op) && ! str_starts_with($movimiento->note, $fila['comercio'].' · ')) {
                    $movimiento->update(['note' => mb_substr($fila['comercio'].' · '.$movimiento->note, 0, 255)]);
                }
                if ($movimiento->category_id && $movimiento->type !== 'transfer') {
                    MerchantCategory::recordar($user, $movimiento->type, $fila['comercio'], $movimiento->category_id);
                }
                $completados++;
            }
        });

        return $completados;
    }

    public function revisar(Request $request): Response|RedirectResponse
    {
        $lote = $request->session()->get(self::SESION);
        if (! $lote) {
            return redirect()->route('importar.index');
        }

        $user = $request->user();
        $categorias = $user->categories()
            ->whereNull('parent_id')
            ->orderBy('sort_order')
            ->get(['id', 'type', 'name', 'icon_type', 'icon_value', 'color']);

        // La categoría que la persona ya le dio a ese comercio se precarga siempre,
        // pregunte o no; si ya no existe (o no es de primer nivel), no.
        $vigentes = $categorias->pluck('id')->flip();
        $recordadas = array_filter(
            MerchantCategory::para($user, $lote['filas']),
            fn ($id) => isset($vigentes[$id]),
        );

        // Sugerencia para los rendimientos al preguntar: la categoría de ingreso «Intereses», si existe.
        $intereses = $categorias->first(fn ($c) => $c->type === 'income' && mb_strtolower($c->name) === 'intereses');

        $filas = array_map(fn ($f) => $f + [
            // Plata apartada en una reserva de MP: sigue siendo tuya, se ofrece destildada.
            'incluir' => $f['channel'] !== 'reserva',
            'category_id' => $recordadas[$f['external_id']]
                ?? ($lote['preguntar'] && $f['channel'] === 'rendimientos' ? $intereses?->id : null),
        ], $lote['filas']);

        return Inertia::render('Importar/Revisar', [
            'filas' => $filas,
            'repetidas' => $lote['repetidas'],
            'preguntar' => $lote['preguntar'],
            'account' => Account::where('user_id', $user->id)->find($lote['account_id'], ['id', 'name']),
            // Sin preguntar, alcanzan las recordadas: para mostrar su nombre en la fila.
            'categories' => $lote['preguntar'] ? $categorias : $categorias->whereIn('id', array_values($recordadas))->values(),
        ]);
    }

    public function confirmar(Request $request): RedirectResponse
    {
        $lote = $request->session()->get(self::SESION);
        if (! $lote) {
            return redirect()->route('importar.index')
                ->with('error', 'La importación venció o ya se hizo. Volvé a subir el archivo.');
        }

        $user = $request->user();
        $data = $request->validate([
            'filas' => ['present', 'array'],
            'filas.*.external_id' => ['required', 'string'],
            'filas.*.incluir' => ['required', 'boolean'],
            'filas.*.category_id' => ['nullable', 'integer'],
        ]);

        $elecciones = collect($data['filas'])->keyBy('external_id');
        $tiposDeCategoria = $user->categories()->pluck('type', 'id');
        $cuenta = Account::where('user_id', $user->id)->findOrFail($lote['account_id']);

        // Validar todo antes de escribir nada.
        foreach ($lote['filas'] as $fila) {
            $categoria = $elecciones[$fila['external_id']]['category_id'] ?? null;
            if ($categoria !== null && ($tiposDeCategoria[$categoria] ?? null) !== $fila['type']) {
                throw ValidationException::withMessages([
                    'filas' => 'Una de las categorías elegidas no corresponde a ese movimiento.',
                ]);
            }
        }

        $importados = 0;
        $sinCategoria = 0;
        $ultimaFecha = null;

        DB::transaction(function () use ($lote, $elecciones, $user, $cuenta, &$importados, &$sinCategoria, &$ultimaFecha) {
            foreach ($lote['filas'] as $fila) {
                $eleccion = $elecciones[$fila['external_id']] ?? null;
                // Una fila que no vino en el envío se importa sin categoría.
                $incluir = $eleccion === null || (bool) $eleccion['incluir'];
                $categoria = $eleccion['category_id'] ?? null;

                try {
                    DB::transaction(function () use ($user, $cuenta, $fila, $incluir, $categoria) {
                        $movimiento = $incluir ? $user->transactions()->create([
                            'account_id' => $cuenta->id,
                            'category_id' => $categoria,
                            'type' => $fila['type'],
                            'amount' => $fila['amount'],
                            'currency_code' => 'ARS',
                            'exchange_rate' => 1,
                            'note' => $fila['note'],
                            'transaction_date' => $fila['date'],
                            'is_paid' => true,
                        ]) : null;

                        $user->importedMovements()->create([
                            'source' => self::SOURCE,
                            'external_id' => $fila['external_id'],
                            'comercio' => $fila['comercio'] ?? null,
                            'transaction_id' => $movimiento?->id,
                        ]);

                        // La próxima vez, ese comercio viene con esta categoría.
                        if ($movimiento && $categoria !== null && ($fila['comercio'] ?? null) !== null) {
                            MerchantCategory::recordar($user, $fila['type'], $fila['comercio'], (int) $categoria);
                        }
                    });
                } catch (UniqueConstraintViolationException) {
                    // Ya importada (doble envío o dos pestañas): se saltea.
                    continue;
                }

                if ($incluir) {
                    $importados++;
                    $sinCategoria += $categoria === null ? 1 : 0;
                    $ultimaFecha = max($ultimaFecha ?? '', $fila['date']);
                }
            }
        });

        $request->session()->forget(self::SESION);

        $mensaje = match (true) {
            $importados === 0 => 'No se importó ningún movimiento.',
            $importados === 1 => 'Se importó 1 movimiento',
            default => "Se importaron {$importados} movimientos",
        };
        if ($importados > 0 && $sinCategoria > 0) {
            $mensaje .= " ({$sinCategoria} sin categoría)";
        }
        if ($importados > 0) {
            $mensaje .= '.';
        }

        return redirect()->route('dashboard', array_filter([
            'month' => $ultimaFecha ? Carbon::parse($ultimaFecha)->format('Y-m') : null,
            'type' => $sinCategoria > 0 ? 'uncategorized' : null,
        ]))->with('success', $mensaje);
    }

    public function cancelar(Request $request): RedirectResponse
    {
        $request->session()->forget(self::SESION);

        return redirect()->route('importar.index');
    }
}
