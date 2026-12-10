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
     * Columnas opcionales con el nombre del comercio o de quien mandó la plata,
     * en orden de preferencia. El reporte básico no trae ninguna; si la persona
     * las agrega al configurar el reporte en Mercado Pago, se usan.
     */
    private const COLUMNAS_COMERCIO = ['COUNTERPART_NAME', 'MERCHANT_NAME', 'STORE_NAME', 'POS_NAME', 'PAYER_NAME'];

    /**
     * @return list<array{external_id: string, type: string, amount: float, date: string, note: string, channel: string, etiqueta: string, comercio: ?string}>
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
            $grupos[$clave] ??= ['fila' => $fila, 'tipo' => $tipo, 'total' => 0.0, 'comercio' => null];
            $grupos[$clave]['total'] += $this->numero($fila['REAL_AMOUNT']);
            $grupos[$clave]['comercio'] ??= $this->comercio($fila);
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
            $comercio = $grupo['comercio'];

            $movimientos[] = [
                'external_id' => $clave,
                'type' => $type,
                'amount' => abs($total),
                'date' => $this->fecha($grupo['fila']['TRANSACTION_DATE'], $tz),
                // El número de operación permite buscar el movimiento en la app de MP,
                // sobre todo cuando el reporte no trae el nombre del comercio.
                'note' => ($comercio !== null ? $comercio.' · ' : '').$etiqueta.' · op. '.$id,
                'channel' => $channel,
                'etiqueta' => $etiqueta,
                'comercio' => $comercio,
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

    private function comercio(array $fila): ?string
    {
        foreach (self::COLUMNAS_COMERCIO as $columna) {
            $valor = (string) ($fila[$columna] ?? '');
            if (! mb_check_encoding($valor, 'UTF-8')) {
                $valor = mb_convert_encoding($valor, 'UTF-8', 'ISO-8859-1');
            }
            $valor = trim(preg_replace('/\s+/u', ' ', $valor) ?? '');
            if ($valor !== '') {
                return mb_substr($valor, 0, 100);
            }
        }

        return null;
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
