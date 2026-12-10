<?php

namespace App\Services\Importacion;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lee un reporte de Mercado Pago en CSV y lo convierte en movimientos listos
 * para importar. Todo en memoria: el archivo no se guarda. Entiende dos:
 *
 * - **Resumen de cuenta** (`account_statement-….csv`): el recomendado. Trae
 *   todas las operaciones y, en TRANSACTION_TYPE, el concepto con el nombre del
 *   comercio o de la persona («Pago en tienda física Carrefour»). Importes con
 *   formato argentino (1.534.000,00) y fecha sin hora (RELEASE_DATE).
 * - **Liquidaciones** (`settlement_v2-….csv`): importe REAL_AMOUNT (ya incluye
 *   la comisión), fecha TRANSACTION_DATE; sin nombres y le faltan operaciones
 *   (transferencias enviadas, reservas).
 *
 * En los dos el número de operación es el mismo (REFERENCE_ID = SOURCE_ID), así
 * que la clave para no repetir, `{número}:{SETTLEMENT|REFUND}`, vale entre
 * ambos. Las filas con la misma clave se suman en un solo movimiento (así llegan
 * los rendimientos en el reporte de liquidaciones). Reglas en BUSINESS_RULES.md §13.
 */
class MercadoPagoCsv
{
    private const FORMATOS = [
        'resumen' => ['RELEASE_DATE', 'TRANSACTION_TYPE', 'REFERENCE_ID', 'TRANSACTION_NET_AMOUNT'],
        'liquidaciones' => ['SOURCE_ID', 'TRANSACTION_TYPE', 'TRANSACTION_DATE', 'REAL_AMOUNT'],
    ];

    /**
     * Conceptos del resumen de cuenta: lo que sigue al concepto es el nombre del
     * comercio o de la persona. Los más largos primero («Pago con QR» antes que «Pago»).
     */
    private const CONCEPTOS = [
        'Transferencia enviada' => 'transferencia',
        'Transferencia recibida' => 'transferencia',
        'Devolución de dinero' => 'devolucion',
        'Dinero reservado' => 'reserva',
        'Pago de servicio' => 'servicio',
        'Pago de suscripción' => 'suscripcion',
        'Pago con QR' => 'qr',
        'Pago en tienda física' => 'tienda',
        'Recarga de transporte' => 'recarga',
        'Compra de dólar MEP' => 'dolar',
        'Rendimientos' => 'rendimientos',
        'Pago' => 'pago',
    ];

    /**
     * Columnas opcionales del reporte de liquidaciones con el nombre del comercio
     * o de quien mandó la plata, en orden de preferencia.
     */
    private const COLUMNAS_COMERCIO = ['COUNTERPART_NAME', 'MERCHANT_NAME', 'STORE_NAME', 'POS_NAME', 'PAYER_NAME'];

