<?php

namespace Tests\Feature;

use App\Enums\Rol;
use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\Empresa;
use App\Models\InformeDiario;
use App\Models\LineaServicio;
use App\Models\Orden;
use App\Models\RolUsuario;
use App\Models\SolicitudContacto;
use App\Models\User;
use App\Models\Vehiculo;
use App\Notifications\RestablecerContrasena;
use App\Services\Drivin\GeneradorPreliquidacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

/**
 * Una sola lista de personal: auxiliares, conductores y operarios son usuarios con su carnet; entrar a la plataforma
 * es opcional. Drivin los reconoce por la cédula y el Excel del personal se importa en Usuarios.
 */
class PersonalTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->admin = User::factory()->admin()->create();
    }

    /** Lo que envía el formulario de usuarios. */
    private function datos(array $extra = []): array
    {
        return [
            'nombres' => 'Cristian Alejandro', 'primer_apellido' => 'Aponza', 'segundo_apellido' => 'Mina',
            'cedula' => '1061428366', 'cargo' => 'Auxiliar logístico', 'rol_id' => $this->rolBase(Rol::Auxiliar),
            'acceso' => false, 'email' => '', 'password' => '', ...$extra,
        ];
    }

    public function test_se_registra_personal_sin_acceso_a_la_plataforma(): void
    {
        $this->actingAs($this->admin)->post('/usuarios', $this->datos([
            'telefono' => '317 766 6236', 'ciudad' => 'Cali', 'fecha_nacimiento' => '2004-04-15', 'fecha_ingreso' => '2026-03-10',
        ]))->assertSessionHasNoErrors();

        $cristian = User::where('cedula', '1061428366')->sole();
        $this->assertFalse($cristian->acceso);
        $this->assertNull($cristian->email);
        $this->assertNull($cristian->password);
        $this->assertSame(['317 766 6236', 'Cali', '2004-04-15', '2026-03-10'], [$cristian->telefono, $cristian->ciudad, $cristian->fecha_nacimiento->toDateString(), $cristian->fecha_ingreso->toDateString()]);
        $this->assertNotNull($cristian->carnet_codigo);

        // Con acceso y cédula, sin correo ni contraseña: entra con su cédula y un código inicial (no su cédula)
        $this->actingAs($this->admin)->post('/usuarios', $this->datos(['cedula' => '222333', 'acceso' => true]))->assertSessionHasNoErrors();
        $nuevo = User::where('cedula', '222333')->sole();
        $this->assertTrue($nuevo->acceso && $nuevo->debe_cambiar_contrasena && Hash::check($nuevo->codigo_inicial, $nuevo->password));
        $this->assertFalse(Hash::check('222333', $nuevo->password));
    }

    public function test_la_cedula_es_obligatoria_al_crear_y_no_bloquea_a_quien_se_registro_sin_ella(): void
    {
        // Al crearla, tenga o no acceso: con ella no se registra dos veces a la misma persona. Con acceso no se pide
        // además el correo (entra con su cédula) ni la contraseña (recibe un código inicial)
        foreach ([false, true] as $acceso) {
            $this->actingAs($this->admin)->post('/usuarios', $this->datos(['cedula' => '', 'acceso' => $acceso, 'email' => $acceso ? 'sin-cedula@example.com' : '']))
                ->assertSessionHasErrors(['cedula' => 'Escribe su cédula: con ella no se registra dos veces a la misma persona.'])
                ->assertSessionDoesntHaveErrors(['email', 'password']);
        }
        $this->assertDatabaseMissing('users', ['email' => 'sin-cedula@example.com']);

        // Quien se registró antes sin cédula (entra con su correo) se sigue editando sin ella
        $marta = User::factory()->create(['nombres' => 'Marta', 'primer_apellido' => 'Lozano', 'email' => 'marta@example.com', 'cedula' => null, 'rol_id' => $this->rolBase(Rol::Auxiliar)]);
        $edicion = fn (array $cambios) => $this->datos(['nombres' => 'Marta', 'primer_apellido' => 'Lozano', 'cedula' => '', 'acceso' => true, 'email' => 'marta@example.com', ...$cambios]);
        $this->actingAs($this->admin)->put("/usuarios/{$marta->id}", $edicion(['telefono' => '3001112233']))->assertSessionHasNoErrors();
        $this->assertSame(['3001112233', null], [$marta->fresh()->telefono, $marta->fresh()->cedula]);
        // Pero sin cédula entra con su correo: no se le quita
        $this->actingAs($this->admin)->put("/usuarios/{$marta->id}", $edicion(['email' => '']))
            ->assertSessionHasErrors(['email' => 'Escribe el correo o la cédula: con uno de los dos entra a la plataforma.']);
        // Y sin acceso, la cédula es la que la identifica
        $this->actingAs($this->admin)->put("/usuarios/{$marta->id}", $edicion(['acceso' => false]))
            ->assertSessionHasErrors(['cedula' => 'Escribe la cédula: sin acceso a la plataforma, es la que identifica a la persona.']);
        $this->assertTrue($marta->fresh()->acceso);
    }

    public function test_sin_acceso_no_ingresa_ni_recibe_una_contrasena(): void
    {
        Notification::fake();
        $sinAcceso = User::factory()->create(['email' => 'cristian@example.com', 'acceso' => false]);

        $this->post('/login', ['email' => 'cristian@example.com', 'password' => 'password'])
            ->assertSessionHasErrors(['ingreso' => 'Tu usuario no tiene acceso a la plataforma. Si lo necesitas, habla con el administrador.']);
        $this->assertGuest();

        $this->post('/forgot-password', ['email' => 'cristian@example.com']);
        Notification::assertNotSentTo($sinAcceso, RestablecerContrasena::class);
    }

    public function test_quitar_el_acceso_cierra_su_sesion_y_borra_su_contrasena(): void
    {
        $persona = User::factory()->create(['cedula' => '1144203579', 'nombres' => 'Juan Fernando', 'primer_apellido' => 'Plaza']);

        $this->actingAs($this->admin)->put("/usuarios/{$persona->id}", $this->datos([
            'nombres' => 'Juan Fernando', 'primer_apellido' => 'Plaza', 'segundo_apellido' => '', 'cedula' => '1144203579', 'email' => $persona->email,
        ]))->assertSessionHasNoErrors();

        $persona->refresh();
        $this->assertFalse($persona->acceso);
        $this->assertNull($persona->password);

        // Con la sesión abierta, su siguiente clic lo saca
        $this->actingAs($persona)->get('/panel')->assertRedirect('/login')
            ->assertSessionHas('status', 'Tu usuario ya no tiene acceso a la plataforma. Si crees que es un error, habla con el administrador.');

        // Al devolvérselo sin escribir una contraseña, recibe un código inicial nuevo
        $this->actingAs($this->admin)->put("/usuarios/{$persona->id}", $this->datos([
            'nombres' => 'Juan Fernando', 'primer_apellido' => 'Plaza', 'cedula' => '1144203579', 'email' => $persona->email, 'acceso' => true,
        ]))->assertSessionHasNoErrors();
        $persona->refresh();
        $this->assertTrue($persona->acceso && $persona->debe_cambiar_contrasena && Hash::check($persona->codigo_inicial, $persona->password));
    }

    public function test_nadie_se_quita_su_propio_acceso(): void
    {
        $this->actingAs($this->admin)->put("/usuarios/{$this->admin->id}", $this->datos([
            'nombres' => 'Natalia', 'primer_apellido' => 'Restrepo', 'cedula' => '5555555', 'email' => $this->admin->email,
            'rol_id' => $this->admin->rol_id,
        ]))->assertSessionHasErrors(['acceso' => 'No puedes quitarte tu propio acceso: pídeselo a otra persona.']);

        $this->assertTrue($this->admin->fresh()->acceso);
    }

    public function test_drivin_reconoce_al_auxiliar_por_su_cedula_y_sus_entregas_quedan_a_su_nombre_al_registrarlo(): void
    {
        $tugo = $this->sede('TuGo', ['codigo' => 'TUGO']);
        $tugo->sucursales()->create(['nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        $juan = User::factory()->sinAcceso()->create(['cedula' => '1144203579', 'nombres' => 'Juan Fernando', 'primer_apellido' => 'Plaza']);
        $coordinador = User::factory()->coordinador()->create();

        // Como la exportación real: "Entregado por" lleva la cédula; el esquema es la sucursal; una fila por producto
        $encabezados = ['Nombre Plan', 'Fecha Plan', 'Código del Vehículo', 'Descripción del Vehículo', 'Código de Orden', 'Nombre Cliente',
            'Unidades', 'Descripción Ítem', 'Unidades Ítem', 'Unidades Entregadas Ítem', 'Estado de la Órden', 'Motivo', 'Asistente conductor',
            'Tiene imágenes', 'Entregado por', 'Nombre del Esquema'];
        $fila = fn (string $np, string $estado, array $extra = []) => [
            'Nombre Plan' => 'CALI SUR CROSS 2-10-2026', 'Fecha Plan' => '2026-10-02', 'Código del Vehículo' => 'WOL163',
            'Descripción del Vehículo' => 'Turbo Furgón NHR', 'Código de Orden' => $np, 'Nombre Cliente' => 'TUGÓ', 'Unidades' => 0.7,
            'Descripción Ítem' => 'SOFA', 'Unidades Ítem' => 1, 'Unidades Entregadas Ítem' => $estado === 'Aprobada' ? 1 : 0,
            'Estado de la Órden' => $estado, 'Asistente conductor' => 'JUAN FERNANDO PLAZA BENAVIDES', 'Tiene imágenes' => 'Si',
            'Entregado por' => '[Mobile] 1144203579@justoatiempo.com', 'Nombre del Esquema' => 'CALI SUR', ...$extra,
        ];
        $ruta = sys_get_temp_dir().'/'.uniqid('drivin_').'.xlsx';
        app(GeneradorPreliquidacion::class)->escribir($ruta, [
            $fila('PDVT1', 'Aprobada'),
            $fila('PDVT1', 'Aprobada', ['Descripción Ítem' => 'MESA', 'Unidades Ítem' => 2, 'Unidades Entregadas Ítem' => 2]),
            $fila('PDVT2', 'Aprobada', ['Tiene imágenes' => 'No']),
            // Otro auxiliar que aún no está en Usuarios
            $fila('PDVT3', 'Rechazada', ['Motivo' => 'Cliente reprograma', 'Asistente conductor' => 'CRISTIAN APONZA MINA', 'Entregado por' => '[Mobile] 1061428366@justoatiempo.com']),
        ], $encabezados);

        $this->actingAs($coordinador)->post('/cargas', ['archivo' => new UploadedFile($ruta, 'Preliquidacion.xlsx', null, null, true)])->assertRedirect();
        $carga = Carga::latest('id')->firstOrFail();
        // Quien aún no está en Usuarios queda por fuera, salvo que se marque
        $this->patch("/cargas/{$carga->id}", ['incluir' => ['1061428366']])->assertRedirect();
        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();

        $pdvt1 = Orden::firstWhere('codigo_orden', 'PDVT1');
        $this->assertSame($juan->id, $pdvt1->auxiliar_id);
        $this->assertSame([2, 2, 3, true], [$pdvt1->productos, $pdvt1->productos_entregados, $pdvt1->unidades, $pdvt1->tiene_imagenes]);
        $this->assertFalse(Orden::firstWhere('codigo_orden', 'PDVT2')->tiene_imagenes);
        $this->assertNotNull($pdvt1->sucursal_id, 'El esquema "CALI SUR" es la sucursal');
        // El vehículo nuevo queda en Flota con la descripción de Drivin
        $this->assertSame('Turbo Furgón NHR', Vehiculo::firstWhere('placa', 'WOL163')?->descripcion);

        // Cristian aún no estaba: su entrega queda con su cédula y pasa a su nombre al registrarlo
        $pdvt3 = Orden::firstWhere('codigo_orden', 'PDVT3');
        $this->assertNull($pdvt3->auxiliar_id);
        $this->assertSame('1061428366', $pdvt3->auxiliar_cedula);

        $this->actingAs($this->admin)->post('/usuarios', $this->datos())->assertSessionHasNoErrors();
        $cristian = User::where('cedula', '1061428366')->sole();
        $this->assertSame($cristian->id, $pdvt3->fresh()->auxiliar_id);
        $this->assertTrue(InformeDiario::firstOrFail()->lineas()->where('auxiliar_id', $cristian->id)->exists());
    }

    private function excelPersonal(array $filas): UploadedFile
    {
        $libro = new Spreadsheet;
        $hoja = $libro->getActiveSheet();
        // Como "AUXILIARES ACTIVOS.xlsx": fila 1 vacía, encabezados en la fila 2 desde la columna B
        $hoja->fromArray([null, 'CEDULA', 'PRIMER NOMBRE', 'SEGUNDO NOMBRE', 'PRIMER APELLIDO', 'SEGUNDO APELLIDO', 'CARGO', 'OPERACIÓN ', 'CIUDAD ', 'TELEFONO', 'CORREO', 'FECHA NACIMIENTO', 'FECHA DE INGRESO'], null, 'A2');
        $hoja->fromArray($filas, null, 'A3', true);
        $ruta = sys_get_temp_dir().'/'.uniqid('personal_').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        return new UploadedFile($ruta, 'AUXILIARES ACTIVOS.xlsx', null, null, true);
    }

    public function test_los_cambios_de_rol_cargo_acceso_y_estado_quedan_en_la_bitacora(): void
    {
        $this->actingAs($this->admin)->post('/usuarios', $this->datos())->assertSessionHasNoErrors();
        $cristian = User::where('cedula', '1061428366')->sole();
        $rastros = fn () => Bitacora::where('accion', 'editada')->where('modelo_tipo', User::class)->where('modelo_id', $cristian->id)->orderBy('id')->get();

        // Sin cambios en lo que decide qué puede hacer: nada
        $this->actingAs($this->admin)->put("/usuarios/{$cristian->id}", $this->datos(['telefono' => '3001112233']))->assertSessionHasNoErrors();
        $this->assertCount(0, $rastros());

        $this->actingAs($this->admin)->put("/usuarios/{$cristian->id}", $this->datos([
            'cargo' => 'Conductor', 'rol_id' => $this->rolConTablero()->id, 'acceso' => true, 'email' => 'cristian@example.com', 'password' => 'Clave-segura-1',
        ]))->assertSessionHasNoErrors();
        $rastro = $rastros()->sole();
        $this->assertSame(['antes' => 'Auxiliar logístico', 'despues' => 'Conductor'], $rastro->cambios['cargo']);
        $this->assertSame(['antes' => RolUsuario::findOrFail($this->rolBase(Rol::Auxiliar))->nombre, 'despues' => 'Auxiliar con tablero'], $rastro->cambios['rol']);
        $this->assertSame(['antes' => false, 'despues' => true], $rastro->cambios['acceso']);
        $this->assertArrayNotHasKey('activo', $rastro->cambios);
        // Nada sensible
        $this->assertStringNotContainsString('Clave-segura-1', json_encode($rastro->cambios));
        $this->assertEmpty(array_intersect(['password', 'codigo_inicial'], array_keys($rastro->cambios)));

        $this->actingAs($this->admin)->patch("/usuarios/{$cristian->id}/estado", ['activo' => false])->assertSessionHas('success');
        $this->assertSame(['antes' => true, 'despues' => false], $rastros()->last()->cambios['activo']);
    }

    public function test_si_otra_persona_toma_la_cedula_al_mismo_tiempo_se_avisa_sin_fallar(): void
    {
        // Otro registro con la misma cédula entra justo después de la revisión: el índice único rechaza este
        $colada = false;
        User::creating(function (User $nueva) use (&$colada) {
            if (! $colada && $nueva->cedula === '1061428366') {
                $colada = true;
                User::factory()->sinAcceso()->create(['cedula' => '1061428366', 'linea_servicio_id' => null]);
            }
        });

        $this->actingAs($this->admin)->post('/usuarios', $this->datos())->assertSessionHasErrors(['cedula' => 'Ya hay un usuario con esta cédula.']);
        $this->assertTrue($colada);
        $this->assertSame(1, User::where('cedula', '1061428366')->count());
    }

    public function test_al_importar_quien_vuelve_no_cuenta_como_persona_nueva_y_no_reescribe_su_historia(): void
    {
        $ditransa = $this->empresa('Ditransa');
        $logistica = LineaServicio::logistica()->id;
        // Trabajó en Ditransa hasta hace dos meses y se eliminó
        $rosa = User::factory()->sinAcceso()->create(['cedula' => '1144203581', 'nombres' => 'Rosa', 'primer_apellido' => 'Plaza', 'linea_servicio_id' => null]);
        $antes = Asignacion::create([
            'user_id' => $rosa->id, 'empresa_id' => $ditransa->id, 'fecha_inicio' => today()->subYears(2), 'fecha_fin' => today()->subMonths(2), 'duracion' => 'fechas',
        ]);
        $antes->lineas()->sync([$logistica]);
        $rosa->delete();
        // El archivo trae su primer ingreso, de antes de esa asignación
        $archivo = $this->excelPersonal([
            [1, 1144203581, 'ROSA', '', 'PLAZA', '', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', null, null, null, today()->subYears(3)->toDateString()],
            [2, 1144203582, 'SARA', '', 'PLAZA', '', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', null, null, null, today()->subMonth()->toDateString()],
        ]);
        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => $archivo])->assertRedirect('/usuarios/importar');
        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);

        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar)])
            ->assertSessionHas('success', fn (string $m) => str_starts_with($m, 'Personal importado: 1 persona nueva y 1 volvió con su historial.')
                && str_contains($m, 'Quienes se registraron o volvieron entran con su cédula y el código inicial'));
        $this->assertNull($rosa->fresh()->deleted_at);

        // Quien vuelve queda asignada desde hoy: desde su primer ingreso se cruzaría con lo que ya terminó
        $nueva = $rosa->asignaciones()->whereKeyNot($antes->id)->sole();
        $this->assertSame(today()->toDateString(), $nueva->fecha_inicio->toDateString());
        $this->assertSame(today()->subMonths(2)->toDateString(), $antes->fresh()->fecha_fin->toDateString());
        $this->assertCount(0, Asignacion::cruces($rosa->id, $nueva->lugarIds(), [$logistica], $nueva->fecha_inicio, null, [$nueva->id]));
        // La persona nueva, desde su ingreso
        $this->assertSame(today()->subMonth()->toDateString(), User::where('cedula', '1144203582')->sole()->asignaciones()->sole()->fecha_inicio->toDateString());
    }

    public function test_si_solo_vuelven_personas_el_aviso_no_las_llama_nuevas(): void
    {
        $this->empresa('Ditransa');
        $rosa = User::factory()->sinAcceso()->create(['cedula' => '1144203583', 'nombres' => 'Rosa', 'primer_apellido' => 'Plaza', 'linea_servicio_id' => null]);
        $rosa->delete();
        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => $this->excelPersonal([
            [1, 1144203583, 'ROSA', '', 'PLAZA', '', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', null, null, null, null],
        ])]);
        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);

        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar), 'acceso' => false])
            ->assertSessionHas('success', fn (string $m) => str_ends_with($m, 'Quienes volvieron tienen su carnet y no entran a la plataforma.') && ! str_contains($m, 'personas nuevas'));
    }

    public function test_importa_el_excel_del_personal(): void
    {
        $ditransa = Empresa::create(['nombre' => 'Ditransa']);
        $ditransa->lineas()->attach(LineaServicio::logistica());
        // Ya estaba registrada (sin teléfono): solo se le completa lo que falta
        $juan = User::factory()->sinAcceso()->create(['cedula' => '1144203579', 'nombres' => 'Juan', 'primer_apellido' => 'Plaza', 'telefono' => null, 'cargo' => 'Auxiliar', 'linea_servicio_id' => null]);

        $archivo = $this->excelPersonal([
            [1, 1144203579, 'JUAN ', 'FERNANDO', 'PLAZA', 'BENAVIDES', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', 3022501982, 'plaza@gmail.com', '1997-09-23', '2026-01-15'],
            [2, 1061428366, 'CRISTIAN', 'ALEJANDRO', 'APONZA', 'MINA', 'AUXILIAR LOGISTICO', 'DITRANZA', 'CALI', 3177666236, 'NO TIENE', '2004-04-15', '2026-03-10'],
            [3, 1111750549, 'WISTHON ', '-', 'MONDRAGON', 'MOSQUERA', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', 3216330781, 'wiston@gmail.com', '2026-05-15', '2026-02-24'],
            [4, null, 'SIN', '', 'CEDULA', '', 'AUXILIAR LOGISTICO', 'DITRANSA', 'CALI', null, null, null, null],
        ]);

        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => $archivo])->assertRedirect('/usuarios/importar');
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p->component('usuarios/importar')
            ->where('revision.resumen.nueva', 2)
            ->where('revision.resumen.completa', 1)
            ->where('revision.resumen.error', 1)
            // "DITRANSA" es Ditransa y "DITRANZA", mal escrito en el Excel, también (un nombre casi igual)
            ->where('revision.operaciones.0.empresaId', $ditransa->id)
            ->where('revision.operaciones.1.valor', 'DITRANZA')
            ->where('revision.operaciones.1.empresaId', $ditransa->id)
            ->where('revision.filas.2.avisos.0', 'La fecha de nacimiento no es válida (menos de 14 años): se omite.'));
        $this->assertFalse(User::where('cedula', '1061428366')->exists(), 'La revisión no registra a nadie');

        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);
        // La lista abre en quienes tienen un código inicial por entregar
        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar)])->assertRedirect('/usuarios?acceso=codigo');

        // Entran con su cédula y un código inicial (cada uno el suyo; ninguno es su cédula)
        $cristian = User::where('cedula', '1061428366')->sole();
        $this->assertSame(['Cristian Alejandro', 'Aponza', 'Mina', 'Auxiliar logístico', true, true, null], [$cristian->nombres, $cristian->primer_apellido, $cristian->segundo_apellido, $cristian->cargo, $cristian->acceso, $cristian->debe_cambiar_contrasena, $cristian->email]);
        $this->assertTrue(Hash::check($cristian->codigo_inicial, $cristian->password));
        $this->assertFalse(Hash::check('1061428366', $cristian->password));
        // Asignada a Ditransa, con sus líneas, desde su ingreso
        $asignacion = $cristian->asignaciones()->with('lineas')->sole();
        $this->assertSame([$ditransa->id, '2026-03-10', [LineaServicio::logistica()->id]], [$asignacion->empresa_id, $asignacion->fecha_inicio->toDateString(), $asignacion->lineas->pluck('id')->all()]);
        $this->assertNull(User::where('cedula', '1111750549')->value('fecha_nacimiento'));

        // A Juan solo se le completa lo que faltaba (su segundo apellido, su teléfono, su correo): sus nombres y su cargo se conservan
        $juan->refresh();
        $this->assertSame(['Juan Plaza Benavides', 'Auxiliar', '3022501982', 'plaza@gmail.com', 'Benavides'], [$juan->name, $juan->cargo, $juan->telefono, $juan->email, $juan->segundo_apellido]);
        $this->assertFalse($juan->acceso);
    }

    public function test_quien_ya_existe_y_trabaja_en_otra_empresa_no_se_duplica_y_queda_tambien_alli(): void
    {
        $primera = $this->empresa('Primera');
        $segunda = $this->empresa('Segunda');
        $persona = User::factory()->sinAcceso()->create(['cedula' => '1144203579', 'nombres' => 'Juan', 'primer_apellido' => 'Plaza', 'linea_servicio_id' => null, 'empresa_id' => $primera->id]);
        $total = User::count();

        $archivo = fn () => $this->excelPersonal([[1, 1144203579, 'JUAN', '', 'PLAZA', '', 'AUXILIAR LOGISTICO', 'SEGUNDA', 'CALI', null, null, null, null]]);
        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => $archivo()])->assertRedirect('/usuarios/importar');
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p->where('revision.filas.0.accion', 'completa')->where('revision.filas.0.asignar', true));

        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);
        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar)])->assertRedirect('/usuarios');

        $this->assertSame($total, User::count());
        $this->assertEqualsCanonicalizing([$primera->id, $segunda->id], $persona->asignaciones()->pluck('empresa_id')->all());
        $this->assertTrue($persona->asignaciones()->where('empresa_id', $segunda->id)->sole()->lineas()->exists());

        // Importar lo mismo otra vez no le agrega otra asignación
        $this->post('/usuarios/importar', ['archivo' => $archivo()]);
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p->where('revision.filas.0.accion', 'igual')->where('revision.filas.0.asignar', false));
    }

    public function test_importar_pide_permiso_para_crear_y_no_da_roles_de_mas(): void
    {
        $coordinador = User::factory()->coordinador()->create();
        $this->actingAs($coordinador)->get('/usuarios/importar')->assertForbidden();

        $rol = RolUsuario::create(['nombre' => 'Talento humano', 'permisos' => ['usuarios.ver', 'usuarios.crear'], 'alcance' => 'todo', 'activo' => true]);
        $talento = User::factory()->create(['rol_id' => $rol->id]);
        $this->actingAs($talento)->post('/usuarios/importar', ['archivo' => $this->excelPersonal([
            [1, 1061428366, 'CRISTIAN', '', 'APONZA', '', 'AUXILIAR', '', 'CALI', null, null, null, null],
        ])]);
        $this->post('/usuarios/importar/confirmar', ['token' => pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME), 'rol_id' => RolUsuario::administrador()->id])
            ->assertSessionHasErrors(['rol_id' => 'Este rol tiene permisos que el tuyo no tiene: no puedes darlo.']);
        $this->assertFalse(User::where('cedula', '1061428366')->exists());
    }

    public function test_la_importacion_omite_correos_repetidos_o_tomados_y_entiende_otras_columnas(): void
    {
        // Un usuario con acceso y sin cédula ya tiene este correo (en mayúsculas en el archivo)
        User::factory()->create(['email' => 'supervisor@example.com', 'cedula' => null]);

        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([
            ['NÚMERO DE CÉDULA', 'NOMBRE COMPLETO', 'CARGO', 'TELÉFONO CELULAR', 'CORREO', 'FECHA DE NACIMIENTO'],
            ['1.061.428.366', 'CRISTIAN ALEJANDRO APONZA MINA', 'AUXILIAR', '317 766 6236 / 300 111 2233', 'SUPERVISOR@example.com', '5/03/1990'],
            ['1144203579', 'JUAN PLAZA', 'AUXILIAR', 'sin dato', 'compartido@example.com', '31/02/1990'],
            ['1111750549', 'WISTHON MONDRAGON', 'AUXILIAR', null, 'compartido@example.com', null],
        ], null, 'A1', true);
        $ruta = sys_get_temp_dir().'/'.uniqid('personal_').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => new UploadedFile($ruta, 'personal.xlsx', null, null, true)]);
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p
            ->where('revision.resumen.nueva', 3)
            // Nombre completo en una columna: las dos últimas palabras son los apellidos
            ->where('revision.filas.0.nombres', 'Cristian Alejandro')
            ->where('revision.filas.0.primer_apellido', 'Aponza')
            ->where('revision.filas.0.segundo_apellido', 'Mina')
            ->where('revision.filas.0.telefono', '3177666236')
            ->where('revision.filas.0.fecha_nacimiento', '1990-03-05')
            ->where('revision.filas.0.email', null)
            ->where('revision.filas.0.avisos.0', 'El correo supervisor@example.com ya es de otra persona: se omite.')
            ->where('revision.filas.1.avisos.0', 'No se entiende la fecha de nacimiento «31/02/1990»: se omite.')
            // El mismo correo en dos filas: la segunda no lo toma
            ->where('revision.filas.2.email', null));

        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);
        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar)])->assertSessionHasNoErrors();
        $this->assertSame(3, User::whereIn('cedula', ['1061428366', '1144203579', '1111750549'])->count());
    }

    public function test_la_importacion_trae_el_rh_la_eps_y_la_arl_del_carnet(): void
    {
        // Ya estaba registrado sin RH ni EPS: se le completan
        $juan = User::factory()->sinAcceso()->create(['cedula' => '1144203579', 'nombres' => 'Juan', 'primer_apellido' => 'Plaza', 'rh' => null, 'eps' => null, 'linea_servicio_id' => null]);

        $libro = new Spreadsheet;
        $libro->getActiveSheet()->fromArray([
            ['CÉDULA', 'NOMBRES', 'APELLIDOS', 'GRUPO SANGUÍNEO Y RH', 'EPS', 'ARL'],
            ['1061428366', 'CRISTIAN', 'APONZA MINA', 'o positivo', ' NUEVA  EPS ', null],
            ['1111750549', 'WISTHON', 'MONDRAGON', '0-', 'Sanitas', 'Colmena'],
            ['1144203579', 'JUAN', 'PLAZA', 'AB RH+', 'Coosalud', null],
            ['1000000001', 'ANA', 'RÍOS', 'X+', null, null],
        ], null, 'A1', true);
        $ruta = sys_get_temp_dir().'/'.uniqid('personal_').'.xlsx';
        (new Xlsx($libro))->save($ruta);

        $this->actingAs($this->admin)->post('/usuarios/importar', ['archivo' => new UploadedFile($ruta, 'personal.xlsx', null, null, true)]);
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p
            // Como sea que venga escrito: "o positivo", "0-" (cero por O) o "AB RH+"
            ->where('revision.filas.0.rh', 'O+')
            ->where('revision.filas.0.eps', 'NUEVA EPS')
            ->where('revision.filas.1.rh', 'O-')
            ->where('revision.filas.1.arl_entidad', 'Colmena')
            ->where('revision.filas.2.accion', 'completa')
            ->where('revision.filas.2.completa', ['rh', 'eps'])
            ->where('revision.filas.3.rh', null)
            ->where('revision.filas.3.avisos.0', 'El RH «X+» no se reconoce: se omite.'));

        $token = pathinfo(Storage::files('importaciones')[0], PATHINFO_FILENAME);
        $this->post('/usuarios/importar/confirmar', ['token' => $token, 'rol_id' => $this->rolBase(Rol::Auxiliar)])->assertSessionHasNoErrors();

        // Sin ARL en el archivo queda la de la empresa; con otra, la suya
        $persona = fn (string $cedula) => User::where('cedula', $cedula)->sole()->only(['rh', 'eps', 'arl_entidad']);
        $this->assertSame(['rh' => 'O+', 'eps' => 'NUEVA EPS', 'arl_entidad' => 'SURA'], $persona('1061428366'));
        $this->assertSame(['rh' => 'O-', 'eps' => 'Sanitas', 'arl_entidad' => 'Colmena'], $persona('1111750549'));
        $this->assertSame(['rh' => 'AB+', 'eps' => 'Coosalud'], collect($persona('1144203579'))->only(['rh', 'eps'])->all());
        $this->assertNull($persona('1000000001')['rh']);
        $this->assertSame('Plaza', $juan->fresh()->primer_apellido);
    }

    public function test_la_importacion_no_muestra_ni_toca_a_quien_no_se_puede_editar_y_confirma_el_archivo_revisado(): void
    {
        $empresaA = $this->empresa('Empresa A');
        $rol = RolUsuario::create(['nombre' => 'Talento humano', 'permisos' => ['usuarios.ver', 'usuarios.crear'], 'alcance' => 'asignacion', 'activo' => true]);
        $talento = User::factory()->create(['rol_id' => $rol->id, 'empresa_id' => $empresaA->id]);
        // Alguien fuera de su alcance (un administrador)
        User::factory()->admin()->create(['cedula' => '99887766', 'nombres' => 'Gerente', 'primer_apellido' => 'General']);

        $this->actingAs($talento)->post('/usuarios/importar', ['archivo' => $this->excelPersonal([
            [1, 99887766, 'GERENTE', '', 'GENERAL', '', 'GERENTE', '', 'CALI', 3001112233, null, null, null],
        ])]);
        $this->get('/usuarios/importar')->assertInertia(fn (Assert $p) => $p
            ->where('revision.filas.0.accion', 'error')
            ->where('revision.filas.0.nombre', 'Persona ya registrada')
            ->where('revision.filas.0.errores.0', 'Esta cédula ya está registrada en una persona que no puedes editar.'));

        // Otro archivo subido en otra pestaña: la confirmación del primero no lo importa
        $this->post('/usuarios/importar/confirmar', ['token' => 'otro-archivo', 'rol_id' => $this->rolBase(Rol::Auxiliar)])
            ->assertSessionHas('error', 'El archivo cambió (se subió otro en otra pestaña): revísalo de nuevo antes de importar.');
    }

    public function test_drivin_no_asigna_por_nombre_a_otra_persona_si_la_cedula_no_esta_registrada(): void
    {
        $tugo = $this->sede('TuGo', ['codigo' => 'TUGO']);
        $tugo->sucursales()->create(['nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        // Otra persona cuyo nombre está dentro del del archivo
        User::factory()->sinAcceso()->create(['cedula' => '94000111', 'nombres' => 'Fernando', 'primer_apellido' => 'Plaza', 'linea_servicio_id' => null]);
        $coordinador = User::factory()->coordinador()->create();

        $ruta = sys_get_temp_dir().'/'.uniqid('drivin_').'.xlsx';
        app(GeneradorPreliquidacion::class)->escribir($ruta, [[
            'Nombre Plan' => 'CALI SUR 2-10-2026', 'Fecha Plan' => '2026-10-02', 'Código del Vehículo' => 'SNX708', 'Código de Orden' => 'PDVT1',
            'Nombre Cliente' => 'TUGÓ', 'Estado de la Órden' => 'Aprobada', 'Asistente conductor' => 'JUAN FERNANDO PLAZA BENAVIDES',
            'Entregado por' => '[Mobile] 1144203579@justoatiempo.com', 'Nombre del Esquema' => 'CALI SUR',
        ]], ['Nombre Plan', 'Fecha Plan', 'Código del Vehículo', 'Código de Orden', 'Nombre Cliente', 'Estado de la Órden', 'Asistente conductor', 'Entregado por', 'Nombre del Esquema']);
        $this->actingAs($coordinador)->post('/cargas', ['archivo' => new UploadedFile($ruta, 'p.xlsx', null, null, true)]);
        $this->patch('/cargas/'.Carga::latest('id')->value('id'), ['incluir' => ['1144203579']]);
        $this->post('/cargas/'.Carga::latest('id')->value('id').'/confirmar');

        $orden = Orden::firstWhere('codigo_orden', 'PDVT1');
        $this->assertNull($orden->auxiliar_id);
        $this->assertSame('1144203579', $orden->auxiliar_cedula);

        // Al corregir una cédula mal escrita, sus entregas dejan de ser suyas
        $equivocado = User::factory()->sinAcceso()->create(['cedula' => '1144203579', 'nombres' => 'Otro', 'primer_apellido' => 'Señor', 'linea_servicio_id' => null]);
        $this->assertSame($equivocado->id, $orden->fresh()->auxiliar_id);
        $equivocado->update(['cedula' => '1144203500']);
        $this->assertNull($orden->fresh()->auxiliar_id);
        $this->assertNull(InformeDiario::firstOrFail()->lineas()->sole()->auxiliar_id);
    }

    public function test_los_avisos_de_cotizacion_no_van_a_quien_no_tiene_acceso_ni_correo(): void
    {
        config(['mail.contacto' => '']);
        User::factory()->admin()->sinAcceso()->create();
        User::factory()->admin()->create(['email' => 'sin-acceso@example.com', 'acceso' => false]);

        $this->assertSame([$this->admin->email], SolicitudContacto::destinatarios());
    }

    public function test_siempre_queda_un_administrador_que_puede_entrar(): void
    {
        // El otro administrador no tiene acceso: este no puede cambiarse a un rol sin todos los permisos
        User::factory()->admin()->sinAcceso()->create(['cedula' => '777777']);
        $rolGeneral = RolUsuario::create(['nombre' => 'General', 'permisos' => ['usuarios.ver', 'usuarios.editar', 'roles.ver', 'roles.editar'], 'alcance' => 'todo', 'activo' => true]);

        $this->actingAs($this->admin)->put("/usuarios/{$this->admin->id}", $this->datos([
            'nombres' => 'Natalia', 'primer_apellido' => 'Restrepo', 'cedula' => '5555555', 'email' => $this->admin->email, 'acceso' => true, 'rol_id' => $rolGeneral->id,
        ]))->assertSessionHasErrors(['rol_id']);
        $this->assertSame(RolUsuario::administrador()->id, $this->admin->fresh()->rol_id);
    }
}
