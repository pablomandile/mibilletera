<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Una operación de un archivo importado (p. ej. un pago del reporte de Mercado
 * Pago). `transaction_id` es null si se omitió al importar o si después se borró
 * el movimiento: igual queda registrada para no volver a ofrecerla. `comercio`
 * es el nombre que traía el reporte, si lo traía.
 */
class ImportedMovement extends Model
{
    protected $fillable = ['user_id', 'source', 'external_id', 'comercio', 'transaction_id'];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
