<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use Tests\TestCase;

/** La pantalla de la prefactura: elegir cliente y fechas, revisar lo que se cobra y descargarlo. */
class PrefacturasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $persona;

    private Empresa $empresa;

    private Sucursal $sur;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00');
        $this->admin = User::factory()->admin()->create(['name' => 'Quien Elabora']);
        $this->empresa = Empresa::create(['nombre' => 'Transportes "Valle" / Cali']);
        $sede = Sede::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Almacén']);
        $this->sur = Sucursal::create(['sede_id' => $sede->id, 'nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        $this->persona = User::factory()->sinAcceso()->create(['name' => 'Ana Ríos', 'cedula' => '1001']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function tarifa(array $datos = []): Tarifa
    {
        return Tarifa::create([
            'tipo' => Tarifa::COBRO, 'nombre' => 'Cobro', 'empresa_id' => $this->empresa->id, 'desde' => '2026-01-01',
            'turno' => 100000, 'turno_dominical' => 200000, 'extra_diurna' => 10000, 'extra_nocturna' => 20000, 'recargo_nocturno' => 5000,
            'extra_dominical_diurna' => 30000, 'extra_dominical_nocturna' => 40000, 'recargo_nocturno_dominical' => 8000,
            'administracion' => 3, 'imprevistos' => 3, 'utilidad' => 11, 'iva_utilidad' => 19, ...$datos,
        ]);
    }

    private function turno(string $fecha, string $inicio = '07:00', string $fin = '16:00', array $datos = []): TurnoTrabajado
    {
        return TurnoTrabajado::create([
            'fecha' => $fecha, 'user_id' => $this->persona->id, 'empresa_id' => $this->empresa->id, 'sede_id' => $this->sur->sede_id,
            'sucursal_id' => $this->sur->id, 'hora_inicio' => $inicio, 'hora_fin' => $fin, ...$datos,
        ]);
    }

    private function usuario(array $permisos, array $en = []): User
    {
        $rol = RolUsuario::create(['nombre' => 'Rol '.uniqid(), 'permisos' => $permisos, 'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true]);

        return User::factory()->create(['rol_id' => $rol->id, 'empresa_id' => $this->empresa->id, 'linea_servicio_id' => LineaServicio::logistica()->id, ...$en])->refresh();
    }

    private function abrir(string $contenido): Spreadsheet
    {
        $ruta = tempnam(sys_get_temp_dir(), 'prefactura');
        file_put_contents($ruta, $contenido);
        $libro = IOFactory::load($ruta);
        unlink($ruta);

        return $libro;
    }

    public function test_revisa_y_descarga_el_mismo_total(): void
    {
        $this->tarifa();
        $otra = User::factory()->sinAcceso()->create(['name' => 'Beto Paz', 'cedula' => null]);
        $this->turno('2026-11-23');                                                       // 120.000
        $this->turno('2026-11-24', '07:00', '12:00', ['user_id' => $otra->id]);          // 100.000
        $this->turno('2026-11-22');                                                       // domingo, otra semana: 260.000
        $this->turno('2026-11-23', '18:00', '19:00')->delete();
        $ajena = Empresa::create(['nombre' => 'Otra']);
        $this->turno('2026-11-20', '07:00', '12:00', ['empresa_id' => $ajena->id, 'sede_id' => null, 'sucursal_id' => null]);

        // Sin elegir nada: el cliente y la semana del último turno
        $this->actingAs($this->admin)->get('/prefacturas')->assertOk()->assertInertia(fn (Assert $p) => $p->component('prefacturas/index')
            ->where('corte.filtros', ['empresa' => (string) $this->empresa->id, 'desde' => '2026-11-23', 'hasta' => '2026-11-25'])
            ->where('corte.clientes', fn ($c) => collect($c)->pluck('nombre')->all() === ['Otra', 'Transportes "Valle" / Cali'])
            ->where('corte.semanas.anterior', ['2026-11-16', '2026-11-22'])
            ->where('corte.turnos', 2)->where('corte.personas', 2)
            ->where('corte.totales.servicios', fn ($v) => abs($v - 220000) < 0.01)
            ->where('corte.totales.ivaUtilidad', fn ($v) => abs($v - 220000 * .11 * .19) < 0.01)
            ->where('corte.totales.total', fn ($v) => abs($v - 220000 * 1.1909) < 0.01)
            ->has('corte.hojas', 1)
            ->where('corte.porServicio.0.nombre', 'Almacén Sur')->where('corte.porServicio.0.turnos', 2)->where('corte.porServicio.0.extras', 120)
            ->where('corte.porPersona', fn ($f) => collect($f)->pluck('nombre')->all() === ['Ana Ríos', 'Beto Paz'])
            ->where('corte.sinCedula', ['Beto Paz'])->where('corte.raros', [])->where('corte.bloqueo', null)
            ->where('corte.elaboro', 'Quien Elabora'));

        // Las dos semanas, con el domingo
        $corte = "empresa={$this->empresa->id}&desde=2026-11-16&hasta=2026-11-24";
        $this->get("/prefacturas?{$corte}")->assertInertia(fn (Assert $p) => $p
            ->where('corte.totales.servicios', fn ($v) => abs($v - 480000) < 0.01)->where('corte.porPersona.0.dominicales', 1));
        $r = $this->get("/prefacturas/descargar?{$corte}&reviso=".urlencode(' Quien Revisa '))->assertOk()
            ->assertDownload('Prefactura Transportes Valle Cali 2026-11-16 a 2026-11-24.xlsx');
        $hoja = $this->abrir($r->streamedContent())->getActiveSheet();
        $this->assertSame(['Quien Elabora', 'Quien Revisa'], [$hoja->getCell('P3')->getValue(), $hoja->getCell('P4')->getValue()]);
        $this->assertEqualsWithDelta(480000 * 1.1909, $hoja->getCell('D4')->getCalculatedValue(), 0.01);
    }

    public function test_si_la_tarifa_cambia_muestra_las_hojas_del_archivo(): void
    {
        $this->tarifa();
        $this->tarifa(['desde' => '2026-11-24', 'turno' => 150000, 'utilidad' => 10]);
        $this->turno('2026-11-23', '07:00', '12:00');
        $this->turno('2026-11-24', '07:00', '12:00');

        $total = 0;
        $r = $this->actingAs($this->admin)->get('/prefacturas')->assertInertia(function (Assert $p) use (&$total) {
            $p->has('corte.hojas', 2)->where('corte.hojas.1.tarifaDesde', '2026-11-24')->where('corte.hojas.1.porcentajes.utilidad', 10)
                ->where('corte.totales.total', function ($v) use (&$total) {
                    $total = $v;

                    return true;
                });
        });
        $r->assertOk();
        $libro = $this->abrir($this->get("/prefacturas/descargar?empresa={$this->empresa->id}")->streamedContent());
        $this->assertSame(2, $libro->getSheetCount());
        $this->assertEqualsWithDelta($total, $libro->getSheet(0)->getCell('D4')->getCalculatedValue() + $libro->getSheet(1)->getCell('D4')->getCalculatedValue(), 0.01);
    }

    public function test_avisa_y_no_descarga_lo_que_saldria_incompleto(): void
    {
        $this->tarifa(['desde' => '2026-11-24']);
        $this->turno('2026-11-23', '07:00', '12:00');
        $this->turno('2026-11-24', '04:00', '20:01');
        $this->turno('2026-11-25', '04:00', '04:59');
        $this->turno('2026-11-25', '05:00', '06:00');
        $corte = ['empresa' => $this->empresa->id, 'desde' => '2026-11-23', 'hasta' => '2026-11-25'];

        $this->actingAs($this->admin)->get(route('prefacturas.index', $corte))->assertInertia(fn (Assert $p) => $p
            ->where('corte.sinTarifa', ['turnos' => 1, 'servicios' => ['Almacén Sur']])
            ->where('corte.raros', fn ($r) => collect($r)->pluck('minutos')->all() === [961, 59])
            ->where('corte.bloqueo', 'Hay turnos sin tarifa de cobro: el total saldría incompleto.'));
        $this->get(route('prefacturas.descargar', $corte))->assertRedirect(route('prefacturas.index', $corte))
            ->assertSessionHas('error', 'Hay turnos sin tarifa de cobro: el total saldría incompleto.');

        $vacio = [...$corte, 'desde' => '2026-10-01', 'hasta' => '2026-10-07'];
        $this->get(route('prefacturas.index', $vacio))->assertInertia(fn (Assert $p) => $p->where('corte.turnos', 0)->where('corte.bloqueo', 'No hay turnos en estas fechas.'));
        $this->get(route('prefacturas.descargar', $vacio))->assertSessionHas('error', 'No hay turnos en estas fechas.');
        $this->get(route('prefacturas.index', [...$corte, 'hasta' => '2026-11-01']))->assertSessionHasErrors('hasta');
    }

    public function test_cada_quien_ve_solo_los_clientes_que_ve_completos(): void
    {
        $this->tarifa();
        $this->turno('2026-11-23');
        $ajena = Empresa::create(['nombre' => 'Otra']);
        $this->turno('2026-11-23', '18:00', '19:00', ['empresa_id' => $ajena->id, 'sede_id' => null, 'sucursal_id' => null]);

        $completo = $this->usuario(['prefacturas.ver']);
        $this->actingAs($completo)->get('/prefacturas')->assertInertia(fn (Assert $p) => $p->has('corte.clientes', 1)->where('corte.turnos', 1));
        $this->get("/prefacturas?empresa={$ajena->id}")->assertNotFound();
        $this->get("/prefacturas/descargar?empresa={$this->empresa->id}")->assertForbidden();

        // De una sola sucursal, el cobro le saldría incompleto
        $parcial = $this->usuario(['prefacturas.ver', 'prefacturas.descargar'], ['sede_id' => $this->sur->sede_id, 'sucursal_id' => $this->sur->id]);
        $this->actingAs($parcial)->get('/prefacturas')->assertOk()->assertInertia(fn (Assert $p) => $p->where('corte', null));
        $this->get("/prefacturas/descargar?empresa={$this->empresa->id}")->assertNotFound();
        $this->get('/prefacturas/descargar')->assertNotFound();

        $this->actingAs($this->usuario(['turnos.ver', 'tarifas.ver']))->get('/prefacturas')->assertForbidden();
    }

    public function test_una_empresa_eliminada_se_puede_cobrar(): void
    {
        $this->tarifa();
        $this->turno('2026-11-23');
        $this->empresa->delete();

        $this->actingAs($this->admin)->get('/prefacturas')->assertInertia(fn (Assert $p) => $p->where('corte.turnos', 1)->where('corte.bloqueo', null));
    }
}
