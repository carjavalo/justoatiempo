<?php

namespace Tests\Feature;

use App\Models\Bitacora;
use App\Models\DeudaPersonal;
use App\Models\Empresa;
use App\Models\FormaPago;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Services\Liquidacion\CalculadoraTurno;
use App\Support\Permisos;
use App\Support\Quincena;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** Los desprendibles de pago: la quincena, la forma de pago, los abonos y descuentos, y el Excel. */
class DesprendiblesTest extends TestCase
{
    use RefreshDatabase;

    private const Q = '2026-11-16';

    private User $admin;

    private User $ana;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-02 10:00');
        $this->admin = User::factory()->admin()->create(['name' => 'Quien Paga']);
        $this->empresa = Empresa::create(['nombre' => 'Transportes Valle']);
        $this->ana = User::factory()->sinAcceso()->create(['name' => 'Ana Ríos', 'cedula' => '1001']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tarifa(array $datos = []): Tarifa
    {
        return Tarifa::create([
            'tipo' => Tarifa::PAGO, 'nombre' => 'Pago', 'desde' => '2026-01-01',
            'turno' => 70000, 'turno_dominical' => 140000, 'extra_diurna' => 10000, 'extra_nocturna' => 20000, 'recargo_nocturno' => 3000,
            'extra_dominical_diurna' => 18000, 'extra_dominical_nocturna' => 23000, 'recargo_nocturno_dominical' => 7500,
            'turno_proporcional' => true, 'auxilio_mes' => 240000, 'salud_pension' => 8, ...$datos,
        ])->refresh();
    }

    private function turno(string $fecha, string $inicio = '07:00', string $fin = '16:00', array $datos = []): TurnoTrabajado
    {
        return TurnoTrabajado::create(['fecha' => $fecha, 'user_id' => $this->ana->id, 'empresa_id' => $this->empresa->id, 'hora_inicio' => $inicio, 'hora_fin' => $fin, ...$datos]);
    }

    private function forma(User $persona, array $datos = []): FormaPago
    {
        return FormaPago::create(['user_id' => $persona->id, 'desde' => '2026-11-01', 'auxilio' => true, 'salud_pension' => true, ...$datos]);
    }

    private function usuario(array $permisos, ?Empresa $en = null): User
    {
        $rol = RolUsuario::create(['nombre' => 'Rol '.uniqid(), 'permisos' => $permisos, 'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true]);

        return User::factory()->create(['rol_id' => $rol->id, 'empresa_id' => ($en ?? $this->empresa)->id, 'linea_servicio_id' => LineaServicio::logistica()->id])->refresh();
    }

    private function datos(array $cambios = []): array
    {
        return ['quincena' => self::Q, 'propio' => false, 'turno' => null, 'turno_dominical' => null, 'auxilio' => true, 'salud_pension' => true, 'deudas' => [], 'movimientos' => [], ...$cambios];
    }

    private function abrir(string $contenido): Spreadsheet
    {
        $ruta = tempnam(sys_get_temp_dir(), 'desprendible');
        file_put_contents($ruta, $contenido);
        $libro = IOFactory::load($ruta);
        unlink($ruta);

        return $libro;
    }

    /** El valor junto a un rótulo del pie. */
    private function pie(Spreadsheet $libro, string $hoja, string $rotulo): float
    {
        $h = $libro->getSheetByName($hoja);
        for ($f = 1; $f <= $h->getHighestDataRow(); $f++) {
            if ($h->getCell("N{$f}")->getValue() === $rotulo) {
                return (float) $h->getCell("O{$f}")->getCalculatedValue();
            }
        }
        $this->fail("No está «{$rotulo}» en {$hoja}.");
    }

    private function casi(float $esperado): \Closure
    {
        return fn ($v) => abs($v - $esperado) < 0.01;
    }

    public function test_las_quincenas_parten_el_mes(): void
    {
        $fechas = fn (string $dia) => array_values(Quincena::de(Carbon::parse($dia))->fechas());
        $this->assertSame(['2026-11-01', '2026-11-15'], $fechas('2026-11-15'));
        $this->assertSame(['2026-11-16', '2026-11-30'], $fechas('2026-11-16'));
        $this->assertSame(['2027-02-16', '2027-02-28'], $fechas('2027-02-20'));
        $this->assertSame('2026-12-16', Quincena::de(Carbon::parse('2027-01-01'))->anterior()->desde->toDateString());
        $this->assertSame('2026-12-01', Quincena::de(Carbon::parse('2026-11-20'))->siguiente()->desde->toDateString());
        $this->assertNull(Quincena::de(today())->siguiente());
    }

    public function test_el_turno_incompleto_se_paga_por_horas_solo_si_la_tarifa_lo_dice(): void
    {
        $valor = fn (Tarifa $t, string $fecha, string $fin) => (new CalculadoraTurno)->calcular($t, Carbon::parse($fecha), '07:00', $fin)->valorTurno;
        $tarifa = $this->tarifa();
        $this->assertEqualsWithDelta(50000, $valor($tarifa, '2026-11-17', '12:00'), 0.001);
        $this->assertEqualsWithDelta(100000, $valor($tarifa, '2026-11-22', '12:00'), 0.001);
        $this->assertEqualsWithDelta(70000, $valor($tarifa, '2026-11-17', '16:00'), 0.001);
        $tarifa->turno_proporcional = false;
        $this->assertEqualsWithDelta(70000, $valor($tarifa, '2026-11-17', '12:00'), 0.001);
    }

    public function test_calcula_con_prestaciones_y_con_valor_fijo_igual_que_el_excel(): void
    {
        $this->tarifa();
        $beto = User::factory()->sinAcceso()->create(['name' => "Beto O'Paz: Ruiz", 'cedula' => null]);
        $this->forma($this->ana);
        $this->forma($beto, ['turno' => 65000, 'auxilio' => false, 'salud_pension' => false]);
        $this->turno('2026-11-15');                                                     // otra quincena
        $this->turno('2026-11-17');                                                     // 70.000 + 2 h extra = 90.000
        $this->turno('2026-11-18', '07:00', '12:00');                                   // 50.000 (5 de 7 h)
        $this->turno('2026-11-18', '18:00', '02:00');                                   // el mismo día: 70.000 + 1 h nocturna + 7 de recargo = 111.000
        $this->turno('2026-11-22', '06:00', '15:00');                                   // domingo: 140.000 + 2 h = 176.000
        $this->turno('2026-11-17', '07:00', '12:00', ['user_id' => $beto->id]);         // completo: 65.000
        $this->turno('2026-11-22', '07:00', '16:00', ['user_id' => $beto->id]);         // 65.000 + 2 h dominicales = 101.000

        $devengado = 427000;
        $neto = $devengado * .92 + 3 * 8000;
        $this->actingAs($this->admin)->get('/desprendibles?quincena='.self::Q)->assertOk()->assertInertia(fn (Assert $p) => $p->component('desprendibles/index')
            ->where('corte.quincena.nombre', '16 al 30 de noviembre de 2026')->where('corte.quincena.abierta', false)
            ->where('corte.anterior', '2026-11-01')->where('corte.siguiente', '2026-12-01')
            ->where('corte.personas.0.nombre', 'Ana Ríos')->where('corte.personas.0.dias', 3)->where('corte.personas.0.turnos', 4)
            ->where('corte.personas.0.devengado', $this->casi($devengado))->where('corte.personas.0.valorAuxilio', $this->casi(24000))
            ->where('corte.personas.0.saludPension', $this->casi($devengado * .08))->where('corte.personas.0.neto', $this->casi($neto))
            ->where('corte.personas.1.neto', $this->casi(166000))->where('corte.personas.1.valorAuxilio', $this->casi(0))
            ->where('corte.totales.neto', $this->casi($neto + 166000))->where('corte.totales.personas', 2)
            ->where('corte.raros', [])->where('corte.bloqueo', null)->where('corte.ocultas', 0));

        $libro = $this->abrir($this->get('/desprendibles/descargar?quincena='.self::Q)->assertOk()
            ->assertDownload('Desprendibles 2026-11-16 a 2026-11-30.xlsx')->streamedContent());
        $this->assertSame(['Resumen', 'Ana Ríos', "Beto O'Paz Ruiz"], $libro->getSheetNames());
        $this->assertEqualsWithDelta($neto, $this->pie($libro, 'Ana Ríos', 'Total a cancelar'), 0.01);
        $this->assertEqualsWithDelta(24000, $this->pie($libro, 'Ana Ríos', 'Aux. trans por los días'), 0.01);
        $this->assertEqualsWithDelta(166000, $this->pie($libro, "Beto O'Paz Ruiz", 'Total a cancelar'), 0.01);
        $this->assertEqualsWithDelta($neto + 166000, $libro->getSheetByName('Resumen')->getCell('I6')->getCalculatedValue(), 0.01);
        $this->assertSame('1001', $libro->getSheetByName('Ana Ríos')->getCell('B1')->getValue());

        // Uno solo: sin el resumen
        $uno = $this->abrir($this->get('/desprendibles/descargar?quincena='.self::Q."&persona={$this->ana->id}")->assertOk()
            ->assertDownload('Desprendible Ana Rios 2026-11-16 a 2026-11-30.xlsx')->streamedContent());
        $this->assertSame(['Ana Ríos'], $uno->getSheetNames());
        $this->get('/desprendibles/descargar?quincena='.self::Q.'&persona=999999')->assertNotFound();
    }

    public function test_con_dos_tarifas_cada_turno_usa_la_suya_tambien_en_el_excel(): void
    {
        $this->tarifa();
        $this->tarifa(['nombre' => 'Nueva', 'desde' => '2026-11-20', 'turno' => 100000, 'extra_diurna' => 30000, 'auxilio_mes' => 300000, 'salud_pension' => 10]);
        $this->forma($this->ana);
        $this->turno('2026-11-17'); // 90.000, auxilio 8.000, −7.200
        $this->turno('2026-11-20'); // 160.000, auxilio 10.000, −16.000
        $neto = 244800;

        $this->actingAs($this->admin)->get('/desprendibles?quincena='.self::Q)->assertInertia(fn (Assert $p) => $p->where('corte.personas.0.neto', $this->casi($neto)));
        $libro = $this->abrir($this->get('/desprendibles/descargar?quincena='.self::Q)->streamedContent());
        $this->assertEqualsWithDelta($neto, $this->pie($libro, 'Ana Ríos', 'Total a cancelar'), 0.01);
    }

    public function test_guarda_la_forma_de_pago_desde_su_quincena(): void
    {
        $this->tarifa();
        $this->forma($this->ana);
        $this->turno('2026-11-10');
        $this->turno('2026-11-17');
        $this->turno('2026-12-01');
        $neto = function (string $q, float $esperado) {
            $this->get("/desprendibles?quincena={$q}")->assertInertia(fn (Assert $p) => $p->where('corte.personas.0.neto', $this->casi($esperado)));
        };

        $this->actingAs($this->admin)->put("/desprendibles/{$this->ana->id}", $this->datos(['propio' => true, 'turno' => 65000, 'auxilio' => false, 'salud_pension' => false]))
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(2, FormaPago::count());
        $neto('2026-11-01', 90000 * .92 + 8000); // lo anterior conserva la suya
        $neto(self::Q, 85000);
        $neto('2026-12-01', 85000);
        $this->assertSame(1, Bitacora::where('accion', 'desprendible_editado')->count());

        // Guardar sin cambios no crea otra ni deja rastro
        $this->put("/desprendibles/{$this->ana->id}", $this->datos(['quincena' => '2026-12-01', 'propio' => true, 'turno' => 65000, 'auxilio' => false, 'salud_pension' => false]))->assertSessionHasNoErrors();
        $this->assertSame(2, FormaPago::count());
        $this->assertSame(1, Bitacora::where('accion', 'desprendible_editado')->count());

        $this->put("/desprendibles/{$this->ana->id}", $this->datos(['propio' => true]))->assertSessionHasErrors(['turno' => 'Escribe cuánto gana por turno.']);
    }

    public function test_los_abonos_bajan_el_saldo_de_una_quincena_a_otra(): void
    {
        $this->tarifa();
        $this->forma($this->ana);
        foreach (['2026-11-17', '2026-12-01'] as $f) {
            $this->turno($f);
        }
        $guardar = fn (array $d) => $this->actingAs($this->admin)->put("/desprendibles/{$this->ana->id}", $this->datos($d));
        $persona = fn (string $q) => $this->get("/desprendibles?quincena={$q}")->viewData('page')['props']['corte']['personas'][0];

        $guardar([
            'deudas' => [['id' => null, 'concepto' => 'Avería', 'valor' => 100000, 'abono' => 30000]],
            'movimientos' => [['tipo' => 'pago', 'concepto' => '=Saldo', 'valor' => 5000], ['tipo' => 'descuento', 'concepto' => 'Dotación', 'valor' => 2000]],
        ])->assertSessionHasNoErrors();
        $deuda = DeudaPersonal::sole();
        $primera = $persona(self::Q);
        $this->assertEqualsWithDelta(90000 * .92 + 8000 + 5000 - 32000, $primera['neto'], 0.01);
        $this->assertEquals([30000, 70000, false], [$primera['deudas'][0]['abono'], $primera['deudas'][0]['saldo'], $primera['deudas'][0]['fija']]);
        $this->assertSame([], $persona('2026-12-01')['movimientos']);

        $libro = $this->abrir($this->get('/desprendibles/descargar?quincena='.self::Q)->streamedContent());
        $this->assertEqualsWithDelta($primera['neto'], $this->pie($libro, 'Ana Ríos', 'Total a cancelar'), 0.01);
        $this->assertEqualsWithDelta(32000, $this->pie($libro, 'Ana Ríos', 'Descuento'), 0.01);

        // En la siguiente abona el resto y no más, y la de antes ya no se puede pasar tampoco
        $abona = fn (string $q, float $cuanto) => $guardar(['quincena' => $q, 'deudas' => [['id' => $deuda->id, 'concepto' => 'Avería', 'valor' => 100000, 'abono' => $cuanto]]]);
        $abona('2026-12-01', 70001)->assertSessionHasErrors(['deudas.0.abono' => 'Es más de lo que debe.']);
        $abona('2026-12-01', 70000)->assertSessionHasNoErrors();
        $this->assertEquals(0, $persona('2026-12-01')['deudas'][0]['saldo']);
        $abona(self::Q, 30001)->assertSessionHasErrors('deudas.0.abono');

        // Con abonos de otra quincena no se quita; sin ellos, sí
        $guardar([])->assertSessionHasNoErrors();
        $this->assertSame(1, DeudaPersonal::count());
        $this->assertEquals(0, $persona(self::Q)['descuentos']);
        $abona('2026-12-01', 0)->assertSessionHasNoErrors();
        $guardar([])->assertSessionHasNoErrors();
        $this->assertSame(0, DeudaPersonal::count());
        $abona(self::Q, 1)->assertNotFound();
    }

    public function test_no_se_descarga_mientras_falte_algo_y_se_pueden_dejar_todos_con_prestaciones(): void
    {
        $this->turno('2026-11-17');
        $this->turno('2026-11-18', '07:00', '07:20');
        $this->turno('2026-11-19', '07:00', '16:00');
        $this->turno('2026-11-19', '15:00', '20:00');
        $descargar = fn () => $this->actingAs($this->admin)->get('/desprendibles/descargar?quincena='.self::Q);

        $descargar()->assertRedirect(route('desprendibles.index', ['quincena' => self::Q]))->assertSessionHas('error', 'Ana Ríos: falta su forma de pago.');
        $this->post('/desprendibles/formas', ['quincena' => self::Q])->assertSessionHas('success', 'Una persona quedó con prestaciones.');
        $descargar()->assertSessionHas('error', 'Ana Ríos: tiene turnos sin tarifa de pago.');
        $this->tarifa();
        $descargar()->assertOk();
        $this->get('/desprendibles?quincena='.self::Q)->assertInertia(fn (Assert $p) => $p->has('corte.raros', 2)
            ->where('corte.raros.0.minutos', 20)->where('corte.raros.0.cruza', false)->where('corte.raros.1.cruza', true));

        // Dejarlos otra vez no cambia a quien ya tiene
        FormaPago::query()->update(['auxilio' => false]);
        $this->post('/desprendibles/formas', ['quincena' => self::Q]);
        $this->assertFalse(FormaPago::sole()->auxilio);
    }

    public function test_permisos_y_alcance(): void
    {
        $this->tarifa();
        $this->tarifa(['tipo' => Tarifa::COBRO, 'nombre' => 'Cobro']);
        $otra = Empresa::create(['nombre' => 'Otra']);
        $beto = User::factory()->sinAcceso()->create(['name' => 'Beto', 'cedula' => '1002']);
        $this->turno('2026-11-17');
        $this->turno('2026-11-17', '07:00', '16:00', ['user_id' => $beto->id]);
        $this->turno('2026-11-18', '07:00', '16:00', ['user_id' => $beto->id, 'empresa_id' => $otra->id]);

        $this->actingAs($this->usuario(['turnos.ver', 'prefacturas.ver']))->get('/desprendibles')->assertForbidden();

        // Beto también trabajó donde no ve: su desprendible saldría incompleto
        $this->actingAs($this->usuario(['desprendibles.ver']))->get('/desprendibles?quincena='.self::Q)->assertOk()
            ->assertInertia(fn (Assert $p) => $p->has('corte.personas', 1)->where('corte.personas.0.nombre', 'Ana Ríos')->where('corte.ocultas', 1));
        $this->get('/desprendibles/descargar?quincena='.self::Q)->assertForbidden();
        $this->put("/desprendibles/{$this->ana->id}", $this->datos())->assertForbidden();
        $this->post('/desprendibles/formas', ['quincena' => self::Q])->assertForbidden();

        $this->actingAs($this->usuario(['desprendibles.ver', 'desprendibles.editar', 'desprendibles.descargar']));
        $this->put("/desprendibles/{$beto->id}", $this->datos())->assertNotFound();
        $this->put("/desprendibles/{$this->ana->id}", $this->datos())->assertSessionHasNoErrors();
        $this->get('/desprendibles/descargar?quincena='.self::Q."&persona={$beto->id}")->assertNotFound();
    }

    public function test_las_tarifas_de_pago_solo_las_ve_quien_ve_los_desprendibles(): void
    {
        $pago = $this->tarifa();
        $this->tarifa(['tipo' => Tarifa::COBRO, 'nombre' => 'Cobro']);
        $rol = fn (array $mas) => RolUsuario::create(['nombre' => 'Rol '.uniqid(), 'permisos' => ['tarifas.ver', 'tarifas.crear', 'tarifas.editar', 'tarifas.eliminar', ...$mas], 'alcance' => Permisos::ALCANCE_TODO, 'activo' => true]);
        $sin = User::factory()->create(['rol_id' => $rol([])->id])->refresh();
        $con = User::factory()->create(['rol_id' => $rol(['desprendibles.ver'])->id])->refresh();

        $this->actingAs($sin)->get('/tarifas')->assertInertia(fn (Assert $p) => $p->has('tarifas', 1)->where('tarifas.0.tipo', 'cobro')->where('tipos', ['cobro']));
        $this->delete("/tarifas/{$pago->id}")->assertNotFound();
        $this->put("/tarifas/{$pago->id}", [])->assertNotFound();
        $this->post('/tarifas', ['tipo' => 'pago'])->assertSessionHasErrors('tipo');

        $this->actingAs($con)->get('/tarifas')->assertInertia(fn (Assert $p) => $p->has('tarifas', 2)->where('tipos', ['cobro', 'pago']));
        $datos = [...$pago->only([...Tarifa::VALORES, ...Tarifa::PORCENTAJES]), 'tipo' => 'pago', 'nombre' => 'Pago 2027', 'desde' => '2027-01-01', 'minutos_turno' => 420,
            'noche_desde' => '19:00', 'noche_hasta' => '06:00', 'recargo_en_extra' => true, 'recargo_madrugada' => false];
        $this->post('/tarifas', $datos)->assertSessionHasErrors(['auxilio_mes', 'salud_pension', 'turno_proporcional']);
        $this->post('/tarifas', [...$datos, 'auxilio_mes' => 294254, 'salud_pension' => 8, 'turno_proporcional' => true])->assertSessionHasNoErrors();
        $nueva = Tarifa::where('nombre', 'Pago 2027')->sole();
        $this->assertEquals([294254, 8, true], [$nueva->auxilio_mes, $nueva->salud_pension, $nueva->turno_proporcional]);
    }
}
