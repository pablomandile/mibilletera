<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Cuándo un admin autorizó la cuenta. Null = pendiente: el middleware
 * `CuentaAprobada` no la deja usar la app hasta que la aprueben.
 *
 * Las cuentas que ya existían quedan aprobadas: la autorización es para las
 * que se den de alta de acá en adelante.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
        });

        DB::table('users')->update(['approved_at' => DB::raw('created_at')]);
        DB::table('users')->whereNull('approved_at')->update(['approved_at' => now()]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('approved_at');
        });
    }
};
