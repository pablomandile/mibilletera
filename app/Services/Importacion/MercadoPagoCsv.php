<?php

namespace App\Services\Importacion;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lee el reporte de liquidaciones de Mercado Pago (settlement_v2, CSV con «;»)
 * y lo convierte en movimientos listos para importar. Todo en memoria: el
 * archivo no se guarda.
 *
 * Reglas (BUSINESS_RULES.md §13):
 * - Importe: REAL_AMOUNT, que ya incluye la comisión. Negativo = gasto,
 *   positivo = ingreso; se devuelve en valor absoluto.
 * - Fecha: TRANSACTION_DATE (cuándo se hizo la operación), pasada a la zona
 *   horaria de la persona.
 * - Las filas con el mismo SOURCE_ID y TRANSACTION_TYPE se suman en un solo
 *   movimiento: así llegan los rendimientos diarios (varias filas por día, a
 *   veces con el mismo importe repetido).
 * - La clave para no repetir es SOURCE_ID:TRANSACTION_TYPE.
 */
class MercadoPagoCsv
{
    private const REQUERIDAS = ['SOURCE_ID', 'TRANSACTION_TYPE', 'TRANSACTION_DATE', 'REAL_AMOUNT'];

    /**
     * @return list<array{external_id: string, type: string, amount: float, date: string, note: string, channel: string}>
     */
    public function parse(string $contenido, string $tz): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        $lineas = preg_split('/\r\n|\r|\n/', trim((string) $contenido));

        if (! $lineas || trim($lineas[0]) === '') {
            $this->rechazar('El archivo está vacío.');
        }

        $separador = substr_count($lineas[0], ';') >= substr_count($lineas[0], ',') ? ';' : ',';
        $encabezado = array_map(fn ($c) => strtoupper(trim($c)), str_getcsv(array_shift($lineas), $separador));

        if (array_diff(self::REQUERIDAS, $encabezado)) {
            $this->rechazar('Este archivo no parece un reporte de liquidaciones de Mercado Pago.');
        }

        $grupos = [];
        foreach ($lineas as $linea) {
            if (trim($linea) === '') {
                continue;
            }
            $valores = str_getcsv($linea, $separador);
            $fila = array_combine($encabezado, array_pad(array_slice($valores, 0, count($encabezado)), count($encabezado), ''));

            $id = trim($fila['SOURCE_ID']);
            $tipo = strtoupper(trim($fila['TRANSACTION_TYPE'])) ?: 'SETTLEMENT';
            if ($id === '') {
                continue;
            }

            $clave = $id.':'.$tipo;
            $grupos[$clave] ??= ['fila' => $fila, 'tipo' => $tipo, 'total' => 0.0];
            $grupos[$clave]['total'] += $this->numero($fila['REAL_AMOUNT']);
        }

        $movimientos = [];
        foreach ($grupos as $clave => $grupo) {
            $total = round($grupo['total'], 2);
            if ($total == 0.0) {
                continue;
            }

            $type = $total < 0 ? 'expense' : 'income';
            [$channel, $etiqueta] = $this->canal($grupo['fila'], $grupo['tipo'], $type);
            $id = strstr($clave, ':', true);

            $movimientos[] = [
                'external_id' => $clave,
                'type' => $type,
                'amount' => abs($total),
                'date' => $this->fecha($grupo['fila']['TRANSACTION_DATE'], $tz),
                // El número de operación permite buscar el comercio en la app de MP:
                // el reporte no trae el nombre.
                'note' => $etiqueta.' · op. '.$id,
                'channel' => $channel,
            ];
        }

        if ($movimientos === []) {
            $this->rechazar('El archivo no tiene movimientos.');
        }

        usort($movimientos, fn ($a, $b) => strcmp($b['date'], $a['date']));

        return $movimientos;
    }

    /** @return array{0: string, 1: string} canal (para la UI) y etiqueta de la nota */
    private function canal(array $fila, string $tipo, string $type): array
    {
        $metodo = strtolower(trim($fila['PAYMENT_METHOD_TYPE'] ?? ''));
        $unidad = strtolower(trim($fila['BUSINESS_UNIT'] ?? ''));
        $sub = strtolower(trim($fila['SUB_UNIT'] ?? ''));

        if ($tipo === 'REFUND') {
            return ['devolucion', 'Devolución Mercado Pago'];
        }
        if ($metodo === '' && $type === 'income') {
            return ['rendimientos', 'Rendimientos'];
        }
        if ($unidad === 'mercado libre') {
            return ['mercadolibre', 'Compra en Mercado Libre'];
        }
        if ($metodo === 'bank_transfer') {
            return ['transferencia', $type === 'income' ? 'Transferencia recibida' : 'Transferencia enviada'];
        }

        return match ($sub) {
            'qr' => ['qr', 'Pago con QR'],
            'checkouts' => ['online', 'Compra online'],
            'wallet' => ['wallet', 'Pago Mercado Pago'],
            default => $type === 'income'
                ? ['recibido', 'Dinero recibido']
                : ['enviado', 'Pago o transferencia'],
        };
    }

    private function numero(string $valor): float
    {
        $valor = trim($valor);
        if (! str_contains($valor, '.') && str_contains($valor, ',')) {
            $valor = str_replace(',', '.', $valor);
        }

        return is_numeric($valor) ? (float) $valor : 0.0;
    }

    private function fecha(string $valor, string $tz): string
    {
        try {
            return Carbon::parse(trim($valor))->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            $this->rechazar('El archivo tiene una fecha que no se entiende: '.$valor);
        }
    }

    private function rechazar(string $mensaje): never
    {
        throw ValidationException::withMessages(['archivo' => $mensaje]);
    }
}