    /**
     * @return list<array{external_id: string, type: string, amount: float, date: string, note: string, channel: string, etiqueta: string, comercio: ?string}>
     */
    public function parse(string $contenido, string $tz): array
    {
        $contenido = preg_replace('/^\xEF\xBB\xBF/', '', $contenido);
        if (! mb_check_encoding($contenido, 'UTF-8')) {
            $contenido = mb_convert_encoding($contenido, 'UTF-8', 'ISO-8859-1');
        }
        $lineas = preg_split('/\r\n|\r|\n/', trim((string) $contenido));

        if (! $lineas || trim($lineas[0]) === '') {
            $this->rechazar('El archivo está vacío.');
        }

        [$formato, $separador, $encabezado, $lineas] = $this->encabezado($lineas);

        $grupos = [];
        foreach ($lineas as $linea) {
            if (trim($linea) === '') {
                continue;
            }
            $valores = str_getcsv($linea, $separador);
            $fila = array_combine($encabezado, array_pad(array_slice($valores, 0, count($encabezado)), count($encabezado), ''));

            $leida = $formato === 'resumen' ? $this->filaResumen($fila) : $this->filaLiquidacion($fila, $tz);
            if ($leida === null) {
                continue;
            }

            $grupos[$leida['clave']] ??= $leida + ['total' => 0.0];
            $grupos[$leida['clave']]['total'] += $leida['importe'];
            $grupos[$leida['clave']]['comercio'] ??= $leida['comercio'];
        }

        $movimientos = [];
        foreach ($grupos as $clave => $grupo) {
            $total = round($grupo['total'], 2);
            if ($total == 0.0) {
                continue;
            }

            $type = $total < 0 ? 'expense' : 'income';
            [$channel, $etiqueta] = $grupo['canal'] ?? $this->canalLiquidacion($grupo['fila'], $grupo['tipo'], $type);
            $id = strstr($clave, ':', true);
            $comercio = $grupo['comercio'];

            $movimientos[] = [
                'external_id' => $clave,
                'type' => $type,
                'amount' => abs($total),
                'date' => $grupo['fecha'],
                // El número de operación permite buscar el movimiento en la app de MP.
                'note' => mb_substr(($comercio !== null ? $comercio.' · ' : '').$etiqueta.' · op. '.$id, 0, 255),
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

    /**
     * Busca la fila de encabezado de alguno de los formatos (el resumen de cuenta
     * arranca con un bloque de saldos antes de los movimientos).
     *
     * @return array{0: string, 1: string, 2: list<string>, 3: list<string>}
     */
    private function encabezado(array $lineas): array
    {
        foreach (array_slice($lineas, 0, 20, true) as $i => $linea) {
            $separador = substr_count($linea, ';') >= substr_count($linea, ',') ? ';' : ',';
            $columnas = array_map(fn ($c) => strtoupper(trim($c)), str_getcsv($linea, $separador));

            foreach (self::FORMATOS as $formato => $requeridas) {
                if (! array_diff($requeridas, $columnas)) {
                    return [$formato, $separador, $columnas, array_slice($lineas, $i + 1)];
                }
            }
        }

        $this->rechazar('Este archivo no parece un reporte de Mercado Pago (resumen de cuenta o liquidaciones).');
    }

    private function filaResumen(array $fila): ?array
    {
        $id = trim($fila['REFERENCE_ID']);
        $concepto = trim(preg_replace('/\s+/u', ' ', $fila['TRANSACTION_TYPE']) ?? '');
        if ($id === '' || $concepto === '') {
            return null;
        }

        [$channel, $etiqueta, $comercio] = $this->concepto($concepto);

        return [
            // Una devolución llega con el número de la compra: va aparte, como el
            // REFUND del reporte de liquidaciones.
            'clave' => $id.':'.($channel === 'devolucion' ? 'REFUND' : 'SETTLEMENT'),
            'importe' => $this->numero($fila['TRANSACTION_NET_AMOUNT']),
            'fecha' => $this->fechaSinHora($fila['RELEASE_DATE']),
            'canal' => [$channel, $etiqueta],
            'comercio' => $comercio,
        ];
    }

    /** @return array{0: string, 1: string, 2: ?string} canal, etiqueta y comercio */
    private function concepto(string $concepto): array
    {
        foreach (self::CONCEPTOS as $prefijo => $channel) {
            $largo = mb_strlen($prefijo);
            $inicio = mb_substr($concepto, 0, $largo);
            $siguiente = mb_substr($concepto, $largo, 1);

            if (mb_strtolower($inicio) === mb_strtolower($prefijo) && ($siguiente === '' || $siguiente === ' ')) {
                // «Pago Merpago*superlm»: el prefijo de MP no ayuda a reconocer el comercio.
                $resto = trim(preg_replace('/^merpago\*/i', '', trim(mb_substr($concepto, $largo))));

                return [$channel, $prefijo, $this->limpiarNombre($resto)];
            }
        }

        return ['otro', mb_substr($concepto, 0, 120), null];
    }

    private function filaLiquidacion(array $fila, string $tz): ?array
    {
        $id = trim($fila['SOURCE_ID']);
        $tipo = strtoupper(trim($fila['TRANSACTION_TYPE'])) ?: 'SETTLEMENT';
        if ($id === '') {
            return null;
        }

        $comercio = null;
        foreach (self::COLUMNAS_COMERCIO as $columna) {
            $comercio ??= $this->limpiarNombre((string) ($fila[$columna] ?? ''));
        }

        return [
            'clave' => $id.':'.$tipo,
            'importe' => $this->numero($fila['REAL_AMOUNT']),
            'fecha' => $this->fechaConHora($fila['TRANSACTION_DATE'], $tz),
            'fila' => $fila,
            'tipo' => $tipo,
            'comercio' => $comercio,
        ];
    }

    /** @return array{0: string, 1: string} canal (para la UI) y etiqueta de la nota */
    private function canalLiquidacion(array $fila, string $tipo, string $type): array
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

    private function limpiarNombre(string $valor): ?string
    {
        if (! mb_check_encoding($valor, 'UTF-8')) {
            $valor = mb_convert_encoding($valor, 'UTF-8', 'ISO-8859-1');
        }
        $valor = trim(preg_replace('/\s+/u', ' ', $valor) ?? '');

        return $valor === '' ? null : mb_substr($valor, 0, 100);
    }

    /** 1534000.00, -16800.00, 1.534.000,00 o 385,45. */
    private function numero(string $valor): float
    {
        $valor = str_replace([' ', '$'], '', trim($valor));
        $coma = strrpos($valor, ',');
        $punto = strrpos($valor, '.');

        if ($coma !== false && ($punto === false || $coma > $punto)) {
            // La coma es la de los decimales: los puntos son de miles.
            $valor = str_replace(['.', ','], ['', '.'], $valor);
        } elseif ($coma !== false) {
            $valor = str_replace(',', '', $valor);
        }

        return is_numeric($valor) ? (float) $valor : 0.0;
    }

    private function fechaConHora(string $valor, string $tz): string
    {
        try {
            return Carbon::parse(trim($valor))->setTimezone($tz)->format('Y-m-d H:i:s');
        } catch (Throwable) {
            $this->rechazar('El archivo tiene una fecha que no se entiende: '.$valor);
        }
    }

    /** El resumen de cuenta trae solo el día (01-11-2026), ya en hora argentina. */
    private function fechaSinHora(string $valor): string
    {
        $valor = trim($valor);
        foreach (['!d-m-Y', '!d/m/Y', '!Y-m-d'] as $formato) {
            try {
                $fecha = Carbon::createFromFormat($formato, $valor);
            } catch (Throwable) {
                continue;
            }
            if ($fecha && $fecha->format(ltrim($formato, '!')) === $valor) {
                return $fecha->format('Y-m-d H:i:s');
            }
        }

        $this->rechazar('El archivo tiene una fecha que no se entiende: '.$valor);
    }

    private function rechazar(string $mensaje): never
    {
        throw ValidationException::withMessages(['archivo' => $mensaje]);
    }
}
