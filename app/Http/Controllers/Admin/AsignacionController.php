<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AsignacionRequest;
use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Support\Retiro;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Asignaciones: dónde presta el servicio cada persona (una o varias empresas, con su sede y su sucursal), qué
 * líneas hace allí y por cuánto tiempo. Va aparte de la creación de usuarios; quien asigna solo ve y asigna dentro
 * de lo que su rol le deja ver.
 */
class AsignacionController extends Controller
{
    /** Cuántas cédulas puede buscar cada quien por minuto (ver vincular). */
    private const BUSQUEDAS_POR_MINUTO = 10;

    public function index(Request $request): Response
    {
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'empresa' => ['nullable', 'integer'],
            'linea' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['vigentes', 'programadas', 'terminan', 'terminadas', 'sin'])],
            'usuario' => ['nullable', 'integer'],
        ]);
        $yo = $request->user();
        $estado = $filtros['estado'] ?? '';
        $limites = $this->limites($yo);
        // Una empresa fuera de lo que ve no se filtra: diría quién de los suyos trabaja también allí (como en Usuarios)
        if (isset($filtros['empresa']) && ! $yo->sinLimites() && ! collect($limites['empresas'])->contains('id', (int) $filtros['empresa'])) {
            unset($filtros['empresa']);
        }

        // Las de la lista: las actuales (vigentes y programadas) o las del estado elegido, con los filtros
        // (recibe una consulta o la relación de cada persona)
        $deLaLista = fn ($q) => $q
            ->tap(fn (Builder $a) => match ($estado) {
                'vigentes' => $a->vigentes(),
                'programadas' => $a->programadas(),
                'terminan' => $a->terminanPronto(),
                'terminadas' => $a->terminadas(),
                default => $a->actuales(),
            })
            ->when($filtros['empresa'] ?? null, fn (Builder $a, int $id) => $a->where('asignaciones.empresa_id', $id))
            ->when($filtros['linea'] ?? null, fn (Builder $a, int $id) => $a->whereHas('lineas', fn ($l) => $l->whereKey($id)));
        $actuales = fn (Builder $q) => $q->actuales();

        $personas = User::query()
            ->alcanceDe($yo)
            ->with('rolUsuario:id,nombre,clave,permisos,alcance')
            ->when($filtros['q'] ?? null, function (Builder $q, string $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('cedula', 'like', $like));
            })
            ->when($filtros['usuario'] ?? null, fn (Builder $q, int $id) => $q->whereKey($id))
            ->when(
                $estado === 'sin',
                // Personas activas que hoy no tienen dónde prestar el servicio (el mismo criterio del aviso del inicio)
                fn (Builder $q) => $q->sinAsignacion(),
                // Solo por las asignaciones que ve: nadie aparece por lo que tiene en otra operación
                fn (Builder $q) => $q->when(! ($filtros['usuario'] ?? null), fn ($p) => $p->whereHas('asignaciones', fn (Builder $a) => $deLaLista($a)->queVe($yo))),
            )
            ->with(['asignaciones' => fn ($q) => $deLaLista($q)
                ->with(['lineas:id,slug,nombre,icono,orden', 'empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre'])
                ->orderBy('fecha_inicio')])
            ->orderByDesc('activo')
            ->orderBy('primer_apellido')
            ->orderBy('nombres')
            ->paginate(12)
            ->withQueryString()
            ->through(fn (User $u) => [
                'id' => $u->id,
                'nombre' => $u->name,
                'cargo' => $u->cargoGeneral(),
                'rol' => $u->nombreRol(),
                // Si su rol gestiona según sus asignaciones (para explicar la función en cada lugar)
                'alcance' => $u->alcance(),
                'activo' => $u->activo,
                // La foto la entrega la administración de usuarios: solo con ese permiso
                'foto' => $u->foto_path && $yo->puede('usuarios.ver') ? route('usuarios.foto', ['usuario' => $u->id]) : null,
                // A quién puede asignar: a quien cubre y nunca a sí mismo (salvo quien lo ve todo)
                'asignable' => $u->activo && $yo->cubreA($u) && (! $u->is($yo) || $yo->sinLimites()) && $yo->puede('asignaciones.crear'),
                // Solo las asignaciones que caben en lo que ve quien mira
                'asignaciones' => $u->asignaciones
                    ->filter(fn (Asignacion $a) => $yo->sinLimites() || $yo->veAsignacion($a))
                    ->values()
                    ->map(fn (Asignacion $a) => $this->fila($a, $yo, $yo->cubreA($u) && (! $u->is($yo) || $yo->sinLimites()))),
            ]);

        // Resumen de lo que ve: vigentes, programadas, las que terminan en una semana y quién no tiene asignación
        $visibles = Asignacion::query()
            ->whereIn('user_id', User::query()->alcanceDe($yo)->select('users.id'))
            ->tap($actuales)
            ->with('lineas:id')
            ->get(['id', 'user_id', 'empresa_id', 'sede_id', 'sucursal_id', 'fecha_inicio', 'fecha_fin'])
            ->filter(fn (Asignacion $a) => $yo->sinLimites() || $yo->veAsignacion($a));

        return Inertia::render('asignaciones/index', [
            'personas' => $personas,
            'filtros' => [
                'q' => $filtros['q'] ?? '',
                'empresa' => (string) ($filtros['empresa'] ?? ''),
                'linea' => (string) ($filtros['linea'] ?? ''),
                'estado' => $estado,
                'usuario' => (string) ($filtros['usuario'] ?? ''),
            ],
            'resumen' => [
                'vigentes' => $visibles->filter(fn (Asignacion $a) => $a->estado() === 'vigente')->count(),
                'programadas' => $visibles->filter(fn (Asignacion $a) => $a->estado() === 'programada')->count(),
                'terminanPronto' => $visibles->filter(fn (Asignacion $a) => $a->estado() === 'vigente' && $a->fecha_fin && $a->fecha_fin->lte(today()->addDays(7)))->count(),
                'sinAsignacion' => User::query()->alcanceDe($yo)->sinAsignacion()->count(),
            ],
            // Para el formulario: solo lo que quien asigna puede elegir
            'opciones' => [
                // Con sus asignaciones actuales cargadas de una vez: a quién cubre y con qué función arranca se leen en ellas
                'personas' => User::query()->alcanceDe($yo)->where('activo', true)->with(['rolUsuario:id,nombre,clave,permisos,alcance', ...User::CON_ACTUALES])
                    ->orderBy('primer_apellido')->orderBy('nombres')->get()
                    ->filter(fn (User $u) => $yo->cubreA($u) && (! $u->is($yo) || $yo->sinLimites()))
                    ->values()
                    ->map(fn (User $u) => [
                        'id' => $u->id, 'nombre' => $u->name, 'detalle' => $u->cargoGeneral(), 'rol' => $u->nombreRol(), 'alcance' => $u->alcance(),
                        // La función con que arranca una asignación nueva: quien también trabaja donde quien asigna no
                        // gestiona, en «Solo trabaja aquí» (lo mismo que el servidor pone si el formulario no la envía).
                        // Es User::gestionaAlAsignarla sin volver a revisar cubreA, que el filtro de arriba ya garantizó
                        'gestiona' => ! $u->trabajaDondeNoGestiona($yo),
                    ]),
                'empresas' => $limites['empresas'],
                'sedes' => $limites['sedes'],
                'sucursales' => $limites['sucursales'],
                'lineas' => $limites['lineas'],
                'sinEmpresa' => $limites['sinEmpresa'],
                'duraciones' => collect(Asignacion::DURACIONES)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values(),
            ],
            // Filtros: las empresas y líneas que ve
            'empresasFiltro' => collect($limites['empresas'])->map(fn ($e) => ['id' => $e['id'], 'nombre' => $e['nombre']]),
            // Recién encontrada por su cédula (ver vincular): el formulario se abre con ella para confirmarla
            'vinculo' => session('vinculo'),
        ]);
    }

    /**
     * Busca por su cédula exacta a una persona ya registrada que quien asigna no ve (trabaja en otra operación), para
     * sumarla a la suya sin registrarla otra vez. Solo devuelve su nombre, para confirmar que es ella: nada de dónde
     * trabaja ni de sus datos. Cada búsqueda queda en la bitácora y hay un tope por minuto, para que no sirva para
     * recorrer cédulas.
     */
    public function vincular(Request $request): RedirectResponse
    {
        $yo = $request->user();
        $cedula = preg_replace('/[\s.,-]/', '', (string) $request->input('cedula'));
        $error = fn (string $mensaje) => back()->withErrors(['vincular_cedula' => $mensaje]);
        if (! preg_match('/^\d{5,12}$/', $cedula)) {
            return $error('Escribe solo los números de la cédula (entre 5 y 12).');
        }

        $clave = "vincular-cedula:{$yo->id}";
        if (RateLimiter::tooManyAttempts($clave, self::BUSQUEDAS_POR_MINUTO)) {
            return $error('Hiciste muchas búsquedas seguidas: espera un minuto y vuelve a intentarlo.');
        }
        RateLimiter::hit($clave, 60);

        $persona = User::with('rolUsuario')->where('cedula', $cedula)->first();
        Bitacora::registrar('busqueda_por_cedula', $persona ?? $yo, ['cedula' => $cedula, 'encontrada' => $persona !== null]);

        return match (true) {
            $persona === null => $error('No hay nadie registrado con esta cédula. Si es una persona nueva, regístrala en Usuarios.'),
            $persona->is($yo) => $error('Es tu propia cédula: tus asignaciones las cambia otra persona.'),
            ! $persona->activo => $error('Esta persona está inactiva: quien gestiona sus operaciones debe activarla antes.'),
            ! $yo->puedeVincular($persona) => $error('Esta persona tiene más acceso que tu rol: no puedes asignarla.'),
            default => self::ofrecerVinculo($persona),
        };
    }

    /**
     * Lleva a Asignaciones con el formulario abierto para asignar a esta persona en la operación de quien asigna (la
     * encontró por su cédula o volvió a registrarla). Desde ese momento, en esta sesión, puede crearle asignaciones
     * en sus lugares aunque no la vea (AsignacionRequest lo revisa); lo demás de ella sigue sin verlo. Va su nombre,
     * para confirmar que es ella, y su rol, para explicar la función que tendrá: arranca en «Solo trabaja aquí» (ver
     * User::gestionaAlAsignarla). Nada de dónde trabaja.
     */
    public static function ofrecerVinculo(User $persona): RedirectResponse
    {
        session()->put('asignaciones.vinculables', array_values(array_unique([...(array) session('asignaciones.vinculables', []), $persona->id])));
        // Desde la misma lista, vuelve a ella con sus filtros; desde Usuarios, a la lista completa
        $destino = str_starts_with(url()->previous(), route('asignaciones.index')) ? back() : to_route('asignaciones.index');

        return $destino->with('vinculo', ['id' => $persona->id, 'nombre' => $persona->name, 'rol' => $persona->nombreRol(), 'alcance' => $persona->alcance()]);
    }

    public function store(AsignacionRequest $request): RedirectResponse
    {
        $persona = $request->persona();
        // La suma a su operación tras encontrarla por su cédula (no la veía): queda dicho en la bitácora
        $porCedula = ! $request->user()->cubreA($persona) && $request->vinculada();
        $aviso = DB::transaction(function () use ($request, $persona, $porCedula) {
            $aviso = $this->bloquearYRevisar($request);
            $asignacion = Asignacion::create([...$request->datos(), 'user_id' => $persona->id, 'creada_por' => $request->user()->id]);
            $asignacion->lineas()->sync($request->lineas());
            $this->empresaRecibe($asignacion, $request->lineas());
            Bitacora::registrar('creada', $asignacion, [...$asignacion->paraBitacora(), ...($porCedula ? ['por_cedula' => true] : [])]);

            return $aviso;
        });

        return back()->with('success', trim("{$persona->name} quedó asignado. Ya aparece en su carnet mientras la asignación esté vigente. {$aviso}"));
    }

    /**
     * Guarda los cambios. Las líneas que quien edita no gestiona siguen en la asignación tal cual (ver
     * AsignacionRequest). Si la asignación ya empezó y cambia de lugar, es un traslado.
     */
    public function update(AsignacionRequest $request, Asignacion $asignacion): RedirectResponse
    {
        if ($request->esTraslado()) {
            return $this->trasladar($request, $asignacion);
        }

        $aviso = DB::transaction(function () use ($request, $asignacion) {
            $aviso = $this->bloquearYRevisar($request);
            $antes = $asignacion->paraBitacora();
            $asignacion->update($request->datos());
            $asignacion->lineas()->sync([...$request->lineas(), ...$request->ajenas()]);
            $this->empresaRecibe($asignacion, $request->lineas());

            // Con su lugar de ahora (la empresa, sede y sucursal leídas antes pueden ser las de antes)
            $despues = $asignacion->refresh()->paraBitacora();
            $cambios = collect($despues)->filter(fn ($valor, $campo) => $valor !== $antes[$campo])
                ->map(fn ($valor, $campo) => ['antes' => $antes[$campo], 'despues' => $valor]);
            if ($cambios->isNotEmpty()) {
                Bitacora::registrar('editada', $asignacion, ['persona' => $antes['persona'], ...$cambios->all(), 'motivo' => $request->input('motivo')]);
            }

            return $aviso;
        });

        return back()->with('success', trim("Cambios guardados en la asignación de {$asignacion->usuario->name}. {$aviso}"));
    }

    /**
     * Traslado: la persona deja de trabajar en el lugar de la asignación y desde una fecha trabaja en otro. La historia
     * queda como fue: la asignación termina la víspera y empieza una nueva en el lugar nuevo, con el fin que tenía.
     * Lo que gestiona otra persona (sus líneas) sigue en el lugar de antes. Todo o nada: si algo falla, sigue como estaba.
     */
    private function trasladar(AsignacionRequest $request, Asignacion $asignacion): RedirectResponse
    {
        $persona = $asignacion->usuario;
        $desde = $request->inicio();
        $origen = $asignacion->lugar();

        [$nueva, $aviso] = DB::transaction(function () use ($request, $asignacion, $persona, $desde) {
            $aviso = $this->bloquearYRevisar($request);
            // Los datos de la nueva, antes de partir la actual: su fin es el que tenía la actual
            $datos = $request->datos();
            $sigue = Retiro::partir($asignacion, $desde, $request->ajenas());
            $nueva = Asignacion::create([...$datos, 'user_id' => $persona->id, 'creada_por' => $request->user()->id]);
            $nueva->lineas()->sync($request->lineas());
            $this->empresaRecibe($nueva, $request->lineas());

            // Con una fecha pasada cambia lo que ya pasó: el motivo queda aquí (AsignacionRequest lo pide)
            Bitacora::registrar('trasladada', $asignacion, [
                'persona' => $persona->name, 'de' => $asignacion->lugar(), 'a' => $nueva->lugar(), 'desde' => $desde->toDateString(),
                'nueva' => $nueva->id, 'siguen_en_el_lugar' => $sigue?->id, 'motivo' => $request->input('motivo'),
            ]);
            Bitacora::registrar('creada', $nueva, [...$nueva->paraBitacora(), 'trasladada_de' => $asignacion->id]);

            return [$nueva, $aviso];
        });

        $cuando = $desde->isSameDay(today()) ? 'Desde hoy' : 'Desde el '.$desde->locale('es')->isoFormat('D [de] MMMM');

        return back()->with('success', trim("{$persona->name} quedó trasladado: {$cuando} trabaja en {$nueva->lugar()}. Su asignación en {$origen} queda en su historial. {$aviso}"));
    }

    /**
     * Termina una asignación: queda hasta ayer. Si aún no empezaba (o empezó hoy), se quita: nunca llegó a aplicar.
     * Si tiene líneas que quien la termina no gestiona, esas siguen: solo salen las suyas (ver Retiro::terminarLoSuyo).
     */
    public function terminar(Request $request, Asignacion $asignacion): RedirectResponse
    {
        $yo = $request->user();
        $persona = $asignacion->usuario;
        if (($persona->is($yo) && ! $yo->sinLimites()) || ! $yo->cubreA($persona) || ! $yo->veAsignacion($asignacion->load('lineas'))) {
            return back()->with('error', 'No puedes terminar esta asignación: está fuera de lo que tu rol te deja cambiar.');
        }
        if ($asignacion->estado() === 'terminada') {
            return back()->with('error', 'Esta asignación ya había terminado.');
        }

        $hecho = DB::transaction(fn () => Retiro::terminarLoSuyo($asignacion, $yo));
        $siguen = $hecho['ajenas']->map(fn (LineaServicio $l) => "«{$l->nombre}»")->implode(', ');

        return back()->with('success', match ($hecho['accion']) {
            'solo_sus_lineas' => "Tus líneas salieron de la asignación de {$persona->name} en {$asignacion->lugar()}. {$siguen} sigue como estaba: la gestiona otra persona.",
            'quitada' => "Se quitó la asignación de {$persona->name} en {$asignacion->lugar()}: aún no había empezado.",
            default => "La asignación de {$persona->name} en {$asignacion->lugar()} terminó: ya no aparece en su carnet.",
        });
    }

    /**
     * Elimina una asignación hecha por error: una que aún no empieza o una creada hoy. La que ya corrió se termina, para
     * que su historia siga contando (la programación y los análisis de Drivin de esos días la tienen en cuenta).
     */
    public function destroy(Request $request, Asignacion $asignacion): RedirectResponse
    {
        $yo = $request->user();
        $persona = $asignacion->usuario;
        if (($persona->is($yo) && ! $yo->sinLimites()) || ! $yo->cubreA($persona) || ! $yo->veAsignacion($asignacion->load('lineas'))) {
            return back()->with('error', 'No puedes eliminar esta asignación: está fuera de lo que tu rol te deja cambiar.');
        }
        if (($ajenas = $asignacion->lineasFueraDe($yo))->isNotEmpty()) {
            return back()->with('error', "La asignación de {$persona->name} en {$asignacion->lugar()} también tiene «{$ajenas->pluck('nombre')->implode('», «')}», que gestiona otra persona: termínala para quitar solo tus líneas.");
        }
        if (! $asignacion->eliminable()) {
            return back()->with('error', "La asignación de {$persona->name} en {$asignacion->lugar()} ya corrió: termínala en vez de eliminarla, para que su historia se conserve.");
        }

        return $this->eliminarRegistro($asignacion, "la asignación de {$persona->name} en {$asignacion->lugar()}", detalle: $asignacion->paraBitacora());
    }

    /**
     * Bloquea a la persona mientras se guarda y revisa otra vez que la asignación no repita otra: dos envíos seguidos
     * (un doble clic, dos pestañas) no crean dos iguales. Devuelve el aviso si queda anidada en otra.
     */
    private function bloquearYRevisar(AsignacionRequest $request): ?string
    {
        User::query()->whereKey($request->persona()->id)->lockForUpdate()->first();
        $request->validarSinRepetir();

        return $request->anidada();
    }

    /** Si la empresa aún no recibía alguna de las líneas asignadas, desde ahora la recibe (y aparece en su tablero). */
    private function empresaRecibe(Asignacion $asignacion, array $lineas): void
    {
        $asignacion->empresa?->lineas()->syncWithoutDetaching($lineas);
    }

    /** @return array<string, mixed> */
    private function fila(Asignacion $a, User $yo, bool $editable): array
    {
        return [
            'id' => $a->id,
            'empresaId' => $a->empresa_id,
            'empresa' => $a->empresa?->nombre,
            'sedeId' => $a->sede_id,
            'sede' => $a->sede?->nombre,
            'sucursalId' => $a->sucursal_id,
            'sucursal' => $a->sucursal?->nombre,
            // Su cargo aquí (vacío: el de la persona) y si gestiona según su rol o solo trabaja aquí
            'cargo' => $a->cargo,
            'gestiona' => $a->gestionaAqui(),
            'lineas' => $a->lineas->map(fn (LineaServicio $l) => ['id' => $l->id, 'slug' => $l->slug, 'nombre' => $l->nombre, 'icono' => $l->icono]),
            // Las que quien mira no gestiona: las ve, pero no las cambia (siguen como están)
            'ajenas' => $editable ? $a->lineasFueraDe($yo)->pluck('id') : [],
            'fechaInicio' => $a->fecha_inicio->toDateString(),
            'fechaFin' => $a->fecha_fin?->toDateString(),
            'duracion' => $a->duracion,
            'cantidad' => $a->duracion_cantidad,
            'duracionTexto' => $a->textoDuracion(),
            'estado' => $a->estado(),
            // Ya empezó: su lugar no se edita (se traslada) y terminarla la deja hasta ayer; si no, se quita
            'empezada' => $a->empezada(),
            'eliminable' => $a->eliminable(),
            'editable' => $editable,
        ];
    }

    /**
     * Lo que quien asigna puede elegir: las empresas (con sus líneas), sedes y sucursales de lo que ve, las líneas en
     * las que trabaja (o todas) y si puede asignar sin empresa (a toda una línea).
     *
     * @return array{empresas: array, sedes: array, sucursales: array, lineas: array, sinEmpresa: bool}
     */
    private function limites(User $yo): array
    {
        // Solo las líneas en las que gestiona algún lugar: en una donde solo trabaja no asigna a nadie
        $lineas = $yo->lineasQueGestiona(['id', 'slug', 'nombre', 'icono', 'activa']);
        $alcance = $yo->alcanceEn();

        $empresas = Empresa::with('lineas:id')->orderBy('nombre')->get(['id', 'nombre', 'activo'])
            ->filter(fn (Empresa $e) => $alcance->todo || in_array($e->id, $alcance->empresas(), true) || $lineas->contains(fn ($l) => $yo->alcanceEn($l)->todo));
        $sedes = Sede::whereIn('empresa_id', $empresas->pluck('id'))->orderBy('nombre')->get(['id', 'nombre', 'empresa_id', 'activo'])
            ->filter(fn (Sede $s) => $yo->sinLimites() || $lineas->contains(fn ($l) => $yo->alcanceEn($l)->incluye($s->empresa_id, $s->id)) || $alcance->incluye($s->empresa_id, $s->id));
        $sucursales = Sucursal::orderBy('nombre')->get(['id', 'nombre', 'ciudad', 'sede_id', 'activo'])
            ->filter(fn (Sucursal $s) => $s->sede_id === null || $sedes->contains('id', $s->sede_id));

        return [
            'empresas' => $empresas->values()->map(fn (Empresa $e) => ['id' => $e->id, 'nombre' => $e->nombre, 'activo' => $e->activo, 'lineas' => $e->lineas->pluck('id')])->all(),
            'sedes' => $sedes->values()->map(fn (Sede $s) => ['id' => $s->id, 'nombre' => $s->nombre, 'empresaId' => $s->empresa_id, 'activo' => $s->activo])->all(),
            'sucursales' => $sucursales->values()->map(fn (Sucursal $s) => ['id' => $s->id, 'nombre' => $s->nombre, 'ciudad' => $s->ciudad, 'sedeId' => $s->sede_id, 'activo' => $s->activo])->all(),
            'lineas' => $lineas->map(fn (LineaServicio $l) => ['id' => $l->id, 'slug' => $l->slug, 'nombre' => $l->nombre, 'icono' => $l->icono, 'activa' => $l->activa])->all(),
            'sinEmpresa' => $yo->sinLimites() || $lineas->contains(fn ($l) => $yo->alcanceEn($l)->todo),
        ];
    }
}
