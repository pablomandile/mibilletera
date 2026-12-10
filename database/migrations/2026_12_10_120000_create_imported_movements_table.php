<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de las operaciones ya importadas desde un archivo (hoy, el reporte de
 * Mercado Pago). Es lo que impide repetir un movimiento al reimportar.
 *
 * Vive aparte de `transactions` a propósito: si la persona destilda una fila o
 * borra después el movimiento importado, la operación sigue registrada
 * (`transaction_id` queda en null) y no vuelve a aparecer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('imported_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 20);
            $table->string('external_id', 64);
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'source', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('imported_movements');
    }
};
