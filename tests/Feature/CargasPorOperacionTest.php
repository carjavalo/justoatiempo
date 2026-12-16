<?php

namespace Tests\Feature;

use App\Models\Asignacion;
use App\Models\Carga;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\Orden;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Drivin\GeneradorPreliquidacion;
use App\Support\Permisos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * El Drivin se carga para una operación (empresa, sede y sucursal): solo entran sus filas y solo se muestra su
 * personal; lo de otras operaciones se cuenta sin mostrarlo. Quien ve solo su operación sube y revisa las suyas.
 */
class CargasPorOperacionTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADOS = ['Nombre Plan', 'Fecha Plan', 'Código del Vehículo', 'Código de Orden', 'Cliente', 'Ciudad', 'Estado de la orden', 'Conductor', 'Asistente', 'Entregado por', 'Nombre del Esquema', 'Descripción del Item'];

    private Empresa $ditransa;

    private Empresa $sur;

    private Sede $tugo;

    private Sede $sodimac;

    private Sede $falabella;

    private Sucursal $caliSur;

    private Sucursal $caliNorte;

    private User $admin;

    private User $deTugo;

    private int $logistica;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->logistica = LineaServicio::logistica()->id;

        // Ditransa atiende a TuGo (dos sucursales) y a Sodimac; Logística Sur, a Falabella
        $this->ditransa = $this->empresa();
        $this->sur = $this->empresa('Logística Sur');
        $this->tugo = $this->sede('TuGo', ['codigo' => 'TUGO']);
        $this->caliSur = $this->tugo->sucursales()->create(['nombre' => 'Cali Sur', 'alias_drivin' => 'CALI SUR CROSS', 'ciudad' => 'Cali']);
        $this->caliNorte = $this->tugo->sucursales()->create(['nombre' => 'Cali Norte', 'alias_drivin' => 'CALI NORTE CROSS', 'ciudad' => 'Cali']);
        $this->sodimac = $this->sede('Sodimac', ['codigo' => 'SODIMAC']);
        $this->sodimac->sucursales()->create(['nombre' => 'Cali', 'alias_drivin' => 'SODIMAC CALI', 'ciudad' => 'Cali']);
        $this->falabella = $this->sede('Falabella', ['codigo' => 'FALABELLA'], $this->sur);
        $this->falabella->sucursales()->create(['nombre' => 'Yumbo', 'alias_drivin' => 'FALABELLA YUMBO', 'ciudad' => 'Yumbo']);

        Vehiculo::create(['placa' => 'SNX708']);
        $this->admin = User::factory()->admin()->create();
        $this->deTugo = User::factory()->coordinador()->create(['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id]);
    }

    /** Personal de la línea (logística, si no se dice otra): dónde trabaja y con qué cédula. */
    private function persona(string $nombres, string $apellido, ?string $cedula, ?Empresa $empresa = null, ?Sede $sede = null, ?Sucursal $sucursal = null, ?int $linea = null, bool $sinAsignacion = false): User
    {
        return User::factory()->sinAcceso()->create([
            'cedula' => $cedula, 'nombres' => $nombres, 'primer_apellido' => $apellido, 'linea_servicio_id' => $sinAsignacion ? null : ($linea ?? $this->logistica),
            'empresa_id' => $empresa?->id, 'sede_id' => $sede?->id, 'sucursal_id' => $sucursal?->id,
        ]);
    }

    /** Una fila de Drivin: el plan dice la sucursal (TuGo · Cali Sur, Sodimac · Cali o Falabella · Yumbo). */
    private function fila(string $np, string $plan, string $asistente, ?string $cedula = null, array $extra = []): array
    {
        return [
            'Nombre Plan' => "{$plan} 2-10-2026", 'Fecha Plan' => '2026-10-02', 'Código del Vehículo' => 'SNX708', 'Código de Orden' => $np,
            'Estado de la orden' => 'Aprobada', 'Asistente' => $asistente, 'Entregado por' => $cedula ? "[Mobile] {$cedula}@justoatiempo.com" : null,
            'Descripción del Item' => 'SOFA', ...$extra,
        ];
    }

    private function archivo(array $filas, string $nombre = 'Preliquidacion.xlsx'): UploadedFile
    {
        $ruta = sys_get_temp_dir().'/'.uniqid('drivin_').'.xlsx';
        app(GeneradorPreliquidacion::class)->escribir($ruta, $filas, self::ENCABEZADOS);

        return new UploadedFile($ruta, $nombre, null, null, true);
    }

    /** El mismo archivo otra vez (otra copia en disco, mismo contenido). */
    private function copia(UploadedFile $archivo): UploadedFile
    {
        $ruta = sys_get_temp_dir().'/'.uniqid('drivin_').'.xlsx';
        copy($archivo->getRealPath(), $ruta);

        return new UploadedFile($ruta, $archivo->getClientOriginalName(), null, null, true);
    }

    private function subir(User $quien, UploadedFile $archivo, ?Empresa $empresa = null, ?Sede $sede = null, ?Sucursal $sucursal = null): Carga
    {
        $this->actingAs($quien)->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $empresa?->id, 'sede_id' => $sede?->id, 'sucursal_id' => $sucursal?->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return Carga::latest('id')->firstOrFail();
    }

    public function test_el_coordinador_de_una_sede_sube_el_drivin_de_su_operacion_y_solo_ve_su_personal(): void
    {
        $ana = $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $this->persona('Beto', 'Lara', '2000000', $this->sur, $this->falabella);

        // Solo puede elegir su operación: Ditransa · TuGo (no Sodimac ni Falabella, ni todas)
        $this->actingAs($this->deTugo)->get('/cargas')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('operaciones.todas', false)
            ->has('operaciones.empresas', 1)
            ->where('operaciones.empresas.0.nombre', 'Ditransa')
            ->where('operaciones.empresas.0.completa', false)
            ->where('operaciones.empresas.0.sedes', [[
                'id' => $this->tugo->id, 'nombre' => 'TuGo', 'completa' => true,
                'sucursales' => [['id' => $this->caliNorte->id, 'nombre' => 'Cali Norte'], ['id' => $this->caliSur->id, 'nombre' => 'Cali Sur']],
            ]]));

        $archivo = $this->archivo([
            $this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000', ['Código del Vehículo' => 'NUEVA1']),
            $this->fila('A2', 'CALI SUR CROSS', 'BETO LARA', '2000000'),
            $this->fila('S1', 'SODIMAC CALI', 'ANA RUIZ', '1000000'),
            $this->fila('F1', 'FALABELLA YUMBO', 'BETO LARA', '2000000'),
            $this->fila('F2', 'FALABELLA YUMBO', 'OTRA PERSONA', '3000000', ['Fecha Plan' => 'no es fecha']),
        ]);

        // La operación es obligatoria y solo puede ser la suya
        $this->actingAs($this->deTugo)->post('/cargas', ['archivo' => $archivo])->assertSessionHasErrors('empresa_id');
        $this->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $this->ditransa->id])->assertSessionHasErrors('sede_id');
        $this->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->sodimac->id])->assertSessionHasErrors('sede_id');
        $this->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $this->sur->id, 'sede_id' => $this->falabella->id])->assertSessionHasErrors('empresa_id');
        $this->assertSame(0, Carga::count());

        $carga = $this->subir($this->deTugo, $archivo, $this->ditransa, $this->tugo);
        $this->assertSame([$this->ditransa->id, $this->tugo->id, null], [$carga->empresa_id, $carga->sede_id, $carga->sucursal_id]);

        // Las filas de otras operaciones solo se cuentan: ni errores (F2 tiene la fecha mala), ni grupos, ni personal
        $this->get("/cargas/{$carga->id}")->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('cargas/revision')
            ->where('carga.operacion', 'Ditransa · TuGo')
            ->where('analisis.otraOperacion', ['filas' => 3, 'ordenes' => 3])
            ->where('analisis.totalErrores', 0)
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.grupos', fn ($g) => collect($g)->pluck('operacion')->unique()->values()->all() === ['Ditransa · TuGo'])
            ->has('analisis.fueraDeOperacion', 1)
            ->where('analisis.fueraDeOperacion.0.nombre', 'BETO LARA')
            ->where('analisis.fueraDeOperacion.0.motivo', 'otra_operacion')
            // De otra empresa no se dice dónde está asignada
            ->where('analisis.fueraDeOperacion.0.asignadoA', [])
            // La sede por defecto, solo dentro de su operación
            ->where('sedes', fn ($s) => collect($s)->pluck('nombre')->all() === ['TuGo'])
            ->where('analisis.advertencias', fn ($a) => str_contains(collect($a)->firstWhere('tipo', 'vehiculos')['detalle'], 'Quien administra la Flota'))
        );

        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect("/cargas/{$carga->id}");
        $this->assertSame(['A1'], Orden::pluck('codigo_orden')->all());
        $this->assertSame($ana->id, Orden::sole()->auxiliar_id);
        // Flota es de todas las empresas: quien ve solo su operación no le agrega vehículos; la orden queda con su placa
        $this->assertNull(Vehiculo::where('placa', 'NUEVA1')->first());
        $this->assertSame('NUEVA1', Orden::sole()->placa);

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p->component('cargas/resultado')->where('carga.filasOtraOperacion', 3)->where('carga.operacion', 'Ditransa · TuGo'));
        $this->get('/cargas')->assertInertia(fn (Assert $p) => $p->where('cargas.data.0.operacion', 'Ditransa · TuGo'));
    }

    public function test_cada_quien_ve_solo_las_cargas_de_su_operacion_y_el_mismo_archivo_no_se_cruza(): void
    {
        $filas = [$this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ'), $this->fila('S1', 'SODIMAC CALI', 'ANA RUIZ')];
        $archivo = $this->archivo($filas, 'todas.xlsx');

        // El administrador puede cargarlo para todas las operaciones
        $deTodas = $this->subir($this->admin, $archivo);
        $this->assertNull($deTodas->empresa_id);

        // Quien ve solo TuGo no la ve ni la toca
        $this->actingAs($this->deTugo)->get('/cargas')->assertInertia(fn (Assert $p) => $p->has('cargas.data', 0));
        $this->get("/cargas/{$deTodas->id}")->assertForbidden();
        $this->patch("/cargas/{$deTodas->id}", ['incluir' => []])->assertForbidden();
        $this->post("/cargas/{$deTodas->id}/confirmar")->assertForbidden();
        $this->delete("/cargas/{$deTodas->id}")->assertForbidden();

        // Y el mismo archivo no se carga otra vez para su operación (ya está en la de todas), sin decir cuál carga es
        $this->post('/cargas', ['archivo' => $this->copia($archivo), 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id])
            ->assertSessionHasErrors(['archivo' => 'Este archivo ya se cargó en otra carga que incluye tu operación: lo que te corresponde ya está allí o en revisión. Si falta algo, pide a quien administra todas las operaciones que la revise.']);

        // Operaciones que no se cruzan sí pueden cargar el mismo archivo: TuGo y Sodimac
        $otro = $this->archivo([...$filas, $this->fila('A2', 'CALI SUR CROSS', 'ANA RUIZ')], 'por-sede.xlsx');
        $deTugo = $this->subir($this->deTugo, $otro, $this->ditransa, $this->tugo);
        $deSodimac = $this->subir($this->admin, $this->copia($otro), $this->ditransa, $this->sodimac);
        $this->assertNotSame($deTugo->id, $deSodimac->id);

        // Pero no para toda la empresa, que contiene a las dos (quien la ve todo sí sabe cuál es)
        $this->actingAs($this->admin)->post('/cargas', ['archivo' => $this->copia($otro), 'empresa_id' => $this->ditransa->id])
            ->assertSessionHasErrors(['archivo' => "Este archivo ya está en revisión para Ditransa · TuGo (carga #{$deTugo->id}): continúa esa revisión o descártala para subirlo con otra operación."]);

        // Volver a subirlo para la misma operación lleva a la revisión que ya estaba
        $this->actingAs($this->deTugo)->post('/cargas', ['archivo' => $this->copia($otro), 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id])
            ->assertRedirect("/cargas/{$deTugo->id}");

        // El coordinador ve solo la suya; el administrador, todas
        $this->actingAs($this->deTugo)->get('/cargas')->assertInertia(fn (Assert $p) => $p->where('cargas.data', fn ($c) => collect($c)->pluck('id')->all() === [$deTugo->id]));
        $this->get("/cargas/{$deSodimac->id}")->assertForbidden();
        $this->actingAs($this->admin)->get('/cargas')->assertInertia(fn (Assert $p) => $p->has('cargas.data', 3)->where('operaciones.todas', true));
    }

    public function test_una_orden_ya_importada_en_una_carga_ajena_no_dice_cual_es(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $deTodas = $this->subir($this->admin, $this->archivo([$this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000')], 'a.xlsx'));
        $this->post("/cargas/{$deTodas->id}/confirmar")->assertRedirect();

        $carga = $this->subir($this->deTugo, $this->archivo([$this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000'), $this->fila('A2', 'CALI SUR CROSS', 'ANA RUIZ', '1000000')], 'b.xlsx'), $this->ditransa, $this->tugo);
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.errores.0.mensaje', 'La orden A1 del 2026-10-02 ya fue importada en otra carga.'));
    }

    public function test_el_coordinador_de_una_sucursal_carga_solo_su_sucursal(): void
    {
        $this->persona('Ana', 'Ruiz', null, $this->ditransa, $this->tugo);
        $deCaliSur = User::factory()->coordinador()->create(['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'sucursal_id' => $this->caliSur->id]);
        $this->actingAs($deCaliSur)->get('/cargas')->assertInertia(fn (Assert $p) => $p
            ->where('operaciones.empresas.0.sedes.0.completa', false)
            ->where('operaciones.empresas.0.sedes.0.sucursales', [['id' => $this->caliSur->id, 'nombre' => 'Cali Sur']]));

        $archivo = $this->archivo([$this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ'), $this->fila('N1', 'CALI NORTE CROSS', 'ANA RUIZ'), $this->fila('X1', 'RUTA DESCONOCIDA', 'ANA RUIZ')]);
        $this->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id])->assertSessionHasErrors('sucursal_id');
        $this->post('/cargas', ['archivo' => $archivo, 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'sucursal_id' => $this->caliNorte->id])->assertSessionHasErrors('sucursal_id');

        $carga = $this->subir($deCaliSur, $archivo, $this->ditransa, $this->tugo, $this->caliSur);
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('carga.operacion', 'Ditransa · TuGo · Cali Sur')
            ->where('analisis.otraOperacion.filas', 1)
            ->where('analisis.totalErrores', 1)
            ->where('sucursalObligatoria', true)
            ->where('sedes.0.sucursales', [['id' => $this->caliSur->id, 'nombre' => 'Cali Sur']]));

        // La sede por defecto va con la sucursal de la operación
        $this->patch("/cargas/{$carga->id}", ['sede_id' => $this->tugo->id, 'sucursal_id' => null])->assertSessionHasErrors('sucursal_id');
        $this->patch("/cargas/{$carga->id}", ['sede_id' => $this->tugo->id, 'sucursal_id' => $this->caliNorte->id])->assertSessionHasErrors('sucursal_id');
        $this->patch("/cargas/{$carga->id}", ['sede_id' => $this->sodimac->id, 'sucursal_id' => null])->assertSessionHasErrors('sede_id');
        $this->patch("/cargas/{$carga->id}", ['sede_id' => $this->tugo->id, 'sucursal_id' => $this->caliSur->id])->assertSessionHasNoErrors();
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p->where('analisis.totalErrores', 0)->where('analisis.totales.ordenes', 2));
    }

    public function test_en_la_carga_de_una_sucursal_las_filas_de_su_sede_sin_sucursal_quedan_en_ella_con_un_aviso(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $deCaliSur = User::factory()->coordinador()->create(['empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'sucursal_id' => $this->caliSur->id]);

        // T1 (dos productos) trae la sede por el cliente corporativo y la ciudad, pero TuGo tiene dos sucursales en Cali
        $carga = $this->subir($deCaliSur, $this->archivo([
            $this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000'),
            $this->fila('T1', 'RUTA 7', 'ANA RUIZ', '1000000', ['Cliente' => 'TUGO', 'Ciudad' => 'Cali']),
            $this->fila('T1', 'RUTA 7', 'ANA RUIZ', '1000000', ['Cliente' => 'TUGO', 'Ciudad' => 'Cali', 'Descripción del Item' => 'MESA']),
            $this->fila('N1', 'CALI NORTE CROSS', 'ANA RUIZ', '1000000'),
        ]), $this->ditransa, $this->tugo, $this->caliSur);

        // No es de otra operación (nadie más podría importarla): queda en su sucursal, y se dice antes de confirmar
        $aviso = 'No se pudo identificar la sucursal en Drivin: quedan en Cali Sur. 2 filas (1 orden) traen la sede, pero ni el esquema ni el plan dicen la sucursal. Revisa que sean de esta sucursal antes de confirmar.';
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.otraOperacion', ['filas' => 1, 'ordenes' => 1])
            ->where('analisis.totalErrores', 0)
            ->where('analisis.totales.ordenes', 2)
            ->where('analisis.grupos', fn ($g) => collect($g)->pluck('sucursal')->unique()->values()->all() === ['Cali Sur'])
            ->where('analisis.advertencias.0', ['tipo' => 'sucursal_de_la_carga', 'titulo' => 'Sucursal sin identificar en Drivin', 'detalle' => $aviso, 'items' => []]));

        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();
        $this->assertSame([$this->caliSur->id], Orden::whereIn('codigo_orden', ['A1', 'T1'])->pluck('sucursal_id')->unique()->values()->all());
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p->where('advertencias', fn ($a) => collect($a)->firstWhere('tipo', 'sucursal_de_la_carga')['detalle'] === $aviso));
    }

    public function test_por_nombre_se_busca_solo_en_la_operacion_y_nunca_se_atribuye_a_alguien_de_otra(): void
    {
        $suyo = $this->persona('Pedro', 'Gómez', null, $this->ditransa, $this->tugo);
        $this->persona('Pedro', 'Gómez', null, $this->sur, $this->falabella);
        $this->persona('Fernando', 'Plaza', null, $this->sur, $this->falabella);
        $marta = $this->persona('Marta', 'López', null, $this->sur, $this->falabella);

        $carga = $this->subir($this->admin, $this->archivo([
            // Homónimo en otra empresa: es el de la operación de la fila
            $this->fila('P1', 'CALI SUR CROSS', 'PEDRO GOMEZ'),
            // Con cédula (aún sin registrar) nunca se toma a alguien por el nombre
            $this->fila('J1', 'CALI SUR CROSS', 'JUAN FERNANDO PLAZA GIRALDO', '9990000'),
            // Sin cédula, un nombre que solo se parece al de alguien de otra empresa ("Fernando Plaza") no dice quién
            // es, ni dónde trabaja, ni ofrece asignarlo
            $this->fila('J2', 'SODIMAC CALI', 'JUAN FERNANDO PLAZA GIRALDO'),
            // Con el nombre completo sí: es ella y se ofrece asignarla
            $this->fila('M1', 'SODIMAC CALI', 'MARTA LOPEZ'),
        ]));

        $fuera = fn ($fuera) => collect($fuera)->mapWithKeys(fn ($f) => [$f['clave'] => [$f['motivo'], $f['usuarioId'], $f['asignadoA']]])->sortKeys()->all();
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.fueraDeOperacion', fn ($f) => $fuera($f) === [
                "9990000|{$this->tugo->id}" => ['sin_registrar', null, []],
                "juan fernando plaza giraldo|{$this->sodimac->id}" => ['posible_coincidencia', null, []],
                // Quien ve todo sí ve dónde está asignada
                "marta lopez|{$this->sodimac->id}" => ['otra_operacion', $marta->id, ['Logística Sur · Falabella']],
            ]));

        // Se sigue el enlace «Asignar» de Marta: en la próxima revisión su orden entra a su nombre. La de J2 sigue por
        // fuera y sin persona: nada la lleva a asignar a Fernando
        $marta->asignaciones()->create(['empresa_id' => $this->ditransa->id, 'sede_id' => $this->sodimac->id, 'fecha_inicio' => '2026-01-01', 'duracion' => 'indefinida'])->lineas()->sync([$this->logistica]);
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 2)
            ->where('analisis.fueraDeOperacion', fn ($f) => $fuera($f) === [
                "9990000|{$this->tugo->id}" => ['sin_registrar', null, []],
                "juan fernando plaza giraldo|{$this->sodimac->id}" => ['posible_coincidencia', null, []],
            ]));

        // Aunque se incluya, la coincidencia por nombre con alguien de otra operación no se le atribuye
        $this->patch("/cargas/{$carga->id}", ['incluir' => ["juan fernando plaza giraldo|{$this->sodimac->id}"]])->assertRedirect();
        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();

        $this->assertSame($suyo->id, Orden::firstWhere('codigo_orden', 'P1')->auxiliar_id);
        $this->assertSame($marta->id, Orden::firstWhere('codigo_orden', 'M1')->auxiliar_id);
        $this->assertNull(Orden::firstWhere('codigo_orden', 'J2')->auxiliar_id);
        $this->assertSame('JUAN FERNANDO PLAZA GIRALDO', Orden::firstWhere('codigo_orden', 'J2')->auxiliar_nombre);
        $this->assertNull(Orden::firstWhere('codigo_orden', 'J1'));
    }

    public function test_una_coincidencia_parcial_en_la_operacion_no_le_gana_al_nombre_completo_de_otra_persona(): void
    {
        $fernando = $this->persona('Fernando', 'Plaza', null, $this->ditransa, $this->sodimac);
        $this->persona('Juan Fernando', 'Plaza Giraldo', null, $this->sur, $this->falabella);

        $carga = $this->subir($this->admin, $this->archivo([
            // En Sodimac solo se parece a Fernando; el nombre completo es el de alguien de Logística Sur: falta la cédula
            $this->fila('J2', 'SODIMAC CALI', 'JUAN FERNANDO PLAZA GIRALDO'),
            // Si nadie más tiene el nombre completo, la coincidencia parcial en la operación sigue valiendo
            $this->fila('F1', 'SODIMAC CALI', 'FERNANDO PLAZA RIOS'),
        ]), $this->ditransa, $this->sodimac);

        $clave = "juan fernando plaza giraldo|{$this->sodimac->id}";
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.fueraDeOperacion', fn ($f) => collect($f)->map(fn ($x) => [$x['clave'], $x['motivo'], $x['usuarioId'], $x['asignadoA']])->all() === [
                [$clave, 'ambiguo', null, []],
            ]));

        // Aunque se incluya, J2 nunca queda a nombre de Fernando
        $this->patch("/cargas/{$carga->id}", ['incluir' => [$clave]])->assertRedirect();
        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();
        $this->assertNull(Orden::firstWhere('codigo_orden', 'J2')->auxiliar_id);
        $this->assertSame($fernando->id, Orden::firstWhere('codigo_orden', 'F1')->auxiliar_id);
    }

    public function test_tampoco_le_gana_al_nombre_completo_de_alguien_inactivo_o_retirado(): void
    {
        // La carga es a día vencido: llega la última jornada de quien ya se fue
        $fernando = $this->persona('Fernando', 'Plaza', null, $this->ditransa, $this->sodimac);
        $pedro = $this->persona('Pedro', 'Rojas', null, $this->ditransa, $this->sodimac);
        $this->persona('Juan Fernando', 'Plaza Giraldo', null, $this->sur, $this->falabella)->update(['activo' => false]);
        $this->persona('Juan Pedro', 'Rojas Mina', null, $this->sur, $this->falabella)->delete();

        $carga = $this->subir($this->admin, $this->archivo([
            $this->fila('J2', 'SODIMAC CALI', 'JUAN FERNANDO PLAZA GIRALDO'),
            $this->fila('P2', 'SODIMAC CALI', 'JUAN PEDRO ROJAS MINA'),
        ]), $this->ditransa, $this->sodimac);

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 0)
            ->where('analisis.fueraDeOperacion', fn ($f) => collect($f)->map(fn ($x) => [$x['motivo'], $x['usuarioId']])->all() === [['ambiguo', null], ['ambiguo', null]]));

        $this->patch("/cargas/{$carga->id}", ['incluir' => ["juan fernando plaza giraldo|{$this->sodimac->id}", "juan pedro rojas mina|{$this->sodimac->id}"]])->assertRedirect();
        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();
        $this->assertSame([null, null], [Orden::firstWhere('codigo_orden', 'J2')->auxiliar_id, Orden::firstWhere('codigo_orden', 'P2')->auxiliar_id]);
        $this->assertSame(0, Orden::whereIn('auxiliar_id', [$fernando->id, $pedro->id])->count());
    }

    public function test_asignar_se_ofrece_solo_con_quien_puede_asignar_quien_revisa(): void
    {
        // Supervisora de toda Ditransa: sube el Drivin y asigna personal, en lo de su asignación
        $rol = RolUsuario::create([
            'nombre' => 'Supervisora de empresa', 'permisos' => ['cargas.ver', 'cargas.subir', 'asignaciones.ver', 'asignaciones.crear'],
            'alcance' => Permisos::ALCANCE_ASIGNACION, 'activo' => true,
        ]);
        $supervisora = User::factory()->create(['rol_id' => $rol->id, 'empresa_id' => $this->ditransa->id]);
        $marta = $this->persona('Marta', 'López', '1100000', $this->ditransa, $this->sodimac);
        // De otra empresa (no la ve), con más acceso que su rol e inactiva: no las puede asignar
        $beto = $this->persona('Beto', 'Lara', '2000000', $this->sur, $this->falabella);
        $carlos = User::factory()->coordinador()->create(['cedula' => '1200000', 'nombres' => 'Carlos', 'primer_apellido' => 'Mora', 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->sodimac->id]);
        $ines = $this->persona('Inés', 'Paz', '1300000', $this->ditransa, $this->sodimac);
        $ines->update(['activo' => false]);

        $carga = $this->subir($supervisora, $this->archivo([
            $this->fila('M1', 'CALI SUR CROSS', 'MARTA LOPEZ', '1100000'),
            $this->fila('B1', 'CALI SUR CROSS', 'BETO LARA', '2000000'),
            $this->fila('C1', 'CALI SUR CROSS', 'CARLOS MORA', '1200000'),
            $this->fila('I1', 'CALI SUR CROSS', 'INES PAZ', '1300000'),
        ]), $this->ditransa, $this->tugo);

        $fuera = collect($this->get("/cargas/{$carga->id}")->assertOk()->inertiaProps('analisis.fueraDeOperacion'))->keyBy('cedula');
        $this->assertSame(['otra_operacion'], $fuera->pluck('motivo')->unique()->values()->all());
        $this->assertSame(
            ['1100000' => $marta->id, '1200000' => null, '1300000' => null, '2000000' => null],
            $fuera->map(fn ($f) => $f['usuarioId'])->sortKeys()->all(),
        );
        // Sin el enlace, dónde está asignada sigue diciéndose si quien revisa lo ve
        $this->assertSame(['Ditransa · Sodimac'], $fuera['1200000']['asignadoA']);
        // «Súmala con su cédula» solo con quien no ve y sí puede sumar (a Carlos e Inés los ve y no los puede asignar)
        $this->assertSame(
            ['1100000' => false, '1200000' => false, '1300000' => false, '2000000' => true],
            $fuera->map(fn ($f) => $f['sumarConCedula'])->sortKeys()->all(),
        );

        // El enlace va justo con quien Asignaciones ofrece en el formulario y acepta al guardar
        foreach ([$marta, $beto, $carlos, $ines] as $persona) {
            $conEnlace = $fuera[$persona->cedula]['usuarioId'] !== null;
            $ofrecidas = collect($this->get("/asignaciones?usuario={$persona->id}&nueva=1&carga={$carga->id}")->assertOk()->inertiaProps('opciones.personas'))->pluck('id');
            $this->assertSame($conEnlace, $ofrecidas->contains($persona->id), $persona->name);

            $guardar = $this->from('/asignaciones')->post('/asignaciones', [
                'usuario_id' => $persona->id, 'empresa_id' => $this->ditransa->id, 'sede_id' => $this->tugo->id, 'sucursal_id' => '', 'lineas' => [$this->logistica],
                'fecha_inicio' => '2026-10-01', 'duracion' => 'indefinida', 'duracion_cantidad' => '', 'fecha_fin' => '',
            ]);
            $conEnlace ? $guardar->assertSessionHasNoErrors() : $guardar->assertSessionHasErrors('usuario_id');
        }
        $this->assertSame([$marta->id], Asignacion::where('sede_id', $this->tugo->id)->whereIn('user_id', [$marta->id, $beto->id, $carlos->id, $ines->id])->pluck('user_id')->all());

        // Y la sugerencia es cierta: a Beto sí lo encuentra por su cédula para sumarlo
        $this->post('/asignaciones/vincular', ['cedula' => '2000000'])->assertSessionHasNoErrors();
    }

    public function test_quien_ve_solo_su_operacion_no_ve_donde_trabaja_alguien_de_otra(): void
    {
        $this->persona('Beto', 'Lara', '2000000', $this->sur, $this->falabella);
        $this->persona('Eva', 'Sodimac', '2100000', $this->ditransa, $this->sodimac);
        $deDitransa = User::factory()->coordinador()->create(['empresa_id' => $this->ditransa->id]);

        $carga = $this->subir($deDitransa, $this->archivo([$this->fila('B1', 'CALI SUR CROSS', 'BETO LARA', '2000000'), $this->fila('E1', 'CALI SUR CROSS', 'EVA SODIMAC', '2100000')]), $this->ditransa, $this->tugo);

        // De su empresa sí (Sodimac); de Logística Sur, nada
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.fueraDeOperacion', fn ($fuera) => collect($fuera)->pluck('asignadoA', 'cedula')->sortKeys()->all() === ['2000000' => [], '2100000' => ['Ditransa · Sodimac']]));
    }

    public function test_un_nombre_repetido_en_la_operacion_es_ambiguo(): void
    {
        $this->persona('Pedro', 'Gómez', null, $this->ditransa, $this->tugo);
        $this->persona('Pedro', 'Gómez', null, $this->ditransa);
        // Dos coincidencias parciales, aunque una tenga más palabras: no se elige a una en silencio
        $this->persona('Fernando', 'Plaza', null, $this->ditransa, $this->tugo);
        $this->persona('Juan', 'Plaza Giraldo', null, $this->ditransa, $this->tugo);

        $carga = $this->subir($this->admin, $this->archivo([$this->fila('P1', 'CALI SUR CROSS', 'PEDRO GOMEZ'), $this->fila('J1', 'CALI SUR CROSS', 'JUAN FERNANDO PLAZA GIRALDO')]));

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 0)
            ->where('analisis.fueraDeOperacion', fn ($fuera) => collect($fuera)->map(fn ($f) => [$f['nombre'], $f['motivo'], $f['usuarioId']])->sortBy(0)->values()->all() === [
                ['JUAN FERNANDO PLAZA GIRALDO', 'ambiguo', null],
                ['PEDRO GOMEZ', 'ambiguo', null],
            ]));
    }

    public function test_cuenta_la_linea_logistica_la_sucursal_se_avisa_y_se_reconoce_a_quien_se_retiro(): void
    {
        $aseo = LineaServicio::where('slug', 'aseo-general')->value('id');
        $this->persona('Carla', 'Aseo', '3000000', $this->ditransa, $this->tugo, linea: $aseo);
        $this->persona('Dario', 'Norte', '4000000', $this->ditransa, $this->tugo, $this->caliNorte);
        $this->persona('Rita', 'Retiro', '5000000', sinAsignacion: true)->delete();
        // Recontratado: su registro anterior (retirado) y el vigente tienen la misma cédula
        $this->persona('Raul', 'Antes', '6000000', sinAsignacion: true)->delete();
        $vigente = $this->persona('Raul', 'Ahora', '6000000', $this->ditransa, $this->tugo);

        $carga = $this->subir($this->admin, $this->archivo([
            $this->fila('C1', 'CALI SUR CROSS', 'CARLA ASEO', '3000000'),
            $this->fila('D1', 'CALI SUR CROSS', 'DARIO NORTE', '4000000'),
            $this->fila('R1', 'CALI SUR CROSS', 'RITA RETIRO', '5000000'),
            $this->fila('R2', 'CALI SUR CROSS', 'RAUL AHORA', '6000000'),
        ]));

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 2)
            ->where('analisis.fueraDeOperacion', fn ($fuera) => collect($fuera)->pluck('motivo', 'cedula')->sortKeys()->all() === ['3000000' => 'otra_linea', '5000000' => 'retirada'])
            // Asignado a otra sucursal de la misma sede: entra, con un aviso
            ->where('analisis.advertencias', fn ($a) => collect($a)->firstWhere('tipo', 'otra_sucursal')['items'] === [['valor' => 'DARIO NORTE', 'ordenes' => 1]]));

        $this->post("/cargas/{$carga->id}/confirmar")->assertRedirect();
        $this->assertSame($vigente->id, Orden::firstWhere('codigo_orden', 'R2')->auxiliar_id);
    }

    public function test_una_asignacion_que_empieza_despues_de_la_jornada_se_avisa_sin_dejarla_por_fuera(): void
    {
        // Se registró tarde: su asignación empieza después de la jornada que trae el archivo (2 de octubre)
        $tarde = $this->persona('Tomas', 'Tarde', '7000000', $this->ditransa, $this->tugo);
        $tarde->asignaciones()->update(['fecha_inicio' => '2026-10-15']);

        $carga = $this->subir($this->admin, $this->archivo([$this->fila('T1', 'CALI SUR CROSS', 'TOMAS TARDE', '7000000')]));
        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 1)
            ->has('analisis.fueraDeOperacion', 0)
            ->where('analisis.advertencias', fn ($a) => collect($a)->firstWhere('tipo', 'asignacion_posterior')['items'] === [['valor' => 'TOMAS TARDE', 'ordenes' => 1]]));
    }

    public function test_avisa_el_conductor_de_fuera_y_la_cuenta_de_drivin_de_otra_persona(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $this->persona('Yanier', 'Murillo', null, $this->ditransa, $this->tugo);

        $carga = $this->subir($this->admin, $this->archivo([
            $this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000', ['Conductor' => 'YANIER ADONIS MURILLO']),
            $this->fila('A2', 'CALI SUR CROSS', 'LUISA PEREZ', '1000000', ['Conductor' => 'NADIE CONOCIDO']),
        ]));

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totales.ordenes', 2)
            ->where('analisis.advertencias', fn ($a) => collect($a)->firstWhere('tipo', 'conductores')['items'] === [['valor' => 'NADIE CONOCIDO', 'ordenes' => 1]])
            ->where('analisis.advertencias', fn ($a) => collect($a)->firstWhere('tipo', 'entregado_por')['items'] === [['valor' => 'LUISA PEREZ · cuenta de C.C. 1000000', 'ordenes' => 1]]));
    }

    public function test_el_esquema_y_el_cliente_deben_decir_la_misma_sede_y_solo_cuentan_las_empresas_con_logistica(): void
    {
        $aseos = Empresa::create(['nombre' => 'Aseos SA']);
        $exito = $this->sede('Éxito', ['codigo' => 'EXITO'], $aseos);
        $exito->sucursales()->create(['nombre' => 'Norte', 'alias_drivin' => 'EXITO NORTE', 'ciudad' => 'Cali']);

        $carga = $this->subir($this->admin, $this->archivo([
            $this->fila('E1', 'RUTA 1', 'ANA RUIZ', null, ['Nombre del Esquema' => 'Cali Sur', 'Cliente' => 'SODIMAC']),
            $this->fila('E2', 'EXITO NORTE', 'ANA RUIZ'),
        ]));

        $this->get("/cargas/{$carga->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.totalErrores', 2)
            ->where('analisis.errores.0.mensaje', 'El esquema o el plan dicen una sucursal de otra sede que el cliente corporativo: revisa la fila en Drivin.')
            ->where('analisis.errores.1.mensaje', 'No se pudo identificar la sede ni la sucursal. Elige una sede por defecto en la revisión.'));
    }

    public function test_sin_cliente_la_operacion_de_la_carga_no_decide_entre_sucursales_de_varias_sedes(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000');
        // Palmira: una sucursal de Sodimac (Ditransa) y otra de Falabella (Logística Sur). Jamundí: de TuGo y de Sodimac
        $this->sodimac->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);
        $palmiraSur = $this->falabella->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);
        $jamundiTugo = $this->tugo->sucursales()->create(['nombre' => 'Jamundí', 'alias_drivin' => 'TUGO JAMUNDI', 'ciudad' => 'Jamundí']);
        $this->sodimac->sucursales()->create(['nombre' => 'Jamundí', 'alias_drivin' => 'SODIMAC JAMUNDI', 'ciudad' => 'Jamundí']);

        $esquema = fn (string $np, string $sucursal, string $plan = 'RUTA 9', array $extra = []) => $this->fila($np, $plan, 'ANA RUIZ', '1000000', ['Nombre del Esquema' => $sucursal, ...$extra]);
        $archivo = $this->archivo([
            // Sin cliente ni un plan que lo diga: puede ser de Ditransa o de Logística Sur
            $esquema('P1', 'Palmira'),
            // El cliente decide
            $esquema('P2', 'Palmira', extra: ['Cliente' => 'FALABELLA']),
            // El plan decide, entre las sucursales del esquema
            $esquema('J1', 'Jamundí', 'TUGO JAMUNDI'),
            // Ni cliente ni plan: TuGo o Sodimac, las dos de Ditransa
            $esquema('J2', 'Jamundí'),
        ]);
        $varias = 'El esquema coincide con sucursales de varias sedes: falta el cliente corporativo en Drivin.';

        // En la carga de Ditransa, P1 y J2 son errores visibles (no se toman por ser de Ditransa); P2 es de Logística Sur
        $deDitransa = $this->subir($this->admin, $archivo, $this->ditransa);
        $this->get("/cargas/{$deDitransa->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.otraOperacion.filas', 1)
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.errores', fn ($e) => collect($e)->map(fn ($x) => [$x['campo'], $x['mensaje'], $x['valor']])->all() === [
                ['Esquema (sucursal)', $varias, 'Palmira'],
                ['Esquema (sucursal)', $varias, 'Jamundí'],
            ]));

        // En la de Logística Sur, P1 también es un error (no se toma por ser de Logística Sur); las de Jamundí no son suyas
        $deSur = $this->subir($this->admin, $this->copia($archivo), $this->sur, $this->falabella);
        $this->get("/cargas/{$deSur->id}")->assertInertia(fn (Assert $p) => $p
            ->where('analisis.otraOperacion.filas', 2)
            ->where('analisis.totales.ordenes', 1)
            ->where('analisis.errores', fn ($e) => collect($e)->pluck('mensaje')->all() === [$varias]));

        $this->post("/cargas/{$deDitransa->id}/confirmar")->assertRedirect();
        $this->post("/cargas/{$deSur->id}/confirmar")->assertRedirect();
        $this->assertSame(['J1' => $jamundiTugo->id, 'P2' => $palmiraSur->id], Orden::orderBy('codigo_orden')->pluck('sucursal_id', 'codigo_orden')->all());
    }

    public function test_un_esquema_de_varias_sedes_con_el_cliente_de_una_tercera_es_un_error(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        // Palmira es de Sodimac y de Falabella; el cliente dice TuGo, que no tiene Palmira
        $this->sodimac->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);
        $this->falabella->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);

        $carga = $this->subir($this->admin, $this->archivo([
            $this->fila('B1', 'RUTA 9', 'ANA RUIZ', '1000000', ['Nombre del Esquema' => 'Palmira', 'Cliente' => 'TUGO']),
        ]), $this->ditransa, $this->tugo, $this->caliSur);

        // No cae en TuGo en silencio (ni en la sucursal de la carga, con su aviso): el archivo se contradice
        $analisis = $this->get("/cargas/{$carga->id}")->assertOk()->inertiaProps('analisis');
        $this->assertSame([0, 0, []], [$analisis['totales']['ordenes'], $analisis['otraOperacion']['filas'], collect($analisis['advertencias'])->pluck('tipo')->all()]);
        $this->assertSame(
            [['Cliente corporativo (sede)', 'El esquema o el plan dicen una sucursal de otra sede que el cliente corporativo: revisa la fila en Drivin.', 'RUTA 9 2-10-2026']],
            collect($analisis['errores'])->map(fn ($x) => [$x['campo'], $x['mensaje'], $x['valor']])->all(),
        );
    }

    public function test_la_misma_contradiccion_en_una_fila_toda_de_otras_operaciones_solo_se_cuenta(): void
    {
        $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $this->sodimac->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);
        $this->falabella->sucursales()->create(['nombre' => 'Palmira', 'ciudad' => 'Palmira']);
        $this->sede('Olímpica', ['codigo' => 'OLIMPICA'], $this->sur);

        $carga = $this->subir($this->deTugo, $this->archivo([
            $this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000'),
            // Ni Palmira (Sodimac, Falabella) ni Olímpica son de TuGo: quien sube no la puede corregir, solo se cuenta
            $this->fila('X1', 'RUTA OLIMPICA 7', 'ALGUIEN DE OTRA', null, ['Nombre del Esquema' => 'Palmira', 'Cliente' => 'OLIMPICA']),
        ]), $this->ditransa, $this->tugo);

        $analisis = $this->get("/cargas/{$carga->id}")->assertOk()->inertiaProps('analisis');
        $this->assertSame([1, 1, []], [$analisis['totales']['ordenes'], $analisis['otraOperacion']['filas'], $analisis['errores']]);
    }

    public function test_quien_trabaja_en_dos_empresas_entra_en_cada_operacion_con_lo_suyo(): void
    {
        $ana = $this->persona('Ana', 'Ruiz', '1000000', $this->ditransa, $this->tugo);
        $ana->asignaciones()->create(['empresa_id' => $this->sur->id, 'sede_id' => $this->falabella->id, 'fecha_inicio' => '2026-01-01', 'duracion' => 'indefinida'])->lineas()->sync([$this->logistica]);
        $filas = [$this->fila('A1', 'CALI SUR CROSS', 'ANA RUIZ', '1000000'), $this->fila('F1', 'FALABELLA YUMBO', 'ANA RUIZ', '1000000')];

        // En la carga de TuGo, solo su orden de TuGo; la de Falabella es de otra operación
        $deTugo = $this->subir($this->deTugo, $this->archivo($filas, 'tugo.xlsx'), $this->ditransa, $this->tugo);
        $this->get("/cargas/{$deTugo->id}")->assertInertia(fn (Assert $p) => $p->where('analisis.totales.ordenes', 1)->where('analisis.otraOperacion.filas', 1)->has('analisis.fueraDeOperacion', 0));
        $this->post("/cargas/{$deTugo->id}/confirmar")->assertRedirect();

        // La de Falabella entra en la carga de su operación, en su sede
        $deFalabella = $this->subir($this->admin, $this->archivo($filas, 'falabella.xlsx'), $this->sur, $this->falabella);
        $this->post("/cargas/{$deFalabella->id}/confirmar")->assertRedirect();
        $this->assertSame([$this->tugo->id, $this->falabella->id], [Orden::firstWhere('codigo_orden', 'A1')->sede_id, Orden::firstWhere('codigo_orden', 'F1')->sede_id]);
        $this->assertSame(2, Orden::where('auxiliar_id', $ana->id)->count());

        // Cada coordinador anula solo lo suyo
        $this->actingAs($this->deTugo)->post("/cargas/{$deFalabella->id}/anular")->assertForbidden();
        $this->post("/cargas/{$deTugo->id}/anular")->assertRedirect();
        $this->assertSame(['F1'], Orden::pluck('codigo_orden')->all());
    }
}
