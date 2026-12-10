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

    /** Reporte con la columna opcional del comercio. */
    private const ENCABEZADO_COMERCIO = 'SOURCE_ID;PAYMENT_METHOD_TYPE;TRANSACTION_TYPE;TRANSACTION_DATE;REAL_AMOUNT;BUSINESS_UNIT;SUB_UNIT;STORE_NAME';

    private function csv(array $filas, bool $bom = false, ?string $encabezado = null): UploadedFile
    {
        $contenido = ($bom ? "\xEF\xBB\xBF" : '').($encabezado ?? self::ENCABEZADO)."\n".implode("\n", $filas)."\n";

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
    private function importar(User $user, array $filas, bool $preguntar = false, array $elecciones = [], ?string $encabezado = null)
    {
        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => $this->csv($filas, false, $encabezado), 'account_id' => $this->cuenta($user)->id, 'preguntar' => $preguntar ? 1 : 0])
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
            ."3;;SETTLEMENT;2026-11-29T10:00:00.000-03:00;-800.00;Mercado Pago;Wallet;available_money;\n";

        $filas = collect((new MercadoPagoCsv)->parse($contenido, 'America/Argentina/Buenos_Aires'))->keyBy('external_id');

        $this->assertSame('Panadería La Espiga', $filas['1:SETTLEMENT']['comercio']);
        $this->assertSame('Pago con QR', $filas['1:SETTLEMENT']['etiqueta']);
        $this->assertSame('Panadería La Espiga · Pago con QR · op. 1', $filas['1:SETTLEMENT']['note']);

        $this->assertSame('Juan Pérez', $filas['2:SETTLEMENT']['comercio']);
        $this->assertSame('Juan Pérez · Transferencia recibida · op. 2', $filas['2:SETTLEMENT']['note']);

        $this->assertNull($filas['3:SETTLEMENT']['comercio']);
        $this->assertSame('Pago Mercado Pago · op. 3', $filas['3:SETTLEMENT']['note']);


        // Un archivo guardado en Latin-1 no rompe: se pasa a UTF-8.
        $latin = "SOURCE_ID;STORE_NAME;TRANSACTION_TYPE;TRANSACTION_DATE;REAL_AMOUNT\n4;Caf\xE9 Sur;SETTLEMENT;2026-11-28T10:00:00.000-03:00;-1200.00\n";
        $this->assertSame('Café Sur', (new MercadoPagoCsv)->parse($latin, 'UTC')[0]['comercio']);
    }

    /** Resumen de cuenta (account_statement), con nombres inventados. */
    private const RESUMEN = "INITIAL_BALANCE;CREDITS;DEBITS;FINAL_BALANCE\n"
        ."395.067,60;2.068.599,24;-2.222.559,55;241.107,29\n"
        ."\n"
        ."RELEASE_DATE;TRANSACTION_TYPE;REFERENCE_ID;TRANSACTION_NET_AMOUNT;PARTIAL_BALANCE\n"
        ."03-11-2026;Transferencia recibida Juana Ejemplo;188979819793;1.534.000,00;1.899.945,95\n"
        ."03-11-2026;Dinero reservado Expensas;186492777259;-220.000,00;1.679.945,95\n"
        ."04-11-2026;Pago Merpago*superlm;187806575816;-59.700,00;1.601.839,66\n"
        ."15-11-2026;Pago ;188798614435;-17.250,00;1.026.018,93\n"
        ."18-11-2026;Pago en tienda física Carrefour;189252074855;-3.625,00;693.837,01\n"
        ."26-11-2026;Compra de dólar MEP ;190730184911;-55.000,00;382.521,58\n"
        ."27-11-2026;Rendimientos ;1753770162403;206,31;382.727,89\n"
        ."27-11-2026;Devolución de dinero Compra de dólar MEP;190730184911;113,10;382.840,99\n"
        ."30-11-2026;Pago de servicio Edenor;191322944061;-74.264,11;262.107,29\n";

    public function test_lee_el_resumen_de_cuenta_con_los_nombres(): void
    {
        $filas = collect((new MercadoPagoCsv)->parse("\xEF\xBB\xBF".self::RESUMEN, 'America/Argentina/Buenos_Aires'))->keyBy('external_id');

        $this->assertCount(9, $filas);

        $carrefour = $filas['189252074855:SETTLEMENT'];
        $this->assertSame(['expense', 3625.0, '2026-11-18 00:00:00', 'Carrefour', 'Pago en tienda física', 'tienda'],
            [$carrefour['type'], $carrefour['amount'], $carrefour['date'], $carrefour['comercio'], $carrefour['etiqueta'], $carrefour['channel']]);
        $this->assertSame('Carrefour · Pago en tienda física · op. 189252074855', $carrefour['note']);

        $recibida = $filas['188979819793:SETTLEMENT'];
        $this->assertSame(['income', 1534000.0, 'Juana Ejemplo'], [$recibida['type'], $recibida['amount'], $recibida['comercio']]);

        // El prefijo «Merpago*» no es parte del nombre; «Pago» a secas queda sin nombre.
        $this->assertSame('superlm', $filas['187806575816:SETTLEMENT']['comercio']);
        $this->assertNull($filas['188798614435:SETTLEMENT']['comercio']);
        $this->assertSame('Pago · op. 188798614435', $filas['188798614435:SETTLEMENT']['note']);

        $this->assertSame('rendimientos', $filas['1753770162403:SETTLEMENT']['channel']);
        $this->assertSame(206.31, $filas['1753770162403:SETTLEMENT']['amount']);
        $this->assertSame('reserva', $filas['186492777259:SETTLEMENT']['channel']);
        $this->assertSame('Edenor', $filas['191322944061:SETTLEMENT']['comercio']);

        // La devolución trae el número de la compra: va aparte, como un REFUND.
        $this->assertSame(['expense', 55000.0], [$filas['190730184911:SETTLEMENT']['type'], $filas['190730184911:SETTLEMENT']['amount']]);
        $this->assertSame(['income', 113.1], [$filas['190730184911:REFUND']['type'], $filas['190730184911:REFUND']['amount']]);
    }

    public function test_el_resumen_de_cuenta_se_importa_y_la_reserva_viene_destildada(): void
    {
        $user = $this->usuario();
        $this->actingAs($user)
            ->post(route('importar.leer'), [
                'archivo' => UploadedFile::fake()->createWithContent('account_statement-x.csv', self::RESUMEN),
                'account_id' => $this->cuenta($user)->id,
                'preguntar' => 0,
            ])->assertRedirect(route('importar.revisar'));

        $this->get(route('importar.revisar'))->assertInertia(fn (Assert $page) => $page
            ->has('filas', 9)
            ->where('filas', fn ($filas) => collect($filas)->firstWhere('external_id', '186492777259:SETTLEMENT')['incluir'] === false
                && collect($filas)->firstWhere('external_id', '189252074855:SETTLEMENT')['incluir'] === true));
    }

    public function test_el_resumen_completa_los_nombres_de_lo_ya_importado_desde_liquidaciones(): void
    {
        $user = $this->usuario();
        // Liquidaciones: transferencia recibida (188979819793), Mercado Libre (188798614435) y rendimiento.
        $this->importar($user, self::PRIMERA);
        $transferencia = $user->transactions()->where('note', 'like', '%op. 188979819793')->first();
        $ingreso = $user->categories()->where('type', 'income')->first();
        $transferencia->update(['category_id' => $ingreso->id]);

        $this->post(route('importar.leer'), [
            'archivo' => UploadedFile::fake()->createWithContent('account_statement-x.csv', self::RESUMEN),
            'account_id' => $this->cuenta($user)->id,
            'preguntar' => 1,
        ])->assertRedirect(route('importar.revisar'))
            ->assertSessionHas('success', 'Se completó el nombre de 1 movimiento que ya estaba importado.');

        // Solo se ofrecen las operaciones que faltaban.
        $ofrecidas = collect(session('importacion.mp.filas'))->pluck('external_id');
        $this->assertCount(6, $ofrecidas);
        $this->assertNotContains('188798614435:SETTLEMENT', $ofrecidas);
        $this->assertNotContains('188979819793:SETTLEMENT', $ofrecidas);
        $this->assertNotContains('1753770162403:SETTLEMENT', $ofrecidas);

        $this->assertSame('Juana Ejemplo · Transferencia recibida · op. 188979819793', $transferencia->fresh()->note);
        $this->assertDatabaseHas('merchant_categories', ['type' => 'income', 'nombre' => 'juana ejemplo', 'category_id' => $ingreso->id]);
        $this->assertSame(3, $user->transactions()->count());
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
            ->assertSessionHasErrors(['archivo' => 'Este archivo no parece un reporte de Mercado Pago (resumen de cuenta o liquidaciones).']);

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
        $this->assertSame([], $datos['categorias_de_comercios']);
    }

    /** Sube el archivo y devuelve las filas que ofrece la revisión. */
    private function revisar(User $user, array $filas, bool $preguntar)
    {
        $this->actingAs($user)
            ->post(route('importar.leer'), ['archivo' => $this->csv($filas, false, self::ENCABEZADO_COMERCIO), 'account_id' => $this->cuenta($user)->id, 'preguntar' => $preguntar ? 1 : 0])
            ->assertRedirect(route('importar.revisar'));

        $filas = null;
        $this->get(route('importar.revisar'))->assertInertia(function (Assert $page) use (&$filas) {
            $filas = collect($page->toArray()['props']['filas'])->keyBy('external_id');
        });

        return $filas;
    }

    public function test_recuerda_la_categoria_de_cada_comercio_para_la_proxima(): void
    {
        $user = $this->usuario();
        $super = $user->categories()->where('type', 'expense')->first();
        $ingreso = $user->categories()->where('type', 'income')->first();

        $this->importar($user, [
            '10;available_money;SETTLEMENT;2026-11-01T10:00:00.000-03:00;-5000.00;Mercado Pago;QR;CARREFOUR',
            '11;available_money;SETTLEMENT;2026-11-01T11:00:00.000-03:00;-900.00;Mercado Pago;QR;Kiosco',
        ], true, ['10:SETTLEMENT' => ['category_id' => $super->id]], self::ENCABEZADO_COMERCIO);

        $this->assertDatabaseHas('merchant_categories', ['user_id' => $user->id, 'type' => 'expense', 'nombre' => 'carrefour', 'category_id' => $super->id]);
        // Sin categoría elegida no se recuerda nada.
        $this->assertDatabaseCount('merchant_categories', 1);

        $nuevas = [
            '20;available_money;SETTLEMENT;2026-11-20T10:00:00.000-03:00;-7000.00;Mercado Pago;QR; Carrefour ',
            '21;bank_transfer;SETTLEMENT;2026-11-20T11:00:00.000-03:00;3000.00;;;Carrefour',
            '22;available_money;SETTLEMENT;2026-11-20T12:00:00.000-03:00;-100.00;Mercado Pago;QR;Kiosco',
        ];

        // Preguntando: viene precargada (mismo nombre, otra forma de escribirlo).
        $filas = $this->revisar($user, $nuevas, true);
        $this->assertSame($super->id, $filas['20:SETTLEMENT']['category_id']);
        // Un ingreso con el mismo nombre no toma la categoría de gasto.
        $this->assertNull($filas['21:SETTLEMENT']['category_id']);
        $this->assertNull($filas['22:SETTLEMENT']['category_id']);
        $this->delete(route('importar.cancelar'));

        // Sin preguntar también se aplica, y se importa con esa categoría.
        $filas = $this->revisar($user, $nuevas, false);
        $this->assertSame($super->id, $filas['20:SETTLEMENT']['category_id']);
        $this->delete(route('importar.cancelar'));

        $this->importar($user, $nuevas, false, [
            '20:SETTLEMENT' => ['category_id' => $super->id],
            '21:SETTLEMENT' => ['category_id' => $ingreso->id],
        ], self::ENCABEZADO_COMERCIO);

        $this->assertSame($super->id, $user->transactions()->where('note', 'like', '%op. 20')->value('category_id'));
        $this->assertDatabaseHas('merchant_categories', ['type' => 'income', 'nombre' => 'carrefour', 'category_id' => $ingreso->id]);
    }

    public function test_asignar_la_categoria_despues_tambien_se_recuerda(): void
    {
        $user = $this->usuario();
        $this->importar($user, [
            '30;available_money;SETTLEMENT;2026-11-01T10:00:00.000-03:00;-5000.00;Mercado Pago;QR;Farmacity',
        ], false, [], self::ENCABEZADO_COMERCIO);

        $movimiento = $user->transactions()->sole();
        $this->assertNull($movimiento->category_id);
        $this->assertSame('Farmacity', $user->importedMovements()->value('comercio'));

        $salud = $user->categories()->where('type', 'expense')->skip(1)->first();
        $this->post(route('transactions.update', $movimiento->id), [
            'type' => 'expense',
            'amount' => 5000,
            'account_id' => $movimiento->account_id,
            'category_id' => $salud->id,
            'note' => $movimiento->note,
            'transaction_date' => '2026-11-01',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('merchant_categories', ['user_id' => $user->id, 'type' => 'expense', 'nombre' => 'farmacity', 'category_id' => $salud->id]);

        $filas = $this->revisar($user, ['31;available_money;SETTLEMENT;2026-11-25T10:00:00.000-03:00;-2000.00;Mercado Pago;QR;FARMACITY'], false);
        $this->assertSame($salud->id, $filas['31:SETTLEMENT']['category_id']);

        // Si la categoría se borra, el recuerdo se va con ella.
        $salud->delete();
        $this->assertDatabaseCount('merchant_categories', 0);
    }

    public function test_un_archivo_sin_filas_se_rechaza(): void
    {
        $this->expectException(ValidationException::class);
        (new MercadoPagoCsv)->parse(self::ENCABEZADO."\n", 'UTC');
    }
}
