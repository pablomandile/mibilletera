<?php

namespace Tests\Feature;

use Illuminate\Console\Scheduling\CallbackEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ScheduleTest extends TestCase
{
    use RefreshDatabase;

    private function eventos()
    {
        return collect(app(Schedule::class)->events())->keyBy->description;
    }

    /**
     * En Hostinger, `Schedule::command()` falla al lanzar el proceso hijo
     * (posix_spawn) y la tarea no corre. Todas van en el mismo proceso.
     */
    public function test_las_tareas_corren_en_el_mismo_proceso(): void
    {
        $eventos = $this->eventos();

        $this->assertEqualsCanonicalizing(
            ['recurring:run', 'reminders:dispatch', 'demo:reset'],
            $eventos->keys()->all(),
        );

        foreach ($eventos as $nombre => $evento) {
            $this->assertInstanceOf(CallbackEvent::class, $evento, "{$nombre} lanza un proceso aparte");
        }

        $this->assertSame('* * * * *', $eventos['reminders:dispatch']->expression);
        $this->assertSame('5 0 * * *', $eventos['recurring:run']->expression);
    }

    public function test_la_tarea_de_recordatorios_corre_el_comando(): void
    {
        $evento = $this->eventos()['reminders:dispatch'];

        $evento->run($this->app);

        $this->assertSame(0, $evento->exitCode);
    }
}
