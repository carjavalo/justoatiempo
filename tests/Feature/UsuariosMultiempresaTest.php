<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\Programacion;
use App\Models\RolUsuario;
use App\Models\User;
use App\Services\ImportadorPersonal;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Una persona, un registro, aunque trabaje en varias empresas: quien gestiona solo una de ellas no la desactiva ni la
 * elimina para todos (solo termina lo suyo), no le cambia lo que vale en todas partes y, si ya estaba registrada en otra
 * operación, la suma a la suya por su cédula en vez de registrarla otra vez. Quien se eliminó y vuelve recupera su
 * historia.
 */
class UsuariosMultiempresaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Empresa $ditransa;

    private Empresa $sur;

    private RolUsuario $talento;

    /** Gestiona el personal de Ditransa (y solo de Ditransa). */
    private User $gestora;

    private int $logistica;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-10-21 09:00:00');
        $this->admin = User::factory()->admin()->create();
        $this->ditransa = $this->empresa();
        $this->sur = $this->empresa('Logística Sur');
        $this->logistica = LineaServicio::logistica()->id;
        $this->talento = RolUsuario::create([
            'nombre' => 'Talento Ditransa',
            'permisos' => ['usuarios.ver', 'usuarios.crear', 'usuarios.editar', 'usuarios.estado', 'usuarios.eliminar', 'asignaciones.ver', 'asignaciones.crear', 'tablero.ver'],
            'alcance' => Permisos::ALCANCE_ASIGNACION,
            'activo' => true,
        ]);
        $this->gestora = User::factory()->create(['rol_id' => $this->talento->id, 'empresa_id' => $this->ditransa->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Alguien del personal (sin acceso, con su cédula) asignado a Ditransa y, si se pide, también a Logística Sur. */
    private function enDosEmpresas(string $cedula, string $nombres = 'Ana', array $datos = []): User
    {
        $persona = User::factory()->sinAcceso()->create(['nombres' => $nombres, 'primer_apellido' => 'Torres', 'cedula' => $cedula, 'cargo' => 'Auxiliar', 'empresa_id' => $this->ditransa->id, ...$datos]);
        $this->asignar($persona, $this->sur, '2025-10-21');

        return $persona;
    }

    private function asignar(User $persona, Empresa $empresa, string $desde, ?string $hasta = null): Asignacion
    {
        $asignacion = Asignacion::create([
            'user_id' => $persona->id, 'empresa_id' => $empresa->id, 'fecha_inicio' => $desde, 'fecha_fin' => $hasta,
            'duracion' => $hasta ? 'fechas' : 'indefinida',
        ]);
        $asignacion->lineas()->sync([$this->logistica]);

        return $asignacion;
    }

    /** Lo que envía el formulario de usuarios al editar a una persona sin acceso, sin cambiar nada. */
    private function datos(User $persona, array $extra = []): array
    {
        return [
            'nombres' => $persona->nombres, 'primer_apellido' => $persona->primer_apellido, 'cedula' => $persona->cedula,
            'cargo' => $persona->cargo, 'rol_id' => $persona->rol_id, 'acceso' => $persona->acceso, 'email' => $persona->email, ...$extra,
        ];
    }

    private function fila(User $quien, User $persona): ?array
    {
        $filas = null;
        $this->actingAs($quien)->get('/usuarios')->assertOk()->assertInertia(function (Assert $p) use (&$filas) {
            $filas = $p->toArray()['props']['usuarios']['data'];
        });

        return collect($filas)->firstWhere('id', $persona->id);
    }

    public function test_quien_gestiona_una_empresa_solo_retira_a_la_persona_de_la_suya(): void
    {
        $ana = $this->enDosEmpresas('1144000001');
        $enDitransa = Programacion::create(['fecha' => today()->addDay(), 'linea_servicio_id' => $this->logistica, 'empresa_id' => $this->ditransa->id, 'personas_requeridas' => 1]);
        $enSur = Programacion::create(['fecha' => today()->addDay(), 'linea_servicio_id' => $this->logistica, 'empresa_id' => $this->sur->id, 'personas_requeridas' => 1]);
        $filaDitransa = $enDitransa->asignaciones()->create(['user_id' => $ana->id]);
        $filaSur = $enSur->asignaciones()->create(['user_id' => $ana->id]);

        // La ve una sola vez, con lo que ve de ella, y sabe que trabaja también donde no gestiona (sin decir dónde)
        $fila = $this->fila($this->gestora, $ana);
        $this->assertTrue($fila['otrasOperaciones']);
        $this->assertSame(['Ditransa'], collect($fila['asignaciones'])->pluck('lugar')->all());

        $this->actingAs($this->gestora)->delete("/usuarios/{$ana->id}")
            ->assertSessionHas('success', fn (string $m) => str_starts_with($m, "{$ana->name} salió de tu operación: terminó su asignación en Ditransa")
                && str_contains($m, 'no se eliminó') && ! str_contains($m, 'Logística Sur'));
        // Su asignación termina como al terminarla en Asignaciones, con el mismo rastro
        $enDitransa = $ana->asignaciones()->where('empresa_id', $this->ditransa->id)->sole();
        $this->assertSame('2026-10-20', Bitacora::where('accion', 'terminada')->where('modelo_tipo', Asignacion::class)->where('modelo_id', $enDitransa->id)->sole()->cambios['hasta']);

        // Sigue igual en la otra empresa: activa, no eliminada, con su asignación y su programación
        $ana->refresh();
        $this->assertTrue($ana->activo);
        $this->assertNull($ana->deleted_at);
        $this->assertSame('2026-10-20', $ana->asignaciones()->where('empresa_id', $this->ditransa->id)->sole()->fecha_fin->toDateString());
        $this->assertNull($ana->asignaciones()->where('empresa_id', $this->sur->id)->sole()->fecha_fin);
        // Sale de la programación de mañana en Ditransa (sin borrarse: queda el rastro); en la otra sigue
        $this->assertSoftDeleted($filaDitransa);
        $this->assertNotSoftDeleted($filaSur);
        $this->assertTrue(Bitacora::where('accion', 'retirada_de_la_operacion')->where('modelo_id', $ana->id)->exists());

        // Ya no trabaja en Ditransa: deja de verla
        $this->assertNull($this->fila($this->gestora, $ana));
        $this->actingAs($this->gestora)->get("/usuarios/{$ana->id}/carnet")->assertNotFound();
    }

    public function test_desactivar_tambien_solo_la_retira_de_la_operacion_y_no_la_activa(): void
    {
        $beto = $this->enDosEmpresas('1144000002', 'Beto');

        $this->actingAs($this->gestora)->patch("/usuarios/{$beto->id}/estado", ['activo' => false])
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'no se desactivó'));
        $this->assertTrue($beto->fresh()->activo);
        $this->assertSame(1, $beto->asignaciones()->actuales()->count());

        // A quien quedó inactivo en otra parte no lo activa quien gestiona solo una de sus operaciones
        $carla = $this->enDosEmpresas('1144000003', 'Carla', ['activo' => false]);
        $this->actingAs($this->gestora)->patch("/usuarios/{$carla->id}/estado", ['activo' => true])
            ->assertSessionHas('error', fn (string $m) => str_contains($m, 'quien gestiona todas sus operaciones'));
        $this->assertFalse($carla->fresh()->activo);

        // Quien solo trabaja en Ditransa sí se desactiva, como siempre
        $solo = User::factory()->sinAcceso()->create(['cedula' => '1144000004', 'empresa_id' => $this->ditransa->id]);
        $this->actingAs($this->gestora)->patch("/usuarios/{$solo->id}/estado", ['activo' => false])->assertSessionHas('success');
        $this->assertFalse($solo->fresh()->activo);
    }

    public function test_en_un_lugar_compartido_solo_salen_sus_lineas(): void
    {
        // En Ditransa hace logística (que gestiona ella) y aseo (que gestiona otra persona)
        $aseo = LineaServicio::where('slug', 'aseo-general')->sole()->id;
        $this->ditransa->lineas()->syncWithoutDetaching([$aseo]);
        $luis = User::factory()->sinAcceso()->create(['cedula' => '1144000006', 'linea_servicio_id' => null]);
        $compartida = $this->asignar($luis, $this->ditransa, '2026-01-01');
        $compartida->lineas()->sync([$this->logistica, $aseo]);

        $this->assertTrue($this->fila($this->gestora, $luis)['otrasOperaciones']);
        $this->actingAs($this->gestora)->delete("/usuarios/{$luis->id}")->assertSessionHas('success');

        // La de antes termina ayer, tal como era (historia); desde hoy sigue solo con aseo, en el mismo lugar
        $this->assertSame('2026-10-20', $compartida->fresh()->fecha_fin->toDateString());
        $this->assertEqualsCanonicalizing([$this->logistica, $aseo], $compartida->lineas()->pluck('lineas_servicio.id')->all());
        $sigue = $luis->asignaciones()->actuales()->with('lineas')->sole();
        $this->assertSame([$this->ditransa->id, null, null], $sigue->lugarIds());
        $this->assertSame('2026-10-21', $sigue->fecha_inicio->toDateString());
        $this->assertSame([$aseo], $sigue->lineas->pluck('id')->all());
        $this->assertTrue($luis->fresh()->activo);
    }

    public function test_no_le_cambia_lo_que_vale_en_todas_partes(): void
    {
        $ana = $this->enDosEmpresas('1144000005', 'Ana', ['acceso' => true, 'email' => 'ana@ejemplo.co', 'password' => 'secreta-123', 'debe_cambiar_contrasena' => true, 'codigo_inicial' => '48312290']);
        $otroRol = RolUsuario::create(['nombre' => 'Auxiliar con tablero', 'permisos' => ['tablero.ver'], 'alcance' => Permisos::ALCANCE_PROPIO, 'activo' => true]);

        // Ni el código inicial: con él entraría a su cuenta
        $this->assertNull($this->fila($this->gestora, $ana)['codigoInicial']);

        $intentos = [
            'cedula' => ['cedula' => '1144999999'],
            'rol_id' => ['rol_id' => $otroRol->id],
            'acceso' => ['acceso' => false],
            'email' => ['email' => 'otra@ejemplo.co'],
            'password' => ['password' => 'Nueva-Clave-2026'],
        ];
        foreach ($intentos as $campo => $cambio) {
            $this->actingAs($this->gestora)->put("/usuarios/{$ana->id}", $this->datos($ana, $cambio))
                ->assertSessionHasErrors([$campo => "{$ana->name} también trabaja donde no gestionas: ".match ($campo) {
                    'cedula' => 'su cédula',
                    'rol_id' => 'su rol',
                    'acceso' => 'su acceso a la plataforma',
                    'email' => 'su correo',
                    'password' => 'su contraseña',
                }.' lo cambia quien gestiona todas sus operaciones.']);
        }
        $this->actingAs($this->gestora)->put("/usuarios/{$ana->id}", $this->datos($ana, ['restablecer' => true]))->assertSessionHasErrors('password');

        // Sus datos de contacto sí los corrige
        $this->actingAs($this->gestora)->put("/usuarios/{$ana->id}", $this->datos($ana, ['telefono' => '3001234567']))->assertSessionHas('success');
        $ana->refresh();
        $this->assertSame('3001234567', $ana->telefono);
        $this->assertSame('1144000005', $ana->cedula);
        $this->assertSame('48312290', $ana->codigo_inicial);
    }

    public function test_solo_ve_a_quien_trabaja_o_termino_por_ultima_vez_en_lo_suyo(): void
    {
        // Solo va a empezar en la otra empresa: es de allá
        $programada = User::factory()->sinAcceso()->create(['cedula' => '1144000011', 'linea_servicio_id' => null]);
        $this->asignar($programada, $this->sur, today()->addWeek()->toDateString());
        // Terminó en Ditransa y después en la otra: su última fue allá
        $deAlla = User::factory()->sinAcceso()->create(['cedula' => '1144000012', 'linea_servicio_id' => null]);
        $this->asignar($deAlla, $this->ditransa, '2026-01-01', '2026-06-30');
        $this->asignar($deAlla, $this->sur, '2026-07-01', '2026-10-10');
        // Al revés: su última fue en Ditransa
        $deAca = User::factory()->sinAcceso()->create(['cedula' => '1144000013', 'linea_servicio_id' => null]);
        $this->asignar($deAca, $this->sur, '2026-01-01', '2026-06-30');
        $this->asignar($deAca, $this->ditransa, '2026-07-01', '2026-10-10');
        // Va a empezar en Ditransa
        $vaAEmpezar = User::factory()->sinAcceso()->create(['cedula' => '1144000014', 'linea_servicio_id' => null]);
        $this->asignar($vaAEmpezar, $this->ditransa, today()->addWeek()->toDateString());

        $ids = null;
        $this->actingAs($this->gestora)->get('/usuarios')->assertInertia(function (Assert $p) use (&$ids) {
            $ids = collect($p->toArray()['props']['usuarios']['data'])->pluck('id');
        });
        $this->assertFalse($ids->contains($programada->id));
        $this->assertFalse($ids->contains($deAlla->id));
        $this->assertTrue($ids->contains($deAca->id));
        $this->assertTrue($ids->contains($vaAEmpezar->id));

        // La consulta y la revisión de una sola persona dicen lo mismo
        foreach ([$programada, $deAlla, $deAca, $vaAEmpezar] as $persona) {
            $this->assertSame($ids->contains($persona->id), $this->gestora->fresh()->alcanza($persona->fresh()), "No coincide para {$persona->cedula}");
        }
        $this->actingAs($this->gestora)->get("/usuarios/{$programada->id}/carnet")->assertNotFound();
    }

    public function test_un_filtro_de_otra_empresa_no_se_aplica_ni_se_nombra(): void
    {
        $this->actingAs($this->gestora)->get("/usuarios?empresa={$this->sur->id}")->assertInertia(fn (Assert $p) => $p
            ->where('filtros.empresa', '')
            ->where('contexto.empresa', null)
            ->where('usuarios.data', fn ($filas) => collect($filas)->pluck('id')->contains($this->gestora->id)));

        $this->actingAs($this->gestora)->get("/usuarios?empresa={$this->ditransa->id}")->assertInertia(fn (Assert $p) => $p
            ->where('filtros.empresa', (string) $this->ditransa->id)
            ->where('contexto.empresa', 'Ditransa'));
    }

    public function test_suma_a_su_operacion_a_quien_ya_esta_registrado_buscandolo_por_su_cedula(): void
    {
        $fabio = User::factory()->sinAcceso()->create(['nombres' => 'Fabio', 'primer_apellido' => 'Mora', 'cedula' => '1144000021', 'empresa_id' => $this->sur->id]);
        $datos = [
            'usuario_id' => $fabio->id, 'empresa_id' => $this->ditransa->id, 'sede_id' => '', 'sucursal_id' => '', 'lineas' => [$this->logistica],
            'fecha_inicio' => today()->toDateString(), 'duracion' => 'indefinida',
        ];

        // Sin buscarla antes, no la puede asignar: no la ve
        $this->actingAs($this->gestora)->post('/asignaciones', $datos)->assertSessionHasErrors('usuario_id');

        $this->actingAs($this->gestora)->post('/asignaciones/vincular', ['cedula' => '1.144.000.021'])
            ->assertRedirect(route('asignaciones.index'))
            // Su nombre, para confirmar que es ella, y su rol, para explicar su función aquí (nada de dónde trabaja)
            ->assertSessionHas('vinculo', ['id' => $fabio->id, 'nombre' => $fabio->name, 'rol' => $fabio->nombreRol(), 'alcance' => $fabio->alcance()]);
        $this->assertTrue(Bitacora::where('accion', 'busqueda_por_cedula')->where('modelo_id', $fabio->id)->where('user_id', $this->gestora->id)->exists());

        // Solo en su operación
        $this->actingAs($this->gestora)->post('/asignaciones', [...$datos, 'empresa_id' => $this->sur->id])->assertSessionHasErrors('empresa_id');
        $this->actingAs($this->gestora)->post('/asignaciones', $datos)->assertSessionHasNoErrors()->assertSessionHas('success');

        $nueva = $fabio->asignaciones()->where('empresa_id', $this->ditransa->id)->sole();
        $this->assertTrue(Bitacora::where('accion', 'creada')->where('modelo_id', $nueva->id)->get()->contains(fn ($b) => ($b->cambios['por_cedula'] ?? false) === true));
        // El formulario de antes no envía la función: quien no ve lo que hace en las demás no le da la gestión
        $this->assertFalse($nueva->gestiona);
        // Ahora es de los suyos, pero sigue en la otra empresa: lo que vale en todas partes no lo cambia
        $this->assertTrue($this->fila($this->gestora, $fabio)['otrasOperaciones']);
        $this->assertNull($fabio->asignaciones()->where('empresa_id', $this->sur->id)->sole()->fecha_fin);
    }

    public function test_sin_la_funcion_en_el_formulario_solo_gestiona_quien_trabaja_solo_en_lo_tuyo(): void
    {
        $ana = $this->enDosEmpresas('1144000071');
        $beto = User::factory()->sinAcceso()->create(['cedula' => '1144000072', 'empresa_id' => $this->ditransa->id]);
        $tugo = $this->sede('TuGo', [], $this->ditransa);
        // Lo que envía un formulario de antes de existir la función
        $datos = fn (User $persona) => [
            'usuario_id' => $persona->id, 'empresa_id' => $this->ditransa->id, 'sede_id' => $tugo->id, 'sucursal_id' => '', 'lineas' => [$this->logistica],
            'fecha_inicio' => today()->toDateString(), 'duracion' => 'indefinida',
        ];

        $this->actingAs($this->gestora)->post('/asignaciones', $datos($ana))->assertSessionHasNoErrors();
        $this->actingAs($this->gestora)->post('/asignaciones', $datos($beto))->assertSessionHasNoErrors();

        // Ana también trabaja en la otra empresa: aquí solo trabaja. Beto solo trabaja en lo suyo: gestiona según su rol
        $this->assertFalse($ana->asignaciones()->where('sede_id', $tugo->id)->sole()->gestiona);
        $this->assertTrue($beto->asignaciones()->where('sede_id', $tugo->id)->sole()->gestiona);
    }

    public function test_la_lista_dice_el_cargo_de_cada_lugar_que_ve(): void
    {
        $ana = $this->enDosEmpresas('1144000073');
        $ana->asignaciones()->where('empresa_id', $this->ditransa->id)->sole()->update(['cargo' => 'Supervisora']);
        $ana->asignaciones()->where('empresa_id', $this->sur->id)->sole()->update(['cargo' => 'Conductora']);
        $beto = $this->enDosEmpresas('1144000074', 'Beto');

        $lugares = fn (User $quien, User $persona) => collect($this->fila($quien, $persona)['asignaciones'])
            ->map(fn (array $a) => ['lugar' => $a['lugar'], 'cargo' => $a['cargo']])->all();

        // Solo los lugares que ve, con el cargo de allí si no es el suyo
        $this->assertSame([['lugar' => 'Ditransa', 'cargo' => 'Supervisora']], $lugares($this->gestora, $ana));
        $this->assertSame([['lugar' => 'Ditransa', 'cargo' => null]], $lugares($this->gestora, $beto));
        $this->assertEqualsCanonicalizing(
            [['lugar' => 'Ditransa', 'cargo' => 'Supervisora'], ['lugar' => 'Logística Sur', 'cargo' => 'Conductora']],
            $lugares($this->admin, $ana),
        );
    }

    public function test_la_busqueda_por_cedula_no_sirve_para_recorrer_cedulas(): void
    {
        $gerente = User::factory()->admin()->create(['cedula' => '1144000031']);

        $this->actingAs($this->gestora)->post('/asignaciones/vincular', ['cedula' => '1144999999'])
            ->assertSessionHasErrors(['vincular_cedula' => 'No hay nadie registrado con esta cédula. Si es una persona nueva, regístrala en Usuarios.']);
        $this->actingAs($this->gestora)->post('/asignaciones/vincular', ['cedula' => $gerente->cedula])
            ->assertSessionHasErrors(['vincular_cedula' => 'Esta persona tiene más acceso que tu rol: no puedes asignarla.'])
            ->assertSessionMissing('vinculo');
        $this->assertSame(2, Bitacora::where('accion', 'busqueda_por_cedula')->count());

        // Un tope por minuto
        foreach (range(1, 8) as $i) {
            $this->actingAs($this->gestora)->post('/asignaciones/vincular', ['cedula' => '11449999'.str_pad((string) $i, 2, '0', STR_PAD_LEFT)]);
        }
        $this->actingAs($this->gestora)->post('/asignaciones/vincular', ['cedula' => '1144000099'])
            ->assertSessionHasErrors(['vincular_cedula' => 'Hiciste muchas búsquedas seguidas: espera un minuto y vuelve a intentarlo.']);

        // Sin permiso para crear asignaciones, ni la búsqueda
        $soloVe = User::factory()->create(['rol_id' => RolUsuario::create(['nombre' => 'Consulta', 'permisos' => ['asignaciones.ver'], 'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true])->id, 'empresa_id' => $this->ditransa->id]);
        $this->actingAs($soloVe)->post('/asignaciones/vincular', ['cedula' => '1144000031'])->assertForbidden();
    }

    public function test_al_registrar_una_cedula_de_otra_operacion_ofrece_asignarla(): void
    {
        User::factory()->sinAcceso()->create(['cedula' => '1144000041', 'empresa_id' => $this->sur->id]);
        $nueva = ['nombres' => 'Gloria', 'primer_apellido' => 'Paz', 'cedula' => '1144000041', 'cargo' => 'Auxiliar', 'rol_id' => $this->rolBase(Rol::Auxiliar), 'acceso' => false];

        $this->actingAs($this->gestora)->post('/usuarios', $nueva)->assertSessionHasErrors([
            'cedula' => 'Esta persona ya está registrada: trabaja en otra operación. Si es ella, asígnala a la tuya en vez de registrarla otra vez.',
            'cedula_registrada' => 'vincular',
        ]);
        // Quien la ve (el administrador) recibe el aviso de siempre
        $this->actingAs($this->admin)->post('/usuarios', $nueva)->assertSessionHasErrors(['cedula' => 'Ya hay un usuario con esta cédula.']);
        $this->assertSame(1, User::where('cedula', '1144000041')->count());
    }

    public function test_quien_se_elimino_y_vuelve_recupera_su_historia(): void
    {
        $hugo = User::factory()->sinAcceso()->create(['nombres' => 'Hugo', 'primer_apellido' => 'Lara', 'cedula' => '1144000051', 'cargo' => 'Auxiliar', 'empresa_id' => $this->ditransa->id]);
        $antes = $hugo->asignaciones()->sole();
        $this->actingAs($this->admin)->delete("/usuarios/{$hugo->id}")->assertSessionHas('success');
        $this->assertSoftDeleted($hugo);

        // Con otro apellido, la cédula probablemente está mal escrita: no se une a su historia
        $this->actingAs($this->admin)->post('/usuarios', [
            'nombres' => 'Iván', 'primer_apellido' => 'Mejía', 'cedula' => '1144000051', 'cargo' => 'Conductor',
            'rol_id' => $this->rolBase(Rol::Auxiliar), 'acceso' => false,
        ])->assertSessionHasErrors(['cedula' => 'Esta cédula fue de otra persona, con otro apellido, que se eliminó: revisa la cédula.']);

        $this->actingAs($this->admin)->post('/usuarios', [
            'nombres' => 'Hugo Andrés', 'primer_apellido' => 'Lara', 'cedula' => '1144000051', 'cargo' => 'Conductor',
            'rol_id' => $this->rolBase(Rol::Auxiliar), 'acceso' => false,
        ])->assertRedirect(route('asignaciones.index', ['usuario' => $hugo->id, 'nueva' => 1]))
            ->assertSessionHas('success', fn (string $m) => str_contains($m, 'se recuperó con su historial'));

        // La misma persona, no otra
        $this->assertSame(1, User::withTrashed()->where('cedula', '1144000051')->count());
        $hugo->refresh();
        $this->assertNull($hugo->deleted_at);
        $this->assertTrue($hugo->activo);
        $this->assertSame('Hugo Andrés Lara', $hugo->name);
        $this->assertSame('Conductor', $hugo->cargo);
        // Su asignación de antes sigue terminada, en su historial
        $this->assertNotNull($antes->fresh()->fecha_fin);
        $this->assertTrue(Bitacora::where('accion', 'reincorporada')->where('modelo_id', $hugo->id)->exists());
    }

    public function test_la_importacion_reincorpora_suma_por_cedula_y_respeta_sede_y_linea(): void
    {
        $importador = app(ImportadorPersonal::class);
        $rol = RolUsuario::findOrFail($this->rolBase(Rol::Auxiliar));
        $fila = fn (string $cedula, string $apellido, array $extra = []) => ['fila' => 2, 'datos' => [
            'cedula' => $cedula, 'nombres' => 'Iris', 'primer_apellido' => $apellido, 'operacion' => 'Ditransa', 'telefono' => '3009998877', ...$extra,
        ]];

        // Se había eliminado: vuelve la misma persona, asignada a Ditransa
        $iris = User::factory()->sinAcceso()->create(['nombres' => 'Iris', 'primer_apellido' => 'Ríos', 'cedula' => '1144000061', 'linea_servicio_id' => null]);
        $iris->delete();
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila('1144000061', 'Ríos')]], $this->admin);
        $this->assertSame('nueva', $analisis['filas'][0]['accion']);
        $this->assertSame($iris->id, $analisis['filas'][0]['reincorporar']);
        $resultado = $importador->importar($analisis, $rol, $this->admin, false);
        $this->assertSame(1, $resultado['reincorporadas']);
        $this->assertSame(1, User::withTrashed()->where('cedula', '1144000061')->count());
        $this->assertNull($iris->fresh()->deleted_at);
        // Vuelve sin otras asignaciones vigentes: gestiona según su rol, como una persona nueva
        $this->assertTrue($iris->asignaciones()->where('empresa_id', $this->ditransa->id)->sole()->gestiona);

        // Trabaja en otra operación: quien gestiona Ditransa solo le agrega su asignación, sin ver su nombre ni tocar sus datos
        $juan = User::factory()->sinAcceso()->create(['nombres' => 'Juan', 'primer_apellido' => 'Gil', 'cedula' => '1144000062', 'empresa_id' => $this->sur->id]);
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila('1144000062', 'GIL')]], $this->gestora);
        $this->assertSame('completa', $analisis['filas'][0]['accion']);
        $this->assertSame('Persona ya registrada', $analisis['filas'][0]['nombre']);
        $this->assertTrue($analisis['filas'][0]['vincular']);
        $this->assertSame([], $analisis['filas'][0]['completa']);
        // Allí solo trabaja (no sabe qué hace en la otra operación) y la revisión lo dice
        $this->assertFalse($analisis['filas'][0]['gestiona']);
        $this->assertTrue(collect($analisis['filas'][0]['avisos'])->contains(fn (string $a) => str_contains($a, 'queda en «Solo trabaja aquí»')));
        $importador->importar($analisis, $rol, $this->gestora, false);
        $this->assertFalse($juan->asignaciones()->where('empresa_id', $this->ditransa->id)->sole()->gestiona);
        $this->assertNull($juan->fresh()->telefono);

        // Con otro apellido, la cédula probablemente está mal escrita: no se asigna
        User::factory()->sinAcceso()->create(['nombres' => 'Karen', 'primer_apellido' => 'Gil', 'cedula' => '1144000065', 'empresa_id' => $this->sur->id]);
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila('1144000065', 'Pérez')]], $this->gestora);
        $this->assertSame('error', $analisis['filas'][0]['accion']);
        $this->assertSame(['Esta cédula ya está registrada con otro nombre: revisa la cédula.'], $analisis['filas'][0]['errores']);
        $this->assertSame('Persona ya registrada', $analisis['filas'][0]['nombre']);
        $this->assertNull($analisis['filas'][0]['usuarioId']);

        // La sede y la línea del archivo: queda ahí, solo con esa línea
        $tugo = $this->sede('TuGo', [], $this->ditransa);
        $aseo = LineaServicio::where('slug', 'aseo-general')->sole();
        $this->ditransa->lineas()->syncWithoutDetaching([$aseo->id]);
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila('1144000063', 'Soto', ['sede' => 'tugo', 'linea' => 'ASEO GENERAL'])]], $this->admin);
        $this->assertSame('Ditransa · TuGo', $analisis['filas'][0]['lugar']);
        $importador->importar($analisis, $rol, $this->admin, false);
        $nueva = User::where('cedula', '1144000063')->sole()->asignaciones()->with('lineas')->sole();
        $this->assertSame([$this->ditransa->id, $tugo->id, null], $nueva->lugarIds());
        $this->assertSame([$aseo->id], $nueva->lineas->pluck('id')->all());

        // Una sede que no existe: queda en toda la empresa, con un aviso
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila('1144000064', 'Vega', ['sede' => 'Bogotá'])]], $this->admin);
        $this->assertSame('Ditransa', $analisis['filas'][0]['lugar']);
        $this->assertContains('La sede «Bogotá» no está en Ditransa: queda en toda la empresa.', $analisis['filas'][0]['avisos']);
    }

    public function test_la_importacion_no_pisa_lo_que_el_archivo_no_trae_ni_adivina_la_linea(): void
    {
        $importador = app(ImportadorPersonal::class);
        $rol = RolUsuario::findOrFail($this->rolBase(Rol::Auxiliar));
        $fila = fn (int $n, string $cedula, string $nombres, array $extra = []) => ['fila' => $n, 'datos' => [
            'cedula' => $cedula, 'nombres' => $nombres, 'primer_apellido' => 'Cruz', 'operacion' => 'Ditransa', ...$extra,
        ]];

        // Vuelve sin cargo ni ARL en el archivo: conserva los suyos. Una persona nueva toma los de siempre
        $lina = User::factory()->sinAcceso()->create(['nombres' => 'Lina', 'primer_apellido' => 'Cruz', 'cedula' => '1144000081', 'cargo' => 'Conductor', 'arl_entidad' => 'Colmena', 'linea_servicio_id' => null]);
        $lina->delete();
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [$fila(2, '1144000081', 'Lina'), $fila(3, '1144000082', 'Mario')]], $this->admin);
        $importador->importar($analisis, $rol, $this->admin, false);
        $lina->refresh();
        $this->assertNull($lina->deleted_at);
        $this->assertSame(['Conductor', 'Colmena'], [$lina->cargo, $lina->arl_entidad]);
        $mario = User::where('cedula', '1144000082')->sole();
        $this->assertSame([$rol->nombre, User::ARL_EMPRESA], [$mario->cargo, $mario->arl_entidad]);

        // Una línea que no existe o que la empresa no recibe: sin asignación (no se adivina qué hace), con el aviso
        $analisis = $importador->analizar(['columnas' => [], 'filas' => [
            $fila(2, '1144000083', 'Nora', ['linea' => 'Jardinería']),
            $fila(3, '1144000084', 'Olga', ['linea' => 'Aseo general']),
        ]], $this->admin);
        [$nora, $olga] = $analisis['filas'];
        $this->assertSame([null, []], [$nora['lugar'], $nora['lineas']]);
        $this->assertContains('No hay una línea de servicio «Jardinería»: queda sin asignación. Revisa la línea en el archivo o asígnala después en Asignaciones.', $nora['avisos']);
        $this->assertSame([null, []], [$olga['lugar'], $olga['lineas']]);
        $this->assertContains('Ditransa no recibe «Aseo general»: queda sin asignación. Si la recibe, agrégasela en Empresas o asígnala después en Asignaciones.', $olga['avisos']);
        $resultado = $importador->importar($analisis, $rol, $this->admin, false);
        $this->assertSame([0, 2], [$resultado['asignadas'], $resultado['sinAsignar']]);
        $this->assertSame(0, Asignacion::whereIn('user_id', User::whereIn('cedula', ['1144000083', '1144000084'])->pluck('id'))->count());
    }

    public function test_el_formulario_de_asignaciones_arranca_con_la_funcion_de_cada_persona(): void
    {
        $ana = $this->enDosEmpresas('1144000075');
        $beto = User::factory()->sinAcceso()->create(['cedula' => '1144000076', 'empresa_id' => $this->ditransa->id]);

        // Lo mismo que el servidor pone si el formulario no la envía: Ana también trabaja donde ella no gestiona
        $this->actingAs($this->gestora)->get('/asignaciones')->assertInertia(fn (Assert $p) => $p
            ->where('opciones.personas', fn ($personas) => collect($personas)->firstWhere('id', $ana->id)['gestiona'] === false
                && collect($personas)->firstWhere('id', $beto->id)['gestiona'] === true));
        // Quien lo ve todo gestiona en todas partes: para él, las dos arrancan gestionando
        $this->actingAs($this->admin)->get('/asignaciones')->assertInertia(fn (Assert $p) => $p
            ->where('opciones.personas', fn ($personas) => collect($personas)->whereIn('id', [$ana->id, $beto->id])->every(fn ($o) => $o['gestiona'] === true)));
    }

    public function test_los_filtros_de_la_lista_solo_miran_lo_que_ve(): void
    {
        // Ella gestiona solo logística en Ditransa. Dora hace logística en TuGo y aseo en Falabella (de otra persona)
        $aseo = LineaServicio::where('slug', 'aseo-general')->sole();
        $this->ditransa->lineas()->syncWithoutDetaching([$aseo->id]);
        $tugo = $this->sede('TuGo', [], $this->ditransa);
        $falabella = $this->sede('Falabella', [], $this->ditransa);
        $dora = User::factory()->sinAcceso()->create(['cedula' => '1144000077', 'empresa_id' => $this->ditransa->id, 'sede_id' => $tugo->id, 'linea_servicio_id' => $this->logistica]);
        Asignacion::create(['user_id' => $dora->id, 'empresa_id' => $this->ditransa->id, 'sede_id' => $falabella->id, 'fecha_inicio' => '2026-01-01', 'duracion' => 'indefinida'])
            ->lineas()->sync([$aseo->id]);
        $ids = function (string $url) {
            $filas = null;
            $this->actingAs($this->gestora)->get($url)->assertInertia(function (Assert $p) use (&$filas) {
                $filas = $p->toArray()['props']['usuarios']['data'];
            });

            return collect($filas)->pluck('id');
        };

        // Una sede suya, pero donde Dora solo hace lo de otra persona: no aparece (diría qué más hace)
        $this->assertTrue($ids('/usuarios')->contains($dora->id));
        $this->assertFalse($ids("/usuarios?sede={$falabella->id}")->contains($dora->id));
        $this->assertTrue($ids("/usuarios?sede={$tugo->id}")->contains($dora->id));

        // Una línea que no gestiona no se filtra ni se nombra, y no está entre las que ofrece
        $this->actingAs($this->gestora)->get("/usuarios?linea={$aseo->id}")->assertInertia(fn (Assert $p) => $p
            ->where('filtros.linea', '')
            ->where('contexto.linea', null)
            ->where('lineas', fn ($lineas) => collect($lineas)->pluck('id')->all() === [$this->logistica]));

        // La administración filtra por cualquiera
        $this->actingAs($this->admin)->get("/usuarios?linea={$aseo->id}")->assertInertia(fn (Assert $p) => $p
            ->where('filtros.linea', (string) $aseo->id)
            ->where('usuarios.data', fn ($filas) => collect($filas)->pluck('id')->all() === [$dora->id]));
    }

    public function test_la_importacion_dice_por_que_no_suma_a_quien_trabaja_en_otra_operacion(): void
    {
        User::factory()->sinAcceso()->create(['nombres' => 'Pía', 'primer_apellido' => 'Rey', 'cedula' => '1144000078', 'empresa_id' => $this->sur->id]);

        // Se podría sumar a su operación, pero la línea del archivo no existe: el error dice eso, no que no la puede editar
        $fila = $this->importadorAnaliza(['cedula' => '1144000078', 'nombres' => 'Pía', 'primer_apellido' => 'Rey', 'operacion' => 'Ditransa', 'linea' => 'Jardinería']);
        $this->assertSame('error', $fila['accion']);
        $this->assertSame(['Ya está registrada en otra operación, pero no hay una línea o un lugar tuyo donde asignarla: revisa la LÍNEA o la sede del archivo.'], $fila['errores']);
        $this->assertContains('No hay una línea de servicio «Jardinería»: queda sin asignación. Revisa la línea en el archivo o asígnala después en Asignaciones.', $fila['avisos']);
        $this->assertSame(['Persona ya registrada', null], [$fila['nombre'], $fila['usuarioId']]);

        // Quien no se puede sumar (tiene más acceso) sigue con el aviso de siempre
        User::factory()->admin()->create(['nombres' => 'Gerente', 'primer_apellido' => 'General', 'cedula' => '1144000079']);
        $fila = $this->importadorAnaliza(['cedula' => '1144000079', 'nombres' => 'Gerente', 'primer_apellido' => 'General', 'operacion' => 'Ditransa']);
        $this->assertSame(['Esta cédula ya está registrada en una persona que no puedes editar.'], $fila['errores']);

        // Quien importa sin poder crear asignaciones no suma a nadie de otra operación: no hay nada que revisar en el archivo
        $sinAsignar = User::factory()->create([
            'rol_id' => RolUsuario::create(['nombre' => 'Registra personal', 'permisos' => ['usuarios.ver', 'usuarios.crear', 'usuarios.editar'], 'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true])->id,
            'empresa_id' => $this->ditransa->id,
        ]);
        $fila = app(ImportadorPersonal::class)->analizar(['columnas' => [], 'filas' => [['fila' => 2, 'datos' => [
            'cedula' => '1144000078', 'nombres' => 'Pía', 'primer_apellido' => 'Rey', 'operacion' => 'Ditransa', 'linea' => 'Logística',
        ]]]], $sinAsignar)['filas'][0];
        $this->assertSame(['Esta cédula ya está registrada en una persona que no puedes editar.'], $fila['errores']);
    }

    /** Lo que la revisión de la importación dice de una sola fila, con lo que ve quien gestiona Ditransa. */
    private function importadorAnaliza(array $datos): array
    {
        return app(ImportadorPersonal::class)->analizar(['columnas' => [], 'filas' => [['fila' => 2, 'datos' => $datos]]], $this->gestora)['filas'][0];
    }

    public function test_el_cargo_en_un_lugar_puede_ser_el_de_una_linea(): void
    {
        $aseo = LineaServicio::where('slug', 'aseo-general')->sole();
        $ana = User::factory()->sinAcceso()->create(['cedula' => '1144000080', 'cargo' => 'Auxiliar', 'linea_servicio_id' => null]);
        $this->asignar($ana, $this->ditransa, '2026-01-01')->update(['cargo' => 'Supervisora']);
        Asignacion::create(['user_id' => $ana->id, 'empresa_id' => $this->ditransa->id, 'cargo' => 'Operaria', 'fecha_inicio' => '2026-01-01', 'duracion' => 'indefinida'])
            ->lineas()->sync([$aseo->id]);

        // En el mismo lugar, el de la asignación de esa línea
        $this->assertSame('Supervisora', $ana->cargoEn($this->ditransa->id, linea: LineaServicio::logistica()));
        $this->assertSame('Operaria', $ana->cargoEn($this->ditransa->id, linea: $aseo));
        // Donde no tiene una de esa línea, el suyo
        $this->assertSame('Auxiliar', $ana->cargoEn($this->sur->id, linea: $aseo));
    }
}
