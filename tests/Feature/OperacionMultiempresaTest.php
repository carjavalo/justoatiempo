<?php

namespace Tests\Feature;

use App\Enums\EstadoAsistencia;
use App\Enums\EstadoInforme;
use App\Enums\EstadoOrden;
use App\Enums\TipoAccion;
use App\Models\AccionDesempeno;
use App\Models\Asignacion;
use App\Models\Carga;
use App\Models\Empresa;
use App\Models\InformeDiario;
use App\Models\LineaServicio;
use App\Models\NovedadLinea;
use App\Models\Orden;
use App\Models\Programacion;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\OperacionLinea;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Una misma persona trabaja en varias empresas y sedes a la vez: no queda programada a la misma hora en dos
 * operaciones, las novedades aceptan a quien trabaja allí con la misma regla de la programación, y cada empresa solo
 * ve las acciones de desempeño que se registraron en ella.
 */
class OperacionMultiempresaTest extends TestCase
{
    use RefreshDatabase;

    private LineaServicio $aseo;

    private Empresa $bodegas;

    private Empresa $clinica;

    private User $coordBodegas;

    private User $coordClinica;

    private User $ana;

    protected function setUp(): void
    {
        parent::setUp();
        $this->aseo = LineaServicio::where('slug', 'aseo-general')->sole();
        $this->bodegas = Empresa::create(['nombre' => 'Bodegas del Valle']);
        $this->clinica = Empresa::create(['nombre' => 'Clínica Norte']);
        $this->bodegas->lineas()->attach($this->aseo);
        $this->clinica->lineas()->attach($this->aseo);
        $this->coordBodegas = User::factory()->coordinador()->create(['linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
        $this->coordClinica = User::factory()->coordinador()->create(['linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->clinica->id]);
        // Ana hace aseo en las dos empresas
        $this->ana = User::factory()->sinAcceso()->create(['name' => 'Ana Ríos', 'cedula' => '1001', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
        $this->asignar($this->ana, $this->clinica, null, null, $this->aseo);
    }

    private function asignar(User $persona, Empresa $empresa, ?Sede $sede, ?Sucursal $sucursal, LineaServicio $linea): Asignacion
    {
        $asignacion = Asignacion::create([
            'user_id' => $persona->id, 'empresa_id' => $empresa->id, 'sede_id' => $sede?->id, 'sucursal_id' => $sucursal?->id,
            'fecha_inicio' => today()->subYear()->toDateString(), 'duracion' => 'indefinida',
        ]);
        $asignacion->lineas()->sync([$linea->id]);

        return $asignacion;
    }

    private function programar(Empresa $empresa, ?string $fecha = null, ?Sede $sede = null, ?Sucursal $sucursal = null): Programacion
    {
        return Programacion::create([
            'fecha' => $fecha ?? today()->toDateString(), 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $empresa->id,
            'sede_id' => $sede?->id, 'sucursal_id' => $sucursal?->id, 'personas_requeridas' => 2,
        ]);
    }

    public function test_nadie_queda_programado_a_la_misma_hora_en_dos_operaciones(): void
    {
        $enClinica = $this->programar($this->clinica);
        $enClinica->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '08:00', 'hora_salida' => '12:00']);
        $enBodegas = $this->programar($this->bodegas);

        // Se cruza con su turno en la clínica: no se agrega, y no se nombra la empresa que quien programa no ve
        $this->actingAs($this->coordBodegas)
            ->post("/programacion/{$enBodegas->id}/personas", ['personas' => [$this->ana->id], 'hora_entrada' => '07:00', 'hora_salida' => '17:00'])
            ->assertSessionHasErrors(['personas' => 'Ana Ríos ya está programada de 08:00 a 12:00 ese día en otra operación. Desmárcala o cambia el turno.']);
        $this->assertSame(0, $enBodegas->asignaciones()->count());

        // Un turno partido (de 12:00 a 17:00) no se cruza
        $this->post("/programacion/{$enBodegas->id}/personas", ['personas' => [$this->ana->id], 'hora_entrada' => '12:00', 'hora_salida' => '17:00'])
            ->assertSessionHas('success', 'Se agregó 1 persona a la programación.');

        // Junto a la persona se dice dónde más tiene turno: el lugar solo a quien lo ve
        $this->get('/lineas/aseo-general/programacion')->assertInertia(fn (Assert $p) => $p
            ->where('programaciones.0.personas.0.otrosLugares', ['otra operación (08:00 a 12:00)']));
        $this->actingAs(User::factory()->admin()->create())->get("/lineas/aseo-general/programacion?lugar={$this->clave($this->bodegas)}")
            ->assertInertia(fn (Assert $p) => $p->where('programaciones.0.personas.0.otrosLugares', ['Clínica Norte (08:00 a 12:00)']));

        // Cambiar su turno para que pise el otro tampoco
        $fila = $enBodegas->asignaciones()->sole();
        $this->actingAs($this->coordBodegas)->patch("/programacion/personas/{$fila->id}", ['hora_entrada' => '10:00', 'hora_salida' => '14:00'])
            ->assertSessionHasErrors(['hora_entrada']);
        $this->assertSame('12:00', substr($fila->fresh()->hora_entrada, 0, 5));

        // Sin horas en el otro turno no se sabe si se cruzan: se agrega con un aviso
        $eva = User::factory()->sinAcceso()->create(['name' => 'Eva Paz', 'cedula' => '1004', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
        $this->asignar($eva, $this->clinica, null, null, $this->aseo);
        $enClinica->asignaciones()->create(['user_id' => $eva->id]);
        $this->post("/programacion/{$enBodegas->id}/personas", ['personas' => [$eva->id], 'hora_entrada' => '07:00', 'hora_salida' => '17:00'])
            ->assertSessionHas('success', 'Se agregó 1 persona a la programación. Eva Paz también tiene turno ese día en otro lugar: falta alguna hora para saber si los turnos se cruzan, revísalos.');
    }

    public function test_nadie_queda_presente_a_la_misma_hora_en_dos_lugares_ni_se_mueve_con_un_turno_cruzado(): void
    {
        // Un cruce de antes de la regla: Ana quedó presente en la clínica de 08:00 a 12:00 y en Bodegas de 09:00 a 11:00
        $enClinica = $this->programar($this->clinica);
        $enClinica->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '08:00', 'hora_salida' => '12:00', 'asistencia' => EstadoAsistencia::Asistio]);
        $enBodegas = $this->programar($this->bodegas);
        $fila = $enBodegas->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '09:00', 'hora_salida' => '11:00']);
        $luis = User::factory()->sinAcceso()->create(['name' => 'Luis Mora', 'cedula' => '1002', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
        $enBodegas->asignaciones()->create(['user_id' => $luis->id, 'hora_entrada' => '09:00', 'hora_salida' => '11:00']);

        $this->actingAs($this->coordBodegas)->patch("/programacion/personas/{$fila->id}/asistencia", ['asistencia' => 'asistio'])
            ->assertSessionHasErrors(['asistencia' => 'Ana Ríos ya está presente de 08:00 a 12:00 ese día en otra operación. No puede estar en dos lugares a la misma hora.']);
        // Que no asistió sí se registra
        $this->patch("/programacion/personas/{$fila->id}/asistencia", ['asistencia' => 'falta'])->assertSessionHasNoErrors();
        $this->patch("/programacion/personas/{$fila->id}/asistencia", ['asistencia' => null])->assertSessionHasNoErrors();

        // Al marcar presentes a todos, Ana queda sin marcar y se dice por qué
        $this->post("/programacion/{$enBodegas->id}/asistencia")
            ->assertSessionHas('success', '1 persona quedó presente. Ana Ríos no: ya quedó presente a la misma hora en otro lugar.');
        $this->assertNull($fila->fresh()->asistencia);

        // Tampoco pasa a otro lugar con ese turno
        $planta = $this->programar($this->bodegas, null, $this->sede('Planta Yumbo', [], $this->bodegas));
        $this->patch("/programacion/personas/{$fila->id}/mover", ['programacion_id' => $planta->id])
            ->assertSessionHasErrors(['programacion_id']);
        $this->assertSame($enBodegas->id, $fila->fresh()->programacion_id);
    }

    public function test_al_copiar_un_dia_no_se_copia_a_quien_ya_tiene_turno_a_esa_hora(): void
    {
        $luis = User::factory()->sinAcceso()->create(['name' => 'Luis Mora', 'cedula' => '1002', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
        $ayer = $this->programar($this->bodegas, today()->subDay()->toDateString());
        $ayer->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '07:00', 'hora_salida' => '17:00']);
        $ayer->asignaciones()->create(['user_id' => $luis->id, 'hora_entrada' => '07:00', 'hora_salida' => '17:00']);
        // Hoy Ana ya tiene turno en la clínica a esa hora
        $this->programar($this->clinica)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '08:00', 'hora_salida' => '12:00']);

        $this->actingAs($this->coordBodegas)
            ->post('/lineas/aseo-general/programacion/copiar', ['desde' => today()->subDay()->toDateString(), 'fecha' => today()->toDateString()])
            ->assertSessionHas('success', 'Se copió la programación de 1 lugar. No se copió a Ana Ríos: ese día ya tiene un turno a la misma hora en otro lugar.');

        $hoy = Programacion::where('empresa_id', $this->bodegas->id)->whereDate('fecha', today())->sole();
        $this->assertSame([$luis->id], $hoy->asignaciones()->pluck('user_id')->all());
    }

    public function test_las_novedades_aceptan_a_quien_trabaja_en_toda_la_sede_y_a_quien_cubrio_el_turno(): void
    {
        $planta = $this->sede('Planta Yumbo', [], $this->bodegas);
        $bodega1 = $planta->sucursales()->create(['nombre' => 'Bodega 1', 'ciudad' => 'Yumbo']);
        $sur = $this->sede('Bodega Sur', [], $this->bodegas);
        // Quien coordina solo la Bodega 1; Pedro trabaja en toda la planta; Marta en otra sede, pero hoy cubrió la Bodega 1
        $coordinador = User::factory()->coordinador()->create(['linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $planta->id, 'sucursal_id' => $bodega1->id]);
        $pedro = User::factory()->sinAcceso()->create(['name' => 'Pedro Gil', 'cedula' => '1005', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $planta->id]);
        $marta = User::factory()->sinAcceso()->create(['name' => 'Marta Gil', 'cedula' => '1006', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $sur->id]);
        $this->programar($this->bodegas, null, $planta, $bodega1)->asignaciones()->create(['user_id' => $marta->id]);
        $lugar = OperacionLinea::clave($this->bodegas->id, $planta->id, $bodega1->id);
        $novedad = fn (User $u, string $fecha) => [
            'fecha' => $fecha, 'lugar' => $lugar, 'user_id' => $u->id, 'tipo' => 'Llegada tarde', 'gravedad' => 'leve', 'descripcion' => 'Llegó 7:20.',
        ];

        // La misma regla de la programación: Pedro (toda la sede) se ofrece en la sucursal; Marta, el día que la cubrió
        $this->actingAs($coordinador)->get('/lineas/aseo-general/novedades')->assertInertia(fn (Assert $p) => $p
            ->where('personas', fn ($l) => collect($l)->firstWhere('id', $pedro->id)['lugares'] === [$lugar]
                && collect($l)->firstWhere('id', $marta->id)['turnos'] === [today()->toDateString()."|{$lugar}"]));

        $this->post('/lineas/aseo-general/novedades', $novedad($pedro, today()->toDateString()))->assertSessionHasNoErrors();
        $this->post('/lineas/aseo-general/novedades', $novedad($marta, today()->toDateString()))->assertSessionHasNoErrors();
        // Otro día Marta no estaba allí
        $this->post('/lineas/aseo-general/novedades', $novedad($marta, today()->subDay()->toDateString()))->assertSessionHasErrors(['user_id']);
        $this->assertSame(2, NovedadLinea::count());
    }

    public function test_las_acciones_de_una_novedad_quedan_en_su_lugar_y_la_otra_empresa_no_las_ve(): void
    {
        $this->programar($this->bodegas)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '06:00', 'hora_salida' => '10:00', 'asistencia' => EstadoAsistencia::Asistio]);
        $this->programar($this->clinica)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '14:00', 'hora_salida' => '20:00', 'asistencia' => EstadoAsistencia::Asistio]);
        $this->actingAs($this->coordClinica)->post('/lineas/aseo-general/novedades', [
            'fecha' => today()->toDateString(), 'lugar' => $this->clave($this->clinica), 'user_id' => $this->ana->id,
            'tipo' => 'Abandono del puesto', 'gravedad' => 'grave', 'descripcion' => 'Salió antes.',
        ])->assertSessionHasNoErrors();
        $this->patch('/novedades/'.NovedadLinea::sole()->id, ['estado' => 'cerrada', 'seguimiento' => 'Se habló con ella.', 'accion' => TipoAccion::LlamadoEscrito->value])
            ->assertSessionHasNoErrors();

        $accion = AccionDesempeno::sole();
        $this->assertSame([$this->clinica->id, null, null], [$accion->empresa_id, $accion->sede_id, $accion->sucursal_id]);

        // En el informe de la clínica sale el llamado; en el de Bodegas, no
        $this->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p
            ->where('lugares.0.personas.0.acciones', ['Llamado de atención escrito']));
        $this->actingAs($this->coordBodegas)->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p
            ->where('lugares.0.lugar', 'Bodegas del Valle')
            ->where('lugares.0.personas.0.acciones', []));
    }

    public function test_cada_empresa_ve_solo_las_acciones_de_desempeno_que_se_registraron_en_ella(): void
    {
        $tugo = $this->sede('TuGo');
        $sodimac = $this->sede('Sodimac', [], $this->empresa('Logística Sur'));
        $logistica = LineaServicio::logistica();
        $coordDitransa = User::factory()->coordinador()->create(['empresa_id' => $tugo->empresa_id]);
        $coordSur = User::factory()->coordinador()->create(['empresa_id' => $sodimac->empresa_id]);
        $juan = User::factory()->sinAcceso()->create(['name' => 'Juan Plaza', 'cedula' => '2001', 'empresa_id' => $tugo->empresa_id, 'sede_id' => $tugo->id]);
        $this->asignar($juan, $sodimac->empresa, $sodimac, null, $logistica);
        // Entregó ayer en las dos operaciones
        $carga = Carga::create(['archivo_nombre' => 'p.xlsx', 'archivo_path' => 'p', 'archivo_hash' => str_repeat('b', 64)]);
        foreach ([$tugo, $sodimac] as $i => $sede) {
            Orden::create([
                'carga_id' => $carga->id, 'fecha_operacion' => today()->subDay()->toDateString(), 'sede_id' => $sede->id, 'auxiliar_id' => $juan->id,
                'auxiliar_nombre' => 'JUAN PLAZA', 'codigo_orden' => "PD{$i}", 'estado' => EstadoOrden::Aprobada, 'productos' => 1, 'productos_entregados' => 1, 'tiene_imagenes' => true,
            ]);
        }

        // Logística Sur le registra un llamado de atención desde el seguimiento (sin informe): queda en su sede
        $this->actingAs($coordSur)->post('/seguimiento/acciones', ['user_id' => $juan->id, 'tipo' => TipoAccion::LlamadoEscrito->value, 'descripcion' => 'Llegó tarde a Sodimac'])
            ->assertSessionHasNoErrors();
        $llamado = AccionDesempeno::sole();
        $this->assertSame([$sodimac->empresa_id, $sodimac->id], [$llamado->empresa_id, $llamado->sede_id]);
        // Una de antes, sin lugar: solo la ve quien la registró
        AccionDesempeno::create(['user_id' => $juan->id, 'linea_servicio_id' => $logistica->id, 'fecha' => today(), 'tipo' => TipoAccion::Retroalimentacion, 'descripcion' => 'Antigua', 'registrado_por' => $coordSur->id]);

        $this->get('/seguimiento')->assertInertia(fn (Assert $p) => $p
            ->where('personas.0.conteo.llamado_escrito', 1)
            ->where('personas.0.conteo.retroalimentacion', 1));

        // Ditransa ve a Juan por sus entregas en TuGo, pero no lo que le registró la otra empresa
        $this->actingAs($coordDitransa)->get('/seguimiento')->assertInertia(fn (Assert $p) => $p
            ->where('personas.0.nombre', 'Juan Plaza')
            ->where('personas.0.conteo.llamado_escrito', 0)
            ->where('personas.0.conteo.retroalimentacion', 0)
            ->has('personas.0.acciones', 0));
        $this->post('/seguimiento/acciones', ['user_id' => $juan->id, 'tipo' => TipoAccion::Felicitacion->value])->assertSessionHasNoErrors();
        $felicitacion = AccionDesempeno::where('tipo', TipoAccion::Felicitacion)->sole();
        $this->assertSame([$tugo->empresa_id, $tugo->id], [$felicitacion->empresa_id, $felicitacion->sede_id]);

        // En el tablero, lo mismo: sus acciones recientes y las del ranking
        $this->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p
            ->where('acciones', fn ($a) => collect($a)->pluck('tipo')->all() === ['felicitacion'])
            ->where('ranking.0.felicitaciones', 1)
            ->where('ranking.0.llamados', 0));
        // Quien ve toda la operación ve las tres
        $this->actingAs(User::factory()->admin()->create())->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p->has('acciones', 3));

        // La otra empresa no la cambia; quien la registró la elimina sin borrarla: queda en la bitácora
        $this->actingAs($coordDitransa)->delete("/seguimiento/acciones/{$llamado->id}")->assertForbidden();
        $this->actingAs($coordSur)->delete("/seguimiento/acciones/{$llamado->id}")
            ->assertSessionHas('success', 'Se eliminó la acción «Llamado de atención escrito» de Juan Plaza.');
        $this->assertSoftDeleted($llamado);
        $this->assertDatabaseHas('bitacora', ['accion' => 'eliminada', 'modelo_tipo' => AccionDesempeno::class, 'modelo_id' => $llamado->id]);
    }

    public function test_el_seguimiento_registra_la_accion_en_la_sede_que_se_esta_viendo_y_no_adivina(): void
    {
        [$tugo, $sodimac, $juan] = $this->juanEnDosOperaciones();
        $coordDitransa = User::factory()->coordinador()->create(['empresa_id' => $tugo->empresa_id]);
        $coordSur = User::factory()->coordinador()->create(['empresa_id' => $sodimac->empresa_id]);
        $admin = User::factory()->admin()->create();
        $llamado = ['user_id' => $juan->id, 'tipo' => TipoAccion::LlamadoAtencion->value, 'descripcion' => 'Por lo de Sodimac'];

        // El administrador está viendo Sodimac: la acción queda allí, aunque la primera asignación de Juan sea TuGo
        $this->actingAs($admin)->get("/seguimiento?sede={$sodimac->id}")->assertInertia(fn (Assert $p) => $p
            ->where('filtros.sede', (string) $sodimac->id)
            ->where('personas.0.nombre', 'Juan Plaza'));
        $this->post('/seguimiento/acciones', [...$llamado, 'sede' => $sodimac->id])->assertSessionHasNoErrors();
        $accion = AccionDesempeno::sole();
        $this->assertSame([$sodimac->empresa_id, $sodimac->id], [$accion->empresa_id, $accion->sede_id]);

        // Viendo todas las sedes, Juan trabaja en dos empresas: no se adivina, se pide la sede
        $this->post('/seguimiento/acciones', [...$llamado, 'sede' => ''])
            ->assertSessionHasErrors(['sede' => 'Elige la sede para registrar la acción.']);
        // El formulario de antes no envía la sede (ni aunque la página la tenga elegida): tampoco se adivina, y el aviso
        // va donde ese formulario lo muestra
        $this->post('/seguimiento/acciones', $llamado)->assertSessionHasErrors([
            'tipo' => 'Juan Plaza trabaja en varias empresas y no se sabe en cuál registrar la acción: regístrala desde el informe diario de su sede.',
        ]);
        // Una sede que no está en la lista, tampoco
        $this->post('/seguimiento/acciones', [...$llamado, 'sede' => 999999])->assertSessionHasErrors(['sede' => 'Elige una de las sedes de la lista.']);
        $this->assertSame(1, AccionDesempeno::count());

        // La ve quien ve Sodimac, no Ditransa
        $this->actingAs($coordSur)->get('/seguimiento')->assertInertia(fn (Assert $p) => $p->where('personas.0.conteo.llamado_atencion', 1));
        $this->actingAs($coordDitransa)->get('/seguimiento')->assertInertia(fn (Assert $p) => $p->where('personas.0.conteo.llamado_atencion', 0));

        // Quien ve una sola empresa no tiene que elegir: queda en la suya
        $this->post('/seguimiento/acciones', ['user_id' => $juan->id, 'tipo' => TipoAccion::Felicitacion->value])->assertSessionHasNoErrors();
        $felicitacion = AccionDesempeno::where('tipo', TipoAccion::Felicitacion)->sole();
        $this->assertSame([$tugo->empresa_id, $tugo->id], [$felicitacion->empresa_id, $felicitacion->sede_id]);

        // Con el informe del día, el lugar es el del informe: tampoco hace falta la sede
        $informe = InformeDiario::create(['fecha_operacion' => today()->subDay()->toDateString(), 'sede_id' => $sodimac->id, 'estado' => EstadoInforme::Borrador]);
        $this->actingAs($admin)->post('/seguimiento/acciones', ['user_id' => $juan->id, 'informe_id' => $informe->id, 'tipo' => TipoAccion::Retroalimentacion->value])
            ->assertSessionHasNoErrors();
        $retro = AccionDesempeno::where('tipo', TipoAccion::Retroalimentacion)->sole();
        $this->assertSame([$sodimac->empresa_id, $sodimac->id, null], [$retro->empresa_id, $retro->sede_id, $retro->sucursal_id]);
    }

    public function test_quien_ve_una_sola_sede_ve_las_acciones_de_toda_su_empresa(): void
    {
        $tugo = $this->sede('TuGo');
        $coordinador = User::factory()->coordinador()->create(['empresa_id' => $tugo->empresa_id]);
        $juan = User::factory()->sinAcceso()->create(['name' => 'Juan Plaza', 'cedula' => '2001', 'empresa_id' => $tugo->empresa_id, 'sede_id' => $tugo->id]);
        $this->entrega($juan, $tugo, 'PD1');

        // Una novedad de toda la empresa, cerrada con una acción: queda en la empresa, sin sede
        $this->actingAs($coordinador)->post('/lineas/logisticos/novedades', [
            'fecha' => today()->toDateString(), 'lugar' => $this->clave($tugo->empresa), 'user_id' => $juan->id,
            'tipo' => 'Llegada tarde', 'gravedad' => 'leve', 'descripcion' => 'Llegó 7:20.',
        ])->assertSessionHasNoErrors();
        $this->patch('/novedades/'.NovedadLinea::sole()->id, ['estado' => 'cerrada', 'seguimiento' => 'Se habló con él.', 'accion' => TipoAccion::Retroalimentacion->value])
            ->assertSessionHasNoErrors();
        $accion = AccionDesempeno::sole();
        $this->assertSame([$tugo->empresa_id, null, null], [$accion->empresa_id, $accion->sede_id, $accion->sucursal_id]);

        // Con una sola sede, la vista queda en ella: igual ve lo de su empresa
        $this->get('/seguimiento')->assertInertia(fn (Assert $p) => $p
            ->where('filtros.sede', (string) $tugo->id)
            ->where('personas.0.conteo.retroalimentacion', 1));
        $this->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p
            ->where('filtros.sede', $tugo->id)
            ->has('acciones', 1)
            ->where('ranking.0.retroalimentaciones', 1));

        // La de otra empresa, no
        $sur = $this->empresa('Logística Sur');
        AccionDesempeno::create(['user_id' => $juan->id, 'linea_servicio_id' => LineaServicio::logistica()->id, 'empresa_id' => $sur->id, 'fecha' => today(), 'tipo' => TipoAccion::LlamadoAtencion, 'descripcion' => 'Allá', 'registrado_por' => $coordinador->id]);
        $this->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p->has('acciones', 1));
    }

    public function test_la_accion_sin_lugar_toma_el_de_su_informe_o_su_novedad(): void
    {
        $tugo = $this->sede('TuGo');
        $caliSur = $tugo->sucursales()->create(['nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        $informe = InformeDiario::create(['fecha_operacion' => today()->subDay()->toDateString(), 'sede_id' => $tugo->id, 'sucursal_id' => $caliSur->id, 'estado' => EstadoInforme::Borrador]);
        $novedad = NovedadLinea::create([
            'fecha' => today()->toDateString(), 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->clinica->id,
            'user_id' => $this->ana->id, 'tipo' => 'Llegada tarde', 'gravedad' => 'leve', 'descripcion' => 'Llegó tarde.', 'estado' => 'abierta',
        ]);
        $accion = fn (array $datos) => AccionDesempeno::create([
            'user_id' => $this->ana->id, 'linea_servicio_id' => $this->aseo->id, 'fecha' => today(), 'tipo' => TipoAccion::Felicitacion, 'descripcion' => 'Bien', ...$datos,
        ]);

        // Como el seeder: solo con el informe, o solo con la novedad
        $delInforme = $accion(['informe_id' => $informe->id]);
        $this->assertSame([$tugo->empresa_id, $tugo->id, $caliSur->id], [$delInforme->empresa_id, $delInforme->sede_id, $delInforme->sucursal_id]);
        $deLaNovedad = $accion(['novedad_id' => $novedad->id]);
        $this->assertSame([$this->clinica->id, null, null], [$deLaNovedad->empresa_id, $deLaNovedad->sede_id, $deLaNovedad->sucursal_id]);

        // El lugar que se da se respeta; sin informe ni novedad no se inventa uno
        $this->assertSame($this->bodegas->id, $accion(['novedad_id' => $novedad->id, 'empresa_id' => $this->bodegas->id])->empresa_id);
        $this->assertNull($accion([])->empresa_id);
    }

    public function test_quien_trabaja_en_una_sucursal_no_se_ofrece_en_la_vecina(): void
    {
        $planta = $this->sede('Planta Yumbo', [], $this->bodegas);
        $sur = $planta->sucursales()->create(['nombre' => 'Bodega Sur', 'ciudad' => 'Yumbo']);
        $norte = $planta->sucursales()->create(['nombre' => 'Bodega Norte', 'ciudad' => 'Yumbo']);
        $coordinador = User::factory()->coordinador()->create(['linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $planta->id, 'sucursal_id' => $sur->id]);
        $vecina = User::factory()->sinAcceso()->create(['name' => 'Vecina Norte', 'cedula' => '3001', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $planta->id, 'sucursal_id' => $norte->id]);
        $pedro = User::factory()->sinAcceso()->create(['name' => 'Pedro Gil', 'cedula' => '3002', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id, 'sede_id' => $planta->id]);
        $lugar = OperacionLinea::clave($this->bodegas->id, $planta->id, $sur->id);

        // Quien está en toda la planta sí trabaja en la Bodega Sur; quien está en la Bodega Norte, no: ni su nombre ni su
        // cédula llegan a quien coordina la Sur, y nadie llega sin un lugar ni un turno
        $this->actingAs($coordinador)->get('/lineas/aseo-general/novedades')->assertInertia(fn (Assert $p) => $p
            ->where('personas', fn ($l) => collect($l)->pluck('id')->contains($pedro->id)
                && ! collect($l)->pluck('id')->contains($vecina->id)
                && collect($l)->firstWhere('id', $pedro->id)['lugares'] === [$lugar]
                && collect($l)->every(fn ($x) => $x['lugares'] !== [] || $x['turnos'] !== [])));
        $this->post('/lineas/aseo-general/novedades', [
            'fecha' => today()->toDateString(), 'lugar' => $lugar, 'user_id' => $vecina->id, 'tipo' => 'Llegada tarde', 'gravedad' => 'leve', 'descripcion' => 'Llegó 7:20.',
        ])->assertSessionHasErrors(['user_id']);

        // La programación ofrece a las mismas personas
        $this->get('/lineas/aseo-general/programacion')->assertInertia(fn (Assert $p) => $p
            ->where('personasLinea', fn ($l) => collect($l)->pluck('id')->contains($pedro->id) && ! collect($l)->pluck('id')->contains($vecina->id)));
    }

    public function test_el_informe_de_la_linea_muestra_en_cada_lugar_solo_sus_acciones(): void
    {
        $this->programar($this->bodegas)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '06:00', 'hora_salida' => '10:00']);
        $this->programar($this->clinica)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '14:00', 'hora_salida' => '20:00']);
        $admin = User::factory()->admin()->create();
        $accion = fn (TipoAccion $tipo, ?Empresa $empresa) => AccionDesempeno::create([
            'user_id' => $this->ana->id, 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $empresa?->id, 'fecha' => today(),
            'tipo' => $tipo, 'descripcion' => 'Prueba', 'registrado_por' => $admin->id,
        ]);
        $accion(TipoAccion::Felicitacion, $this->bodegas);
        $accion(TipoAccion::LlamadoEscrito, $this->clinica);
        // Una de antes, sin lugar: va en las dos filas
        $accion(TipoAccion::Retroalimentacion, null);

        $this->actingAs($admin)->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p
            ->where('lugares.0.lugar', 'Bodegas del Valle')
            ->where('lugares.0.personas.0.acciones', ['Felicitación', 'Retroalimentación operativa'])
            ->where('lugares.1.lugar', 'Clínica Norte')
            ->where('lugares.1.personas.0.acciones', ['Llamado de atención escrito', 'Retroalimentación operativa']));
    }

    public function test_la_accion_de_toda_la_empresa_sale_en_la_fila_de_su_sede(): void
    {
        $planta = $this->sede('Planta Yumbo', [], $this->bodegas);
        $this->programar($this->bodegas, null, $planta)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '06:00', 'hora_salida' => '10:00']);
        // Una novedad de toda la empresa, cerrada con una acción: queda en la empresa, sin sede
        $this->actingAs($this->coordBodegas)->post('/lineas/aseo-general/novedades', [
            'fecha' => today()->toDateString(), 'lugar' => $this->clave($this->bodegas), 'user_id' => $this->ana->id,
            'tipo' => 'Llegada tarde', 'gravedad' => 'leve', 'descripcion' => 'Llegó 7:20.',
        ])->assertSessionHasNoErrors();
        $this->patch('/novedades/'.NovedadLinea::sole()->id, ['estado' => 'cerrada', 'seguimiento' => 'Se habló con ella.', 'accion' => TipoAccion::Retroalimentacion->value])
            ->assertSessionHasNoErrors();
        $this->assertSame([$this->bodegas->id, null], [AccionDesempeno::sole()->empresa_id, AccionDesempeno::sole()->sede_id]);
        // Y una de la otra empresa
        AccionDesempeno::create(['user_id' => $this->ana->id, 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->clinica->id, 'fecha' => today(), 'tipo' => TipoAccion::LlamadoEscrito, 'descripcion' => 'Allá', 'registrado_por' => $this->coordClinica->id]);

        // En la fila de Ana en la planta sale la de toda su empresa; la de la otra empresa, no (ni a quien ve las dos)
        $enLaPlanta = fn ($lugares) => collect($lugares)->firstWhere('lugar', 'Bodegas del Valle · Planta Yumbo')['personas'][0]['acciones'] === ['Retroalimentación operativa'];
        $this->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p->where('lugares', $enLaPlanta));
        $this->actingAs(User::factory()->admin()->create())->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p->where('lugares', $enLaPlanta));
    }

    public function test_cada_lista_muestra_el_cargo_de_la_persona_en_ese_lugar(): void
    {
        $this->ana->update(['cargo' => 'Aseadora']);
        $this->ana->asignaciones()->where('empresa_id', $this->bodegas->id)->update(['cargo' => 'Operaria de aseo']);
        $this->ana->asignaciones()->where('empresa_id', $this->clinica->id)->update(['cargo' => 'Auxiliar de limpieza']);
        $this->programar($this->bodegas)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '06:00', 'hora_salida' => '10:00']);
        $this->programar($this->clinica)->asignaciones()->create(['user_id' => $this->ana->id, 'hora_entrada' => '14:00', 'hora_salida' => '20:00']);
        $admin = User::factory()->admin()->create();

        // Programación e informe: el de cada lugar
        $this->actingAs($admin)->get('/lineas/aseo-general/programacion')->assertInertia(fn (Assert $p) => $p
            ->where('programaciones.0.lugar', 'Bodegas del Valle')
            ->where('programaciones.0.personas.0.detalle', 'Operaria de aseo · C.C. 1001')
            ->where('programaciones.1.personas.0.detalle', 'Auxiliar de limpieza · C.C. 1001'));
        $this->get('/lineas/aseo-general/informe')->assertInertia(fn (Assert $p) => $p
            ->where('lugares.0.personas.0.cargo', 'Operaria de aseo')
            ->where('lugares.1.personas.0.cargo', 'Auxiliar de limpieza'));

        // Novedades: con dos cargos, el suyo y el de cada lugar aparte; a quien ve uno solo, el de allí. Se busca a Ana
        // por su id: el nombre al azar de quien coordina puede ir antes que el suyo en la lista
        $this->get('/lineas/aseo-general/novedades')->assertInertia(fn (Assert $p) => $p
            ->where('personas', fn ($l) => collect($l)->firstWhere('id', $this->ana->id)['detalle'] === 'Aseadora · C.C. 1001'
                && collect($l)->firstWhere('id', $this->ana->id)['detalles'] == [
                    $this->clave($this->bodegas) => 'Operaria de aseo · C.C. 1001',
                    $this->clave($this->clinica) => 'Auxiliar de limpieza · C.C. 1001',
                ]));
        $this->actingAs($this->coordClinica)->get('/lineas/aseo-general/novedades')->assertInertia(fn (Assert $p) => $p
            ->where('personas', fn ($l) => collect($l)->firstWhere('id', $this->ana->id)['detalle'] === 'Auxiliar de limpieza · C.C. 1001'));

        // Seguimiento: el de la sede donde operó
        [, $sodimac, $juan] = $this->juanEnDosOperaciones();
        $juan->update(['cargo' => 'Auxiliar de ruta']);
        $juan->asignaciones()->where('sede_id', $sodimac->id)->update(['cargo' => 'Conductor']);
        $this->actingAs($admin)->get("/seguimiento?sede={$sodimac->id}")->assertInertia(fn (Assert $p) => $p
            ->where('personas.0.cargo', 'Conductor')
            ->where('personas.0.detalle', 'Conductor · C.C. 2001'));
        // En dos sedes a la vez, el suyo; y cada sede con su empresa (dos empresas pueden tener sedes del mismo nombre)
        $this->get('/seguimiento')->assertInertia(fn (Assert $p) => $p
            ->where('personas.0.cargo', 'Auxiliar de ruta')
            ->where('sedes', fn ($s) => collect($s)->firstWhere('nombre', 'Sodimac')['empresa'] === 'Logística Sur'
                && collect($s)->firstWhere('nombre', 'TuGo')['empresa'] === 'Ditransa'));
    }

    public function test_el_cargo_de_cada_lugar_no_suma_consultas_por_persona(): void
    {
        $admin = User::factory()->admin()->create();
        $hoy = $this->programar($this->bodegas);
        $contar = function () use ($admin) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($admin)->get('/lineas/aseo-general/programacion')->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $hoy->asignaciones()->create(['user_id' => $this->ana->id]);
        // La primera visita carga lo de quien mira (su rol, sus asignaciones): se cuenta desde la segunda
        $contar();
        $conUna = $contar();
        foreach (['2101', '2102', '2103'] as $cedula) {
            $otra = User::factory()->sinAcceso()->create(['cedula' => $cedula, 'cargo' => 'Aseadora', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $this->bodegas->id]);
            $otra->asignaciones()->update(['cargo' => 'Operaria']);
            $hoy->asignaciones()->create(['user_id' => $otra->id]);
        }

        $this->assertSame($conUna, $contar());
        // Y cada una con el cargo de su asignación allí
        $this->get('/lineas/aseo-general/programacion')->assertInertia(fn (Assert $p) => $p
            ->where('programaciones.0.personas', fn ($l) => collect($l)->pluck('detalle')->filter(fn ($d) => str_starts_with($d, 'Operaria · C.C. 210'))->count() === 3));
    }

    public function test_quien_en_una_linea_solo_trabaja_ve_alli_su_propio_desempeno(): void
    {
        $tugo = $this->sede('TuGo');
        $sodimac = $this->sede('Sodimac', [], $this->empresa('Logística Sur'));
        // Coordina aseo en Ditransa; en logística solo trabaja, de conductor en Logística Sur
        $marta = User::factory()->coordinador()->create(['name' => 'Marta Gil', 'cedula' => '4001', 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $tugo->empresa_id]);
        $this->asignar($marta, $sodimac->empresa, $sodimac, null, LineaServicio::logistica())->update(['gestiona' => false]);
        $juan = User::factory()->sinAcceso()->create(['name' => 'Juan Plaza', 'cedula' => '2001', 'empresa_id' => $sodimac->empresa_id, 'sede_id' => $sodimac->id]);
        $this->entrega($marta, $sodimac, 'PM1');
        $this->entrega($marta, $sodimac, 'PM2');
        $this->entrega($juan, $sodimac, 'PJ1');
        $coordSur = User::factory()->coordinador()->create(['empresa_id' => $sodimac->empresa_id]);
        foreach ([$marta, $juan] as $persona) {
            AccionDesempeno::create(['user_id' => $persona->id, 'linea_servicio_id' => LineaServicio::logistica()->id, 'empresa_id' => $sodimac->empresa_id, 'sede_id' => $sodimac->id, 'fecha' => today(), 'tipo' => TipoAccion::Felicitacion, 'descripcion' => 'Bien', 'registrado_por' => $coordSur->id]);
        }

        // Su tablero de logística es el suyo (no uno vacío): sus entregas, su jornada y sus acciones, no las de Juan
        $this->actingAs($marta)->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p
            ->where('vista', 'auxiliar')
            ->where('kpis.asignadas', 2)
            ->where('alcanceFijo', 'Logística Sur · Sodimac')
            ->where('dia.jornada.propia', true)
            ->where('dia.jornada.asignadas', 2)
            ->where('dia.porAuditar', null)
            ->where('dia.informes', null)
            ->where('acciones', fn ($a) => collect($a)->pluck('persona')->all() === ['Marta Gil']));
    }

    public function test_el_tablero_no_nombra_donde_quien_mira_solo_trabaja(): void
    {
        $tugo = $this->sede('TuGo');
        $sodimac = $this->sede('Sodimac', [], $this->empresa('Logística Sur'));
        // Coordina Ditransa y es auxiliar en Logística Sur
        $coordinador = User::factory()->coordinador()->create(['empresa_id' => $tugo->empresa_id]);
        $this->asignar($coordinador, $sodimac->empresa, $sodimac, null, LineaServicio::logistica())->update(['gestiona' => false]);

        $this->actingAs($coordinador)->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p
            ->where('vista', 'gerencial')
            ->where('alcanceFijo', 'Ditransa'));
    }

    public function test_quien_ve_todas_las_lineas_no_queda_de_auxiliar_donde_solo_trabaja(): void
    {
        $tugo = $this->sede('TuGo');
        $sodimac = $this->sede('Sodimac', [], $this->empresa('Logística Sur'));
        $rol = RolUsuario::create(['nombre' => 'Gerente de empresa', 'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true,
            'permisos' => ['tablero.ver', Permisos::TODAS_LAS_LINEAS, 'informes.ver', 'seguimiento.ver']]);
        // Gestiona el aseo de Ditransa; en logística solo trabaja, en Logística Sur · Sodimac
        $gerente = User::factory()->create(['rol_id' => $rol->id, 'linea_servicio_id' => $this->aseo->id, 'empresa_id' => $tugo->empresa_id]);
        $this->asignar($gerente, $sodimac->empresa, $sodimac, null, LineaServicio::logistica())->update(['gestiona' => false]);

        // En logística ve lo de su empresa (su rol ve todas las líneas), como en el seguimiento: no es un auxiliar
        $this->assertFalse(OperacionLinea::soloLoSuyoEn($gerente, LineaServicio::logistica()));
        $this->actingAs($gerente)->get('/lineas/logisticos')->assertInertia(fn (Assert $p) => $p
            ->where('vista', 'gerencial')
            ->where('alcanceFijo', 'Ditransa'));
        $this->get('/seguimiento')->assertInertia(fn (Assert $p) => $p->where('sedes', fn ($s) => collect($s)->pluck('nombre')->all() === ['TuGo']));
    }

    public function test_en_otra_linea_quien_solo_trabaja_alli_ve_donde_trabaja_y_sus_turnos(): void
    {
        // Coordina logística en Ditransa; en aseo solo trabaja, en la Clínica Norte
        $marta = User::factory()->coordinador()->create(['name' => 'Marta Gil', 'cedula' => '4001', 'empresa_id' => $this->empresa()->id]);
        $this->asignar($marta, $this->clinica, null, null, $this->aseo)->update(['gestiona' => false]);
        $hoy = $this->programar($this->clinica);
        $hoy->asignaciones()->create(['user_id' => $marta->id, 'hora_entrada' => '07:00']);
        $hoy->asignaciones()->create(['user_id' => $this->ana->id]);
        NovedadLinea::create(['linea_servicio_id' => $this->aseo->id, 'fecha' => today(), 'empresa_id' => $this->clinica->id, 'user_id' => $this->ana->id, 'tipo' => 'Inasistencia', 'gravedad' => 'grave', 'descripcion' => 'No avisó.', 'estado' => 'abierta']);

        // Su tablero de aseo no sale vacío ni con la guía para operar la línea: dónde trabaja y sus turnos. La
        // programación, la cobertura y las novedades de los demás, no
        $this->assertTrue(OperacionLinea::soloLoSuyoEn($marta, $this->aseo));
        $this->actingAs($marta)->get('/lineas/aseo-general')->assertInertia(fn (Assert $p) => $p
            ->where('empresas', fn ($e) => collect($e)->pluck('nombre')->all() === ['Clínica Norte'])
            ->where('primerosPasos', null)
            ->where('hoy', null)
            ->where('novedades', null)
            ->where('cobertura', [])
            ->has('misTurnos', 1)
            ->where('misTurnos.0.turno', '07:00'));
    }

    /**
     * Juan entregó ayer en Ditransa · TuGo (su primera asignación) y en Logística Sur · Sodimac.
     *
     * @return array{0: Sede, 1: Sede, 2: User}
     */
    private function juanEnDosOperaciones(): array
    {
        $tugo = Sede::where('nombre', 'TuGo')->first() ?? $this->sede('TuGo');
        $sodimac = $this->sede('Sodimac', [], $this->empresa('Logística Sur'));
        $juan = User::factory()->sinAcceso()->create(['name' => 'Juan Plaza', 'cedula' => '2001', 'empresa_id' => $tugo->empresa_id, 'sede_id' => $tugo->id]);
        $this->asignar($juan, $sodimac->empresa, $sodimac, null, LineaServicio::logistica());
        $this->entrega($juan, $tugo, 'PD1');
        $this->entrega($juan, $sodimac, 'PD2');

        return [$tugo, $sodimac, $juan];
    }

    /** Una entrega aprobada de ayer. */
    private function entrega(User $persona, Sede $sede, string $codigo): Orden
    {
        $carga = Carga::firstOrCreate(['archivo_hash' => str_repeat('c', 64)], ['archivo_nombre' => 'p.xlsx', 'archivo_path' => 'p']);

        return Orden::create([
            'carga_id' => $carga->id, 'fecha_operacion' => today()->subDay()->toDateString(), 'sede_id' => $sede->id, 'auxiliar_id' => $persona->id,
            'auxiliar_nombre' => mb_strtoupper($persona->name), 'codigo_orden' => $codigo, 'estado' => EstadoOrden::Aprobada, 'productos' => 1, 'productos_entregados' => 1, 'tiene_imagenes' => true,
        ]);
    }

    private function clave(Empresa $empresa): string
    {
        return OperacionLinea::clave($empresa->id, null, null);
    }
}
