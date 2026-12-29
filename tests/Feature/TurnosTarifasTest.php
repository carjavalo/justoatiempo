<?php

namespace Tests\Feature;

use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Models\Vehiculo;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** El cuadro de operaciones (registrar, calcular, corregir y eliminar turnos) y la edición de las tarifas. */
class TurnosTarifasTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $persona;

    private Empresa $empresa;

    private Sucursal $sur;

    private Sucursal $norte;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-25 10:00');
        $this->admin = User::factory()->admin()->create();
        $this->empresa = Empresa::create(['nombre' => 'Transportes del Valle']);
        $sede = Sede::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Almacén']);
        $this->sur = Sucursal::create(['sede_id' => $sede->id, 'nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        $this->norte = Sucursal::create(['sede_id' => $sede->id, 'nombre' => 'Cali Norte', 'ciudad' => 'Cali']);
        $this->persona = User::factory()->sinAcceso()->create(['name' => 'Ana Ríos', 'cedula' => '1001']);
    }

    private function clave(?Sucursal $s = null): string
    {
        $s ??= $this->sur;

        return "{$this->empresa->id}-{$s->sede_id}-{$s->id}";
    }

    private function datosTurno(array $datos = []): array
    {
        return ['fecha' => '2026-11-23', 'lugar' => $this->clave(), 'user_id' => $this->persona->id, 'vehiculo_id' => '', 'analista' => ' Luz Mar ', 'hora_inicio' => '05:55', 'hora_fin' => '17:03', ...$datos];
    }

    private function datosTarifa(array $datos = []): array
    {
        return [
            'tipo' => 'cobro', 'nombre' => 'Cobro 2026', 'lugar' => "{$this->empresa->id}-0-0", 'ciudad' => '', 'desde' => '2026-01-01',
            'turno' => 135627, 'turno_dominical' => 237347, 'extra_diurna' => 26634, 'extra_nocturna' => 37287, 'recargo_nocturno' => 6476.05,
            'extra_dominical_diurna' => 42614, 'extra_dominical_nocturna' => 53268, 'recargo_nocturno_dominical' => 11333.0883,
            'administracion' => 3, 'imprevistos' => 3, 'utilidad' => 11, 'iva_utilidad' => 19,
            'minutos_turno' => 420, 'noche_desde' => '19:00', 'noche_hasta' => '06:00', 'recargo_en_extra' => true, 'recargo_madrugada' => false,
            ...$datos,
        ];
    }

    private function crearTarifa(array $datos = []): Tarifa
    {
        $this->actingAs($this->admin)->post('/tarifas', $this->datosTarifa($datos))->assertSessionHasNoErrors()->assertSessionHas('success');

        return Tarifa::latest('id')->first();
    }

    private function usuario(array $permisos, string $alcance = Permisos::ALCANCE_ASIGNACION, ?Sucursal $en = null): User
    {
        $rol = RolUsuario::create(['nombre' => 'Rol '.uniqid(), 'permisos' => $permisos, 'alcance' => $alcance, 'activo' => true]);

        return User::factory()->create(['rol_id' => $rol->id, ...($en ? ['empresa_id' => $this->empresa->id, 'sede_id' => $en->sede_id, 'sucursal_id' => $en->id, 'linea_servicio_id' => LineaServicio::logistica()->id] : [])])->refresh();
    }

    public function test_registra_un_turno_y_el_cuadro_lo_calcula(): void
    {
        $this->crearTarifa();
        $vehiculo = Vehiculo::create(['placa' => 'SNX708', 'activo' => true]);
        $this->post('/turnos', $this->datosTurno(['vehiculo_id' => $vehiculo->id]))->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Turno de Ana Ríos guardado: 23/11/2026, de 5:55 a 17:03.');
        $turno = TurnoTrabajado::sole();
        $this->assertSame([$this->empresa->id, $this->sur->sede_id, $this->sur->id, 'Luz Mar', $this->admin->id], [$turno->empresa_id, $turno->sede_id, $turno->sucursal_id, $turno->analista, $turno->registrado_por]);

        $this->get('/turnos')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('turnos/index')
            // Sin fechas, la semana del último turno
            ->where('filtros.desde', '2026-11-23')->where('filtros.hasta', '2026-11-25')
            ->where('semanas.anterior', ['2026-11-16', '2026-11-22'])->where('semanas.siguiente', null)
            ->has('turnos.data', 1)
            ->where('turnos.data.0.servicio', 'Almacén Sur')->where('turnos.data.0.placa', 'SNX708')
            ->where('turnos.data.0.minutos', 668)->where('turnos.data.0.extraDiurna', 248)
            ->where('turnos.data.0.total', fn ($v) => abs($v - 245714.2) < 0.01)
            ->where('resumen.turnos', 1)->where('resumen.total', fn ($v) => abs($v - 245714.2) < 0.01)
            // Los turnos se registran en el lugar más específico
            ->where('lugares', fn ($l) => collect($l)->where('hoja', true)->pluck('clave')->all() === [$this->clave($this->norte), $this->clave()])
            ->where('analistas', ['Luz Mar']));

        $this->getJson('/turnos/calcular?'.http_build_query(['fecha' => '2026-11-22', 'lugar' => $this->clave(), 'hora_inicio' => '20:00', 'hora_fin' => '04:00']))
            ->assertOk()->assertJson(['minutos' => 480, 'dominical' => true, 'festivo' => false, 'otroDia' => true, 'extraNocturna' => 60, 'recargoNocturno' => 480, 'sinTarifa' => false]);
    }

    public function test_avisa_lo_que_esta_mal_en_un_turno(): void
    {
        $inactiva = User::factory()->sinAcceso()->create(['activo' => false]);
        $this->actingAs($this->admin);
        foreach ([
            [['fecha' => '2026-11-26'], ['fecha' => 'La fecha no puede ser futura.']],
            [['fecha' => '2024-11-23'], ['fecha' => 'Revisa el año: la fecha es de hace más de dos años.']],
            [['lugar' => "{$this->empresa->id}-0-0"], ['lugar' => 'Elige un lugar de la lista.']],
            [['user_id' => $inactiva->id], ['user_id' => 'Elige una persona activa de la lista.']],
            [['user_id' => ''], ['user_id' => 'Elige a la persona.']],
            [['vehiculo_id' => 999], ['vehiculo_id' => 'Elige un vehículo activo de la lista, o bodega.']],
            [['hora_fin' => '05:55'], ['hora_fin' => 'La hora de fin es igual a la de inicio.']],
            [['hora_inicio' => '25:00'], ['hora_inicio' => 'Escribe la hora de 00:00 a 23:59 (p. ej. 6:30).']],
        ] as [$datos, $error]) {
            $this->post('/turnos', $this->datosTurno($datos))->assertSessionHasErrors($error);
        }
        $this->assertSame(0, TurnoTrabajado::count());
    }

    public function test_una_persona_no_tiene_dos_turnos_a_la_vez(): void
    {
        $this->actingAs($this->admin)->post('/turnos', $this->datosTurno(['hora_inicio' => '18:00', 'hora_fin' => '02:00']))->assertSessionHasNoErrors();
        $primero = TurnoTrabajado::sole();
        // El mismo turno otra vez, y uno que empieza antes de que termine el de anoche
        foreach ([['hora_inicio' => '18:00', 'hora_fin' => '02:00'], ['fecha' => '2026-11-24', 'hora_inicio' => '01:00', 'hora_fin' => '08:00', 'lugar' => $this->clave($this->norte)]] as $datos) {
            $this->post('/turnos', $this->datosTurno($datos))
                ->assertSessionHasErrors(['hora_inicio' => 'Se cruza con otro turno de esta persona: el 23/11/2026 de 18:00 a 2:00, en Almacén Sur.']);
        }
        // Seguidos sí, y otra persona también
        $this->post('/turnos', $this->datosTurno(['hora_inicio' => '08:00', 'hora_fin' => '18:00']))->assertSessionHasNoErrors();
        $this->post('/turnos', $this->datosTurno(['fecha' => '2026-11-24', 'hora_inicio' => '02:00', 'hora_fin' => '08:00']))->assertSessionHasNoErrors();
        $this->post('/turnos', $this->datosTurno(['user_id' => User::factory()->sinAcceso()->create()->id, 'hora_inicio' => '18:00', 'hora_fin' => '02:00']))->assertSessionHasNoErrors();
        // Editarlo no se cruza consigo mismo
        $this->put("/turnos/{$primero->id}", $this->datosTurno(['hora_inicio' => '18:30', 'hora_fin' => '02:00']))->assertSessionHasNoErrors();
        $this->assertSame(4, TurnoTrabajado::count());
    }

    public function test_editar_conserva_lo_que_ya_no_se_ofrece_y_todo_queda_en_la_bitacora(): void
    {
        $vehiculo = Vehiculo::create(['placa' => 'SNX708', 'activo' => true]);
        $this->actingAs($this->admin)->post('/turnos', $this->datosTurno(['vehiculo_id' => $vehiculo->id]));
        $turno = TurnoTrabajado::sole();
        $vehiculo->update(['activo' => false]);
        $this->persona->update(['activo' => false]);
        $this->sur->update(['activo' => false]);

        $this->put("/turnos/{$turno->id}", $this->datosTurno(['vehiculo_id' => $vehiculo->id, 'hora_fin' => '18:00']))->assertSessionHasNoErrors();
        $cambios = Bitacora::where('modelo_tipo', TurnoTrabajado::class)->where('accion', 'editada')->sole()->cambios;
        $this->assertSame(['antes' => '5:55 a 17:03', 'despues' => '5:55 a 18:00'], $cambios['horas']);
        $this->assertArrayNotHasKey('persona', $cambios);

        $this->delete("/turnos/{$turno->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($turno);
        $this->assertSame('5:55 a 18:00', Bitacora::where('modelo_tipo', TurnoTrabajado::class)->where('accion', 'eliminada')->sole()->cambios['horas']);
    }

    public function test_cada_quien_ve_y_registra_solo_en_sus_lugares_y_sin_los_valores(): void
    {
        $this->crearTarifa();
        $this->post('/turnos', $this->datosTurno());
        $this->post('/turnos', $this->datosTurno(['lugar' => $this->clave($this->norte), 'fecha' => '2026-11-24']));
        $delNorte = TurnoTrabajado::where('sucursal_id', $this->norte->id)->sole();

        $digita = $this->usuario(['turnos.registrar', 'turnos.editar', 'turnos.eliminar', 'tarifas.ver'], en: $this->sur);
        Asignacion::create(['user_id' => $this->persona->id, 'empresa_id' => $this->empresa->id, 'sede_id' => $this->sur->sede_id, 'sucursal_id' => $this->sur->id, 'fecha_inicio' => '2026-01-01', 'duracion' => 'indefinida'])
            ->lineas()->sync([LineaServicio::logistica()->id]);

        $this->actingAs($digita)->get('/turnos')->assertInertia(fn (Assert $p) => $p
            ->has('turnos.data', 1)->where('turnos.data.0.servicio', 'Almacén Sur')
            // Las horas sí; los pesos no (las tarifas reúnen a todas las empresas: no se le abren)
            ->where('turnos.data.0.extraDiurna', 248)->where('turnos.data.0.total', null)->where('turnos.data.0.valorTurno', null)
            ->where('resumen.total', null)->where('conValores', false)
            ->has('lugares', 1));
        $this->get('/tarifas')->assertForbidden();
        $consulta = ['fecha' => '2026-11-23', 'hora_inicio' => '06:00', 'hora_fin' => '14:00'];
        $this->getJson('/turnos/calcular?'.http_build_query([...$consulta, 'lugar' => $this->clave()]))->assertOk()->assertJson(['total' => null, 'extraDiurna' => 60]);
        $this->getJson('/turnos/calcular?'.http_build_query([...$consulta, 'lugar' => $this->clave($this->norte)]))->assertForbidden();

        $this->post('/turnos', $this->datosTurno(['fecha' => '2026-11-20', 'lugar' => $this->clave($this->norte)]))->assertSessionHasErrors('lugar');
        $this->post('/turnos', $this->datosTurno(['fecha' => '2026-11-20']))->assertSessionHasNoErrors();
        $this->put("/turnos/{$delNorte->id}", $this->datosTurno())->assertForbidden();
        $this->delete("/turnos/{$delNorte->id}")->assertForbidden();

        // Solo ver: sin formulario ni acciones
        $mira = $this->usuario(['turnos.ver'], Permisos::ALCANCE_TODO);
        $this->actingAs($mira)->get('/turnos')->assertInertia(fn (Assert $p) => $p->has('turnos.data', 2)->where('personas', []));
        $this->post('/turnos', $this->datosTurno())->assertForbidden();
        $this->delete("/turnos/{$delNorte->id}")->assertForbidden();
    }

    public function test_filtra_el_cuadro_y_avisa_los_turnos_sin_tarifa(): void
    {
        $this->crearTarifa(['lugar' => $this->clave()]);
        $otra = User::factory()->sinAcceso()->create(['name' => 'Beto Paz', 'cedula' => '2002']);
        $this->post('/turnos', $this->datosTurno());
        $this->post('/turnos', $this->datosTurno(['lugar' => $this->clave($this->norte), 'user_id' => $otra->id]));

        $this->get('/turnos')->assertInertia(fn (Assert $p) => $p->where('resumen.turnos', 2)->where('resumen.sinTarifa', 1));
        foreach (['q=beto', 'q=2002', 'lugar='.$this->clave($this->norte)] as $filtro) {
            $this->get("/turnos?{$filtro}")->assertInertia(fn (Assert $p) => $p
                ->has('turnos.data', 1)->where('turnos.data.0.persona', 'Beto Paz')->where('turnos.data.0.sinTarifa', true)->where('turnos.data.0.minutos', 668));
        }
        $this->get('/turnos?desde=2026-11-01&hasta=2026-11-10')->assertInertia(fn (Assert $p) => $p->has('turnos.data', 0)->where('hay', true));
    }

    public function test_cambiar_precios_conserva_lo_trabajado_antes(): void
    {
        $vieja = $this->crearTarifa();
        $this->post('/turnos', $this->datosTurno(['fecha' => '2026-11-20', 'hora_inicio' => '07:00', 'hora_fin' => '12:00']));
        $this->post('/turnos', $this->datosTurno(['fecha' => '2026-11-24', 'hora_inicio' => '07:00', 'hora_fin' => '12:00']));
        $nueva = $this->crearTarifa(['nombre' => 'Cobro nuevo', 'desde' => '2026-11-23', 'turno' => 150000]);
        $futura = $this->crearTarifa(['nombre' => 'Cobro 2027', 'desde' => '2027-01-01']);

        $this->get('/turnos?desde=2026-11-16&hasta=2026-11-25')->assertInertia(fn (Assert $p) => $p
            ->where('turnos.data.0.total', 150000)->where('turnos.data.1.total', 135627));
        $this->get('/tarifas')->assertInertia(fn (Assert $p) => $p->component('tarifas/index')
            ->where('tarifas', fn ($t) => collect($t)->map(fn ($x) => [$x['id'], $x['estado'], $x['turnos']])->all() === [[$futura->id, 'programada', 0], [$nueva->id, 'vigente', 1], [$vieja->id, 'anterior', 1]]));

        // Con turnos no se elimina; sin ellos, sí
        $this->delete("/tarifas/{$vieja->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($vieja);
        $this->delete("/tarifas/{$futura->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($futura);
    }

    public function test_valida_y_corrige_una_tarifa(): void
    {
        $tarifa = $this->crearTarifa();
        $this->assertSame([6476.05, 11333.0883], [$tarifa->recargo_nocturno, $tarifa->recargo_nocturno_dominical]);
        foreach ([
            [[], ['desde' => 'Ya hay una tarifa de este lugar que empieza ese día: Cobro 2026.']],
            [['turno' => 135.627], ['turno' => 'Revisa el valor: es menor que $1.000.']],
            [['extra_diurna' => ''], ['extra_diurna' => 'Escribe este valor (0 si no aplica).']],
            [['noche_desde' => '07:00'], ['noche_desde' => 'Escribe una hora de la tarde o la noche (p. ej. 19:00).']],
            [['lugar' => '999-0-0'], ['lugar' => 'Elige un lugar de la lista.']],
            [['minutos_turno' => 'siete'], ['minutos_turno' => 'Escribe la duración en horas y minutos, desde 1:00 (p. ej. 7:00).']],
        ] as [$datos, $error]) {
            $this->post('/tarifas', $this->datosTarifa($datos))->assertSessionHasErrors($error);
        }

        $this->put("/tarifas/{$tarifa->id}", $this->datosTarifa(['turno' => 140000]))->assertSessionHasNoErrors();
        $this->assertEquals(['antes' => 135627, 'despues' => 140000], Bitacora::where('modelo_tipo', Tarifa::class)->where('accion', 'editada')->sole()->cambios['turno']);
        $this->assertCount(2, Bitacora::where('modelo_tipo', Tarifa::class)->sole()->cambios);

        // La de pago no lleva los porcentajes de la prefactura, y la de una sucursal no repite su ciudad
        $pago = $this->crearTarifa(['tipo' => 'pago', 'nombre' => 'Pago', 'lugar' => $this->clave(), 'ciudad' => 'Cali', 'turno_proporcional' => true, 'auxilio_mes' => 249095, 'salud_pension' => 8]);
        $this->assertSame([0.0, 0.0, null], [$pago->administracion, $pago->utilidad, $pago->ciudad]);
        $general = $this->crearTarifa(['nombre' => 'General Bogotá', 'lugar' => '', 'ciudad' => 'Bogotá']);
        $this->assertSame([null, 'Bogotá'], [$general->empresa_id, $general->ciudad]);
        $this->assertSame($general->id, Tarifa::para('cobro', today(), 999, ciudad: 'BOGOTA')?->id);
        $this->assertNull(Tarifa::para('cobro', today(), 999, ciudad: 'Cali'));
    }

    public function test_el_menu_y_los_permisos(): void
    {
        $this->assertContains('tarifas.editar', $this->admin->permisos());
        $this->actingAs($this->admin)->get('/panel')->assertInertia(fn (Assert $p) => $p
            ->where('menu', fn ($m) => collect($m)->firstWhere('titulo', 'Liquidación')['items'][0]['href'] === '/turnos'));

        $sinPermiso = User::factory()->coordinador()->create();
        $this->actingAs($sinPermiso)->get('/turnos')->assertForbidden();
        // Quien solo digita entra al panel y tiene el cuadro en su menú
        $digita = $this->usuario(['turnos.registrar'], en: $this->sur);
        $this->actingAs($digita)->get('/panel')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('menu', fn ($m) => collect($m)->pluck('items')->flatten(1)->pluck('titulo')->contains('Cuadro de operaciones')));
    }
}
