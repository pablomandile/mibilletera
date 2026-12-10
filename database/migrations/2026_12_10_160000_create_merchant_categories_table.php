<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recordar la categoría de cada comercio al importar (BUSINESS_RULES.md §13):
 * - `imported_movements.comercio`: el nombre que trajo el reporte, para aprender
 *   también cuando la categoría se asigna después, editando el movimiento.
 * - `merchant_categories`: la última categoría que la persona le dio a cada
 *   comercio, por tipo (un nombre puede ser gasto e ingreso). `nombre` va
 *   normalizado (minúsculas, sin acentos ni espacios de más).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('imported_movements', function (Blueprint $table) {
            $table->string('comercio', 100)->nullable()->after('external_id');
        });

        Schema::create('merchant_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 10);
            $table->string('nombre', 100);
            $table->foreignId('category_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'type', 'nombre']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merchant_categories');

        Schema::table('imported_movements', function (Blueprint $table) {
            $table->dropColumn('comercio');
        });
    }
};
