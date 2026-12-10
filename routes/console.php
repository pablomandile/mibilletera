<?php

use Illuminate\Console\Command;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * Las tareas corren con `Schedule::call()` y no con `Schedule::command()`:
 * `command()` lanza otro PHP con proc_open, y en el hosting compartido de
 * Hostinger el límite de procesos lo rechaza cada tanto
 * (`posix_spawn() failed: Operation not permitted`). El log dice
 * `The command "... artisan reminders:dispatch" failed`, pero la tarea nunca
 * arrancó: en producción eso le pasaba a ~1 de cada 20 minutos. `call()` corre
 * en el mismo proceso. El `name()` es obligatorio para `withoutOverlapping()`.
 */
$tarea = fn (string $comando) => fn (): bool => Artisan::call($comando) === Command::SUCCESS;

// Genera las transacciones recurrentes cada día a las 00:05.
// En producción: un cron de hPanel con `schedule:run` cada minuto.
Schedule::call($tarea('recurring:run'))
    ->name('recurring:run')
    ->dailyAt('00:05')
    ->withoutOverlapping();

// Genera las alertas de recordatorios (campanita) cada minuto.
Schedule::call($tarea('reminders:dispatch'))
    ->name('reminders:dispatch')
    ->everyMinute()
    ->withoutOverlapping();

// Solo en la demo (APP_DEMO=true): vuelve a dejarla como nueva todas las noches.
Schedule::call($tarea('demo:reset'))
    ->name('demo:reset')
    ->dailyAt('04:00')
    ->when(fn () => config('demo.enabled'));
