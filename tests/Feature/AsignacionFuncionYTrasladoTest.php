<?php

namespace Tests\Feature;

use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\User;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Una misma persona en varias empresas y sedes, sin duplicarla ni perder su historia: en cada lugar tiene su cargo y
 * su función (gestiona según su rol o solo trabaja allí); cambiar de lugar es un traslado (la asignación termina la
 * víspera y empieza otra), y quien gestiona solo una línea no toca las líneas que gestiona otra persona.
 */
class AsignacionFuncionYTrasladoTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private LineaServicio $logistica;

    private LineaServicio $aseo;

    private Empresa $ditransa;

    private Sede $tugo;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->admin = User::factory()->admin()->create();
        $this->logistica = LineaServicio::logistica();
        $this->aseo = LineaServicio::where('slug', 'aseo-general')->sole();
        $this->ditransa = $this->empresa();
        $this->ditransa->lineas()->syncWithoutDetaching([$this->aseo->id]);
        $this->tugo = $this->sede('TuGo');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Una persona del personal, sin asignaciones (su rol solo ve lo suyo). */
    private function persona(array $datos = []): User
    {
        return User::factory()->create(['linea_servicio_id' => null, 'rol_id' => $this->rolConTablero()->id, ...$datos]);
    }

    /** Un rol que gestiona según sus asignaciones (como el coordinador), con lo que hace falta para asignar. */
    private function rolCoordinador(): RolUsuario
    {
        return RolUsuario::firstOrCreate(['nombre' => 'Coordinador de prueba'], [
            'permisos' => ['asignaciones.ver', 'asignaciones.crear', 'asignaciones.editar', 'asignaciones.terminar', 'asignaciones.eliminar', 'tablero.ver', 'entregas.ver'],
            'alcance' => Permisos::ALCANCE_ASIGNACION,
            'activo' => true,
        ]);
    }

    /** Una asignación ya creada (sin pasar por el formulario). */
    private function asignar(User $persona, array $datos, array $lineas): Asignacion
    {
        $asignacion = Asignacion::create(['user_id' => $persona->id, 'fecha_inicio' => '2026-10-01', 'duracion' => 'indefinida', ...$datos]);
        $asignacion->lineas()->sync($lineas);

        return $asignacion;
    }

    /** Lo que envía el formulario al editar o trasladar, a partir de la asignación tal como está. */
    private function formulario(Asignacion $a, array $extra = []): array
    {
        return [
            'empresa_id' => $a->empresa_id ?? '', 'sede_id' => $a->sede_id ?? '', 'sucursal_id' => $a->sucursal_id ?? '',
            'cargo' => $a->cargo ?? '', 'gestiona' => $a->gestionaAqui(), 'lineas' => $a->lineas()->pluck('lineas_servicio.id')->all(),
            'fecha_inicio' => $a->fecha_inicio->toDateString(), 'duracion' => $a->duracion, 'duracion_cantidad' => $a->duracion_cantidad ?? '',
            'fecha_fin' => $a->duracion === 'fechas' ? $a->fecha_fin?->toDateString() : '', 'motivo' => '', ...$extra,
        ];
    }

    public function test_cada_lugar_tiene_su_cargo_y_su_funcion(): void
    {
        $otra = $this->empresa('Bodegas del Valle');
        $ana = $this->persona(['cargo' => 'Coordinadora']);

        $base = ['usuario_id' => $ana->id, 'sede_id' => '', 'sucursal_id' => '', 'lineas' => [$this->logistica->id], 'fecha_inicio' => '2026-10-21', 'duracion' => 'indefinida'];
        $this->actingAs($this->admin)->post('/asignaciones', [...$base, 'empresa_id' => $this->ditransa->id, 'cargo' => '  ', 'gestiona' => true])->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post('/asignaciones', [...$base, 'empresa_id' => $otra->id, 'cargo' => 'Auxiliar  de bodega', 'gestiona' => false])->assertSessionHasNoErrors();

        [$enDitransa, $enOtra] = $ana->asignaciones()->orderBy('id')->get()->all();
        // Vacío: el cargo de la persona. Los espacios de más no quedan
        $this->assertSame([null, true], [$enDitransa->cargo, $enDitransa->gestiona]);
        $this->assertSame(['Auxiliar de bodega', false], [$enOtra->cargo, $enOtra->gestiona]);
        $this->assertSame('Coordinadora', $enDitransa->cargoEfectivo());
        $this->assertSame('Auxiliar de bodega', $ana->fresh()->cargoEn($otra->id, $this->tugo->id));
        $this->assertSame('Coordinadora', $ana->fresh()->cargoEn($this->ditransa->id));

        // La lista muestra la función de cada lugar y el carnet lleva los dos cargos, sin repetir a la persona
        $this->actingAs($this->admin)->get("/asignaciones?usuario={$ana->id}")->assertInertia(fn (Assert $p) => $p
            ->has('personas.data', 1)
            ->where('personas.data.0.asignaciones.0.cargo', null)
            ->where('personas.data.0.asignaciones.0.gestiona', true)
            ->where('personas.data.0.asignaciones.1.cargo', 'Auxiliar de bodega')
            ->where('personas.data.0.asignaciones.1.gestiona', false));
        $this->actingAs($this->admin)->get("/usuarios/{$ana->id}/carnet")->assertInertia(fn (Assert $p) => $p
            ->where('persona.cargo', 'Coordinadora · Auxiliar de bodega')
            ->where('persona.tieneCargo', true)
            ->where('persona.asignaciones.1.empresa', 'Bodegas del Valle'));
        $this->assertTrue(Bitacora::where('accion', 'creada')->where('modelo_tipo', Asignacion::class)->where('modelo_id', $enOtra->id)->exists());
    }

    public function test_donde_solo_trabaja_no_gestiona(): void
    {
        $otra = $this->empresa('Bodegas del Valle');
        $ana = User::factory()->create(['rol_id' => $this->rolCoordinador()->id, 'linea_servicio_id' => null]);
        $this->asignar($ana, ['empresa_id' => $this->ditransa->id], [$this->logistica->id]);
        $this->asignar($ana, ['empresa_id' => $otra->id, 'gestiona' => false, 'cargo' => 'Auxiliar'], [$this->logistica->id]);
        $pedro = $this->persona();
        $this->asignar($pedro, ['empresa_id' => $this->ditransa->id], [$this->logistica->id]);
        $luis = $this->persona();
        $this->asignar($luis, ['empresa_id' => $otra->id], [$this->logistica->id]);

        // Gestiona Ditransa, donde coordina; en la otra empresa solo trabaja
        $ana = $ana->fresh();
        $this->assertSame([$this->ditransa->id], $ana->alcanceEn($this->logistica)->empresas());
        $this->assertFalse($ana->alcanceEn($this->logistica)->incluye($otra->id));

        // No ve al personal de la otra empresa ni asigna allí
        $this->actingAs($ana)->get('/asignaciones')->assertInertia(fn (Assert $p) => $p
            ->where('personas.data', fn ($personas) => collect($personas)->pluck('id')->contains($pedro->id) && ! collect($personas)->pluck('id')->contains($luis->id)));
        $nuevo = $this->persona();
        $this->actingAs($ana)->post('/asignaciones', [
            'usuario_id' => $nuevo->id, 'empresa_id' => $otra->id, 'lineas' => [$this->logistica->id], 'fecha_inicio' => '2026-10-21', 'duracion' => 'indefinida',
        ])->assertSessionHasErrors('empresa_id');
        // En su empresa, sí, y puede dar la función de gestionar (no da más de lo que ella tiene allí)
        $this->actingAs($ana)->post('/asignaciones', [
            'usuario_id' => $nuevo->id, 'empresa_id' => $this->ditransa->id, 'lineas' => [$this->logistica->id], 'fecha_inicio' => '2026-10-21', 'duracion' => 'indefinida', 'gestiona' => true,
        ])->assertSessionHasNoErrors();
        $this->assertTrue($nuevo->asignaciones()->sole()->gestiona);

        // Quien solo ve lo suyo sigue viendo su desempeño en todas sus empresas, aunque allí solo trabaje
        $auxiliar = $this->persona();
        $this->asignar($auxiliar, ['empresa_id' => $otra->id, 'gestiona' => false], [$this->logistica->id]);
        $this->assertTrue($auxiliar->fresh()->alcanceEn($this->logistica)->incluye($otra->id));
    }

    public function test_el_carnet_no_revela_las_otras_empresas_a_quien_no_las_ve(): void
    {
        $otra = $this->empresa('Bodegas del Valle');
        $rol = $this->rolCoordinador();
        $rol->update(['permisos' => [...$rol->permisos, 'usuarios.ver']]);
        $coordinador = User::factory()->create(['rol_id' => $rol->id, 'empresa_id' => $this->ditransa->id, 'linea_servicio_id' => $this->logistica->id]);
        $ana = $this->persona();
        $this->asignar($ana, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id], [$this->logistica->id]);
        $this->asignar($ana, ['empresa_id' => $otra->id], [$this->aseo->id]);

        // Su carnet es el mismo (sus dos líneas), pero el lugar de la otra empresa no llega a la página
        $this->actingAs($coordinador)->get("/usuarios/{$ana->id}/carnet")->assertInertia(fn (Assert $p) => $p
            ->where('persona.asignaciones.0.empresa', 'Ditransa')
            ->where('persona.asignaciones.0.sede', 'TuGo')
            ->where('persona.asignaciones.1', ['empresa' => null, 'sede' => null, 'sucursal' => null, 'lineas' => [$this->aseo->nombre], 'hasta' => null]));
        $this->actingAs($ana)->get('/mi-carnet')->assertInertia(fn (Assert $p) => $p->where('persona.asignaciones.1.empresa', 'Bodegas del Valle'));
    }

    public function test_trasladar_conserva_la_historia(): void
    {
        $falabella = $this->sede('Falabella');
        $ana = $this->persona();
        $vieja = $this->asignar($ana, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'duracion' => 'fechas', 'fecha_fin' => '2026-12-31'], [$this->logistica->id]);

        // Editar el lugar de una asignación que ya empezó no se puede: reescribiría su historia
        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", $this->formulario($vieja, ['sede_id' => $falabella->id]))
            ->assertSessionHasErrors('sede_id');
        $this->assertSame($this->tugo->id, $vieja->fresh()->sede_id);

        // El traslado empieza después de que empezó la de ahora
        $traslado = $this->formulario($vieja, ['trasladar' => true, 'sede_id' => $falabella->id, 'traslado_desde' => '2026-10-01']);
        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", $traslado)->assertSessionHasErrors('traslado_desde');
        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", [...$traslado, 'sede_id' => $this->tugo->id, 'traslado_desde' => '2026-10-21'])
            ->assertSessionHasErrors('empresa_id');

        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", [...$traslado, 'traslado_desde' => '2026-10-21', 'cargo' => 'Auxiliar de piso'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        // La de TuGo queda como fue, hasta la víspera; la de Falabella sigue desde hoy con el fin que tenía
        $vieja = $vieja->fresh();
        $this->assertSame(['2026-10-01', '2026-10-20', $this->tugo->id, 'terminada'], [$vieja->fecha_inicio->toDateString(), $vieja->fecha_fin->toDateString(), $vieja->sede_id, $vieja->estado()]);
        $nueva = $ana->asignaciones()->whereKeyNot($vieja->id)->sole();
        $this->assertSame([$falabella->id, '2026-10-21', '2026-12-31', 'fechas', 'Auxiliar de piso'], [$nueva->sede_id, $nueva->fecha_inicio->toDateString(), $nueva->fecha_fin->toDateString(), $nueva->duracion, $nueva->cargo]);
        $this->assertSame([$this->logistica->id], $nueva->lineas()->pluck('lineas_servicio.id')->all());
        $this->assertSame(1, $ana->fresh()->vigentes()->count());
        $rastro = Bitacora::where('accion', 'trasladada')->where('modelo_id', $vieja->id)->sole();
        $this->assertSame(['Ditransa · TuGo', 'Ditransa · Falabella', $nueva->id], [$rastro->cambios['de'], $rastro->cambios['a'], $rastro->cambios['nueva']]);
    }

    public function test_quien_traslada_debe_poder_asignar_en_el_lugar_nuevo(): void
    {
        $otra = $this->empresa('Bodegas del Valle');
        $coordinador = User::factory()->create(['rol_id' => $this->rolCoordinador()->id, 'empresa_id' => $this->ditransa->id, 'linea_servicio_id' => $this->logistica->id]);
        $ana = $this->persona();
        $vieja = $this->asignar($ana, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id], [$this->logistica->id]);

        $this->actingAs($coordinador)->put("/asignaciones/{$vieja->id}", $this->formulario($vieja, ['trasladar' => true, 'empresa_id' => $otra->id, 'sede_id' => '', 'traslado_desde' => '2026-10-21']))
            ->assertSessionHasErrors('empresa_id');

        // Todo o nada: la de ahora sigue igual, sin quedar "sin asignación"
        $this->assertNull($vieja->fresh()->fecha_fin);
        $this->assertSame(1, $ana->asignaciones()->count());
    }

    public function test_corregir_el_inicio_pide_el_motivo_y_queda_en_la_bitacora(): void
    {
        $ana = $this->persona();
        $a = $this->asignar($ana, ['empresa_id' => $this->ditransa->id], [$this->logistica->id]);

        $this->actingAs($this->admin)->put("/asignaciones/{$a->id}", $this->formulario($a, ['fecha_inicio' => '2026-10-05']))
            ->assertSessionHasErrors('motivo');
        $this->assertSame('2026-10-01', $a->fresh()->fecha_inicio->toDateString());

        $this->actingAs($this->admin)->put("/asignaciones/{$a->id}", $this->formulario($a, ['fecha_inicio' => '2026-10-05', 'motivo' => 'Quedó mal escrita']))
            ->assertSessionHasNoErrors();
        $this->assertSame('2026-10-05', $a->fresh()->fecha_inicio->toDateString());
        $rastro = Bitacora::where('accion', 'editada')->where('modelo_id', $a->id)->sole();
        $this->assertSame(['antes' => '2026-10-01', 'despues' => '2026-10-05'], $rastro->cambios['desde']);
        $this->assertSame('Quedó mal escrita', $rastro->cambios['motivo']);
    }

    public function test_las_lineas_que_gestiona_otra_persona_siguen_como_estaban(): void
    {
        $coordinador = User::factory()->create(['rol_id' => $this->rolCoordinador()->id, 'empresa_id' => $this->ditransa->id, 'linea_servicio_id' => $this->logistica->id]);
        $ana = $this->persona();
        $a = $this->asignar($ana, ['empresa_id' => $this->ditransa->id], [$this->logistica->id, $this->aseo->id]);

        // La ve, con aseo marcada como ajena
        $this->actingAs($coordinador)->get("/asignaciones?usuario={$ana->id}")->assertInertia(fn (Assert $p) => $p
            ->where('personas.data.0.id', $ana->id)
            ->where('personas.data.0.asignaciones.0.ajenas', [$this->aseo->id]));

        // Al editar solo cambia sus líneas: aseo sigue, y lo que la asignación comparte no lo cambia
        $this->actingAs($coordinador)->put("/asignaciones/{$a->id}", $this->formulario($a, ['lineas' => [$this->logistica->id]]))->assertSessionHasNoErrors();
        $this->assertEqualsCanonicalizing([$this->logistica->id, $this->aseo->id], $a->lineas()->pluck('lineas_servicio.id')->all());
        $this->actingAs($coordinador)->put("/asignaciones/{$a->id}", $this->formulario($a, ['lineas' => [$this->logistica->id], 'cargo' => 'Jefe']))->assertSessionHasErrors('cargo');
        $this->actingAs($coordinador)->put("/asignaciones/{$a->id}", $this->formulario($a, ['lineas' => [$this->logistica->id], 'gestiona' => false]))->assertSessionHasErrors('gestiona');
        $this->actingAs($coordinador)->put("/asignaciones/{$a->id}", $this->formulario($a, ['lineas' => [$this->aseo->id]]))->assertSessionHasErrors('lineas');

        // No la elimina (tiene líneas que no son suyas)
        $this->actingAs($coordinador)->delete("/asignaciones/{$a->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($a);

        // Al terminarla solo salen sus líneas: la de antes queda en la historia y aseo sigue desde hoy
        $this->actingAs($coordinador)->patch("/asignaciones/{$a->id}/terminar")->assertSessionHas('success');
        $a = $a->fresh();
        $this->assertSame('2026-10-20', $a->fecha_fin->toDateString());
        $this->assertEqualsCanonicalizing([$this->logistica->id, $this->aseo->id], $a->lineas()->pluck('lineas_servicio.id')->all());
        $sigue = $ana->asignaciones()->whereKeyNot($a->id)->sole();
        $this->assertSame([$this->ditransa->id, '2026-10-21', null], [$sigue->empresa_id, $sigue->fecha_inicio->toDateString(), $sigue->fecha_fin]);
        $this->assertSame([$this->aseo->id], $ana->fresh()->lineasIds());
    }

    public function test_una_asignacion_que_ya_corrio_se_termina_no_se_elimina(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');
        $ana = $this->persona();
        $this->actingAs($this->admin)->post('/asignaciones', [
            'usuario_id' => $ana->id, 'empresa_id' => $this->ditransa->id, 'lineas' => [$this->logistica->id], 'fecha_inicio' => '2026-10-01', 'duracion' => 'indefinida',
        ])->assertSessionHasNoErrors();
        $a = $ana->asignaciones()->sole();

        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->actingAs($this->admin)->get("/asignaciones?usuario={$ana->id}")
            ->assertInertia(fn (Assert $p) => $p->where('personas.data.0.asignaciones.0.eliminable', false)->where('personas.data.0.asignaciones.0.empezada', true));
        $this->actingAs($this->admin)->delete("/asignaciones/{$a->id}")->assertSessionHas('error');
        $this->assertNotSoftDeleted($a);

        // Una que aún no empieza sí (es lo mismo que quitarla)
        $programada = $this->asignar($ana, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'fecha_inicio' => '2026-11-01'], [$this->aseo->id]);
        $this->actingAs($this->admin)->delete("/asignaciones/{$programada->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($programada);
    }

    public function test_trasladar_desde_un_dia_que_ya_paso_pide_el_motivo(): void
    {
        $falabella = $this->sede('Falabella');
        $ana = $this->persona();
        $vieja = $this->asignar($ana, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id], [$this->logistica->id]);
        $traslado = $this->formulario($vieja, ['trasladar' => true, 'sede_id' => $falabella->id, 'traslado_desde' => '2026-10-02']);

        // Los días entre esa fecha y hoy pasan a otro lugar: eso cambia lo que ya pasó, como corregir su inicio
        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", $traslado)
            ->assertSessionHasErrors(['motivo' => 'Cuenta por qué cambias lo que ya pasó: queda en el historial de la asignación.']);
        $this->assertNull($vieja->fresh()->fecha_fin);
        $this->assertSame(1, $ana->asignaciones()->count());

        $this->actingAs($this->admin)->put("/asignaciones/{$vieja->id}", [...$traslado, 'motivo' => 'El traslado no se registró a tiempo'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('2026-10-01', $vieja->fresh()->fecha_fin->toDateString());
        $rastro = Bitacora::where('accion', 'trasladada')->where('modelo_id', $vieja->id)->sole();
        $this->assertSame(['2026-10-02', 'El traslado no se registró a tiempo'], [$rastro->cambios['desde'], $rastro->cambios['motivo']]);
    }

    public function test_el_aviso_de_otra_asignacion_no_nombra_un_lugar_que_no_ves(): void
    {
        // Gestiona solo TuGo; Ana trabaja en toda Ditransa (eso no lo ve) y la encontró por su cédula
        $coordinadora = User::factory()->create(['rol_id' => $this->rolCoordinador()->id, 'linea_servicio_id' => null]);
        $this->asignar($coordinadora, ['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id], [$this->logistica->id]);
        $ana = $this->persona();
        $deDitransa = $this->asignar($ana, ['empresa_id' => $this->ditransa->id], [$this->logistica->id]);
        $this->assertFalse($coordinadora->fresh()->veAsignacion($deDitransa));

        $this->actingAs($coordinadora)->withSession(['asignaciones.vinculables' => [$ana->id]])->post('/asignaciones', [
            'usuario_id' => $ana->id, 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'lineas' => [$this->logistica->id],
            'fecha_inicio' => '2026-10-21', 'duracion' => 'indefinida',
        ])->assertSessionHasNoErrors()->assertSessionHas('success', fn (string $mensaje) => str_contains($mensaje, "Ojo: otra asignación suya ya cubre este lugar para «{$this->logistica->nombre}»")
            && ! str_contains($mensaje, 'en Ditransa ya cubre'));
    }

    public function test_avisa_cuando_otra_asignacion_ya_cubre_el_lugar(): void
    {
        $ana = $this->persona();
        $base = ['usuario_id' => $ana->id, 'empresa_id' => $this->ditransa->id, 'lineas' => [$this->logistica->id], 'fecha_inicio' => '2026-10-21', 'duracion' => 'indefinida'];
        $this->actingAs($this->admin)->post('/asignaciones', $base)->assertSessionHasNoErrors();

        // Dentro de toda la empresa: se guarda, con el aviso
        $this->actingAs($this->admin)->post('/asignaciones', [...$base, 'sede_id' => $this->tugo->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn (string $mensaje) => str_contains($mensaje, 'Ojo: su asignación en Ditransa ya cubre este lugar'));
        // El mismo lugar otra vez: no
        $this->actingAs($this->admin)->post('/asignaciones', [...$base, 'sede_id' => $this->tugo->id])->assertSessionHasErrors('lineas');
        $this->assertSame(2, $ana->asignaciones()->count());
    }
}
