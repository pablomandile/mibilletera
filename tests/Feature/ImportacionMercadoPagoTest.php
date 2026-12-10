<?php

namespace Tests\Feature;

use App\Models\Transaction;
use App\Models\User;
use App\Services\Importacion\MercadoPagoCsv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ImportacionMercadoPagoTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADO = 'SOURCE_ID;PAYMENT_METHOD_TYPE;TRANSACTION_TYPE;TRANSACTION_AMOUNT;TRANSACTION_DATE;FEE_AMOUNT;SETTLEMENT_DATE;REAL_AMOUNT;TAXES_AMOUNT;BUSINESS_UNIT;SUB_UNIT;MONEY_RELEASE_DATE';

    /** Filas reales del reporte (primera quincena y segunda). */
    private const PRIMERA = [
        '188798614435;available_money;SETTLEMENT;-16800.00;2026-11-15T21:42:15.000-03:00;-450.00;2026-11-15T21:42:15.000-03:00;-17250.00;0.00;Mercado Libre;;2026-12-13T21:42:15.000-03:00',
        '188979819793;bank_transfer;SETTLEMENT;39000.00;2026-11-16T22:21:54.000-03:00;0.00;2026-11-16T22:21:54.000-03:00;39000.00;0.00;;;2026-11-16T22:21:54.000-03:00',
        '1753770162403;;SETTLEMENT;206.31;2026-11-27T00:23:34.000-03:00;0.00;2026-11-27T00:23:34.000-03:00;206.31;0.00;;;',
        '1753770162403;;SETTLEMENT;228.54;2026-11-27T00:23:34.000-03:00;0.00;2026-11-27T00:23:34.000-03:00;228.54;0.00;;;',
        '1753770162403;;SETTLEMENT;0.40;2026-11-27T00:23:34.000-03:00;0.00;2026-11-27T00:23:34.000-03:00;0.40;0.00;;;',
        '1753770162403;;SETTLEMENT;0.40;2026-11-27T00:23:34.000-03:00;0.00;2026-11-27T00:23:34.000-03:00;0.40;0.00;;;',
    ];

    private const SEGUNDA = [
        '191482085777;available_money;SETTLEMENT;-11000.00;2026-11-30T21:30:34.000-03:00;0.00;2026-11-30T21:30:35.000-03:00;-11000.00;0.00;Mercado Pago;QR;2026-11-30T21:30:34.000-03:00',
        '192538651664;available_money;SETTLEMENT;-5000.00;2026-11-30T17:09:31.000-03:00;0.00;2026-11-30T17:09:33.000-03:00;-5000.00;0.00;Mercado Pago;Wallet;2026-12-01T16:13:29.000-03:00',
    ];

    private function csv(array $filas, bool $bom = false): UploadedFile
    {
        $contenido = ($bom ? "\xEF\xBB\xBF" : '').self::ENCABEZADO."\n".implode("\n", $filas)."\n";

        return UploadedFile::fake()->createWithContent('settlement_v2-1-manual.csv', $contenido);
    }

    private function usuario(): User
    {
        $user = User::factory()->create(['timezone' => 'America/Argentina/Buenos_Aires']);
        $user->accounts()->create(['name' => 'Mercado Pago', 'type' => 'other', 'currency_code' => 'ARS', 'initial_balance' => 0]);

        return $user;
    }

    private function cuenta(User $user)
    {
        return $user->accounts()->where('name', 'Mercado Pago')->first();
    }

    /** Sube el archivo y confirma; $elecciones: external_id => [incluir, category_id]. */
    private function importar(User $user, array $filas, bool $preguntar = false, array $elecciones = [])
    {
        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => $this->csv($filas), 'account_id' => $this->cuenta($user)->id, 'preguntar' => $preguntar ? 1 : 0])
            ->assertRedirect(route('importar.revisar'));

        $lote = session('importacion.mp');

        return $this->post(route('importar.confirmar'), [
            'filas' => array_map(fn ($f) => [
                'external_id' => $f['external_id'],
                'incluir' => $elecciones[$f['external_id']]['incluir'] ?? true,
                'category_id' => $elecciones[$f['external_id']]['category_id'] ?? null,
            ], $lote['filas']),
        ]);
    }

    public function test_lee_el_reporte_suma_rendimientos_e_incluye_comisiones(): void
    {
        $contenido = "\xEF\xBB\xBF".self::ENCABEZADO."\n".implode("\n", self::PRIMERA);
        $filas = collect((new MercadoPagoCsv)->parse($contenido, 'America/Argentina/Buenos_Aires'))->keyBy('external_id');

        $this->assertCount(3, $filas);

        $ml = $filas['188798614435:SETTLEMENT'];
        $this->assertSame('expense', $ml['type']);
        $this->assertSame(17250.0, $ml['amount']);
        $this->assertSame('2026-11-15 21:42:15', $ml['date']);
        $this->assertSame('Compra en Mercado Libre · op. 188798614435', $ml['note']);

        $transferencia = $filas['188979819793:SETTLEMENT'];
        $this->assertSame('income', $transferencia['type']);
        $this->assertSame('Transferencia recibida · op. 188979819793', $transferencia['note']);

        // Cuatro filas con el mismo id, dos con el mismo importe: un solo ingreso con la suma.
        $rendimiento = $filas['1753770162403:SETTLEMENT'];
        $this->assertSame('income', $rendimiento['type']);
        $this->assertSame(435.65, $rendimiento['amount']);
        $this->assertSame('rendimientos', $rendimiento['channel']);
        $this->assertNull($rendimiento['comercio']);
    }

    public function test_usa_el_nombre_del_comercio_si_el_reporte_lo_trae(): void
    {
        // Columnas extra que se pueden sumar al configurar el reporte; el orden no importa.
        $contenido = "SOURCE_ID;STORE_NAME;TRANSACTION_TYPE;TRANSACTION_DATE;REAL_AMOUNT;BUSINESS_UNIT;SUB_UNIT;PAYMENT_METHOD_TYPE;PAYER_NAME\n"
            ."1;  Panadería   La Espiga ;SETTLEMENT;2026-11-30T21:30:34.000-03:00;-11000.00;Mercado Pago;QR;available_money;\n"
            ."2;;SETTLEMENT;2026-11-30T10:00:00.000-03:00;5000.00;;;bank_transfer;Juan Pérez\n"
            ."3;;SETTLEMENT;2026-11-29T10:00:00.000-03:00;-800.00;Mercado Pago;Wallet;available_money;\n"
            ."4;Caf\xE9 Sur;SETTLEMENT;2026-11-28T10:00:00.000-03:00;-1200.00;Mercado Pago;QR;available_money;\n";

        $filas = collect((new MercadoPagoCsv)->parse($contenido, 'America/Argentina/Buenos_Aires'))->keyBy('external_id');

        $this->assertSame('Panadería La Espiga', $filas['1:SETTLEMENT']['comercio']);
        $this->assertSame('Pago con QR', $filas['1:SETTLEMENT']['etiqueta']);
        $this->assertSame('Panadería La Espiga · Pago con QR · op. 1', $filas['1:SETTLEMENT']['note']);

        $this->assertSame('Juan Pérez', $filas['2:SETTLEMENT']['comercio']);
        $this->assertSame('Juan Pérez · Transferencia recibida · op. 2', $filas['2:SETTLEMENT']['note']);

        $this->assertNull($filas['3:SETTLEMENT']['comercio']);
        $this->assertSame('Pago Mercado Pago · op. 3', $filas['3:SETTLEMENT']['note']);

        // Un archivo guardado en Latin-1 no rompe: se pasa a UTF-8.
        $this->assertSame('Café Sur', $filas['4:SETTLEMENT']['comercio']);
    }

    public function test_sin_preguntar_importa_todo_sin_categoria(): void
    {
        $user = $this->usuario();

        $this->importar($user, self::PRIMERA)
            ->assertRedirect(route('dashboard', ['month' => '2026-11', 'type' => 'uncategorized']))
            ->assertSessionHas('success', 'Se importaron 3 movimientos (3 sin categoría).');

        $this->assertSame(3, $user->transactions()->whereNull('category_id')->count());
        $this->assertDatabaseHas('transactions', [
            'user_id' => $user->id,
            'account_id' => $this->cuenta($user)->id,
            'type' => 'expense',
            'amount' => 17250,
            'currency_code' => 'ARS',
            'transaction_date' => '2026-11-15 21:42:15',
        ]);
        $this->assertSame(39000.0 + 435.65 - 17250, round($this->cuenta($user)->currentBalance(), 2));
        $this->assertSame(3, $user->importedMovements()->whereNotNull('transaction_id')->count());
    }

    public function test_preguntando_guarda_la_categoria_elegida_y_sugiere_intereses(): void
    {
        $user = $this->usuario();
        $compras = $user->categories()->where('type', 'expense')->where('name', 'Compras')->first();
        $intereses = $user->categories()->where('type', 'income')->where('name', 'Intereses')->first();

        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => $this->csv(self::PRIMERA), 'account_id' => $this->cuenta($user)->id, 'preguntar' => 1]);

        $this->get(route('importar.revisar'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Importar/Revisar')
                ->where('preguntar', true)
                ->has('filas', 3)
                ->where('filas', fn ($filas) => collect($filas)->firstWhere('channel', 'rendimientos')['category_id'] === $intereses->id)
                ->has('categories'));

        $this->post(route('importar.confirmar'), ['filas' => [
            ['external_id' => '188798614435:SETTLEMENT', 'incluir' => true, 'category_id' => $compras->id],
            ['external_id' => '1753770162403:SETTLEMENT', 'incluir' => true, 'category_id' => $intereses->id],
            ['external_id' => '188979819793:SETTLEMENT', 'incluir' => true, 'category_id' => null],
        ]])->assertSessionHas('success', 'Se importaron 3 movimientos (1 sin categoría).');

        $this->assertDatabaseHas('transactions', ['amount' => 17250, 'category_id' => $compras->id]);
        $this->assertDatabaseHas('transactions', ['amount' => 435.65, 'category_id' => $intereses->id]);
    }

    public function test_rechaza_categorias_ajenas_o_de_otro_tipo(): void
    {
        $user = $this->usuario();
        $ajena = User::factory()->create()->categories()->where('type', 'expense')->first();
        $deIngreso = $user->categories()->where('type', 'income')->first();

        foreach ([$ajena, $deIngreso] as $categoria) {
            $this->actingAs($user)
                ->post(route('importar.leer'), ['archivo' => $this->csv(self::PRIMERA), 'account_id' => $this->cuenta($user)->id, 'preguntar' => 1]);

            $this->post(route('importar.confirmar'), ['filas' => [
                ['external_id' => '188798614435:SETTLEMENT', 'incluir' => true, 'category_id' => $categoria->id],
            ]])->assertSessionHasErrors('filas');
        }

        $this->assertSame(0, $user->transactions()->count());
        $this->assertSame(0, $user->importedMovements()->count());
    }

    public function test_reimportar_el_mes_completo_solo_agrega_lo_nuevo(): void
    {
        $user = $this->usuario();
        $this->importar($user, self::PRIMERA);

        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => $this->csv(array_merge(self::SEGUNDA, self::PRIMERA)), 'account_id' => $this->cuenta($user)->id])
            ->assertRedirect(route('importar.revisar'));

        $this->get(route('importar.revisar'))
            ->assertInertia(fn (Assert $page) => $page->has('filas', 2)->where('repetidas', 3));

        $this->post(route('importar.confirmar'), ['filas' => []])
            ->assertSessionHas('success', 'Se importaron 2 movimientos (2 sin categoría).');

        $this->assertSame(5, $user->transactions()->count());

        // Una tercera vez ya no hay nada nuevo.
        $this->post(route('importar.leer'), ['archivo' => $this->csv(array_merge(self::SEGUNDA, self::PRIMERA)), 'account_id' => $this->cuenta($user)->id])
            ->assertSessionHas('success', 'No hay movimientos nuevos en este archivo: ya estaban todos importados.');
        $this->assertSame(5, $user->transactions()->count());
    }

    public function test_lo_omitido_o_borrado_no_vuelve_a_ofrecerse(): void
    {
        $user = $this->usuario();
        $this->importar($user, self::PRIMERA, elecciones: ['188979819793:SETTLEMENT' => ['incluir' => false]])
            ->assertSessionHas('success', 'Se importaron 2 movimientos (2 sin categoría).');

        $this->assertDatabaseMissing('transactions', ['amount' => 39000]);
        $this->assertDatabaseHas('imported_movements', ['external_id' => '188979819793:SETTLEMENT', 'transaction_id' => null]);

        $compra = $user->transactions()->where('amount', 17250)->first();
        $this->delete(route('transactions.destroy', $compra))->assertRedirect();
        $this->assertDatabaseHas('imported_movements', ['external_id' => '188798614435:SETTLEMENT', 'transaction_id' => null]);

        $this->post(route('importar.leer'), ['archivo' => $this->csv(self::PRIMERA), 'account_id' => $this->cuenta($user)->id])
            ->assertSessionHas('success', 'No hay movimientos nuevos en este archivo: ya estaban todos importados.');
    }

    public function test_valida_el_archivo_y_la_cuenta(): void
    {
        $user = $this->usuario();
        $dolares = $user->accounts()->create(['name' => 'Dólares', 'type' => 'bank', 'currency_code' => 'USD', 'initial_balance' => 0]);
        $ajena = User::factory()->create()->accounts()->first();

        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => UploadedFile::fake()->createWithContent('x.csv', "fecha;monto\n2026-11-01;100"), 'account_id' => $this->cuenta($user)->id])
            ->assertSessionHasErrors(['archivo' => 'Este archivo no parece un reporte de liquidaciones de Mercado Pago.']);

        $this->post(route('importar.leer'), ['archivo' => $this->csv(self::PRIMERA), 'account_id' => $dolares->id])
            ->assertSessionHasErrors('account_id');

        $this->post(route('importar.leer'), ['archivo' => $this->csv(self::PRIMERA), 'account_id' => $ajena->id])
            ->assertSessionHasErrors('account_id');

        $this->assertNull(session('importacion.mp'));
    }

    public function test_confirmar_sin_lote_en_la_sesion_no_crea_nada(): void
    {
        $user = $this->usuario();
        $this->importar($user, self::PRIMERA);

        // Doble envío: la sesión ya se limpió.
        $this->post(route('importar.confirmar'), ['filas' => []])
            ->assertRedirect(route('importar.index'))
            ->assertSessionHas('error');

        $this->assertSame(3, $user->transactions()->count());
        $this->get(route('importar.revisar'))->assertRedirect(route('importar.index'));
    }

    public function test_paginas_y_acceso(): void
    {
        $this->get(route('importar.index'))->assertRedirect('/login');

        $user = $this->usuario();
        $this->actingAs($user)->get(route('importar.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->component('Importar/Index')
                ->where('defaultAccountId', $this->cuenta($user)->id));
    }

    public function test_inicio_filtra_los_movimientos_sin_categoria(): void
    {
        $user = $this->usuario();
        $this->importar($user, self::PRIMERA);
        $categoria = $user->categories()->where('type', 'expense')->first();
        $user->transactions()->create([
            'account_id' => $this->cuenta($user)->id, 'category_id' => $categoria->id, 'type' => 'expense',
            'amount' => 100, 'currency_code' => 'ARS', 'exchange_rate' => 1, 'transaction_date' => '2026-11-10 10:00:00',
        ]);

        $this->get(route('dashboard', ['month' => '2026-11', 'type' => 'uncategorized']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filter', 'uncategorized')
                ->where('uncategorizedCount', 3)
                ->has('transactions', 3));

        $this->get(route('dashboard', ['month' => '2026-11']))
            ->assertInertia(fn (Assert $page) => $page->has('transactions', 4)->where('uncategorizedCount', 3));
    }

    public function test_la_exportacion_incluye_las_operaciones_importadas(): void
    {
        $user = $this->usuario();
        $this->importar($user, self::PRIMERA);

        $datos = $this->get(route('exportacion.datos'))->json();
        $this->assertCount(3, $datos['operaciones_importadas']);
    }

    public function test_un_archivo_sin_filas_se_rechaza(): void
    {
        $this->expectException(ValidationException::class);
        (new MercadoPagoCsv)->parse(self::ENCABEZADO."\n", 'UTC');
    }
}
