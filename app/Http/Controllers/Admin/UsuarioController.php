<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UsuarioRequest;
use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\Empresa;
use App\Models\LineaServicio;
use App\Models\RolUsuario;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Services\Carnet;
use App\Support\Permisos;
use App\Support\Retiro;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class UsuarioController extends Controller
{
    public function index(Request $request): Response
    {
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'rol' => ['nullable', 'integer'],
            'estado' => ['nullable', Rule::in(['activos', 'inactivos'])],
            // "codigo": con acceso, pero aún sin crear su contraseña (para entregarles su código inicial)
            'acceso' => ['nullable', Rule::in(['con', 'sin', 'codigo'])],
            'empresa' => ['nullable', 'integer'],
            'sede' => ['nullable', 'integer'],
            'sucursal' => ['nullable', 'integer'],
            'linea' => ['nullable', 'integer'],
        ]);

        $yo = $request->user();
        // Las líneas por las que filtra: las que gestiona (todas, si lo ve todo)
        $lineas = $yo->lineasQueGestiona(['id', 'slug', 'nombre']);
        // Un lugar o una línea fuera de lo que ve no se filtra ni se nombra: diría qué otras empresas hay y quién de los
        // suyos trabaja también allí o hace otra línea
        $filtros = $this->lugaresQueVe($filtros, $yo);
        if (isset($filtros['linea']) && ! $yo->sinLimites() && ! $lineas->contains('id', (int) $filtros['linea'])) {
            unset($filtros['linea']);
        }
        // Filtros desde los conteos de empresas, sedes, sucursales y líneas: quien tiene ahí una asignación vigente que
        // quien mira ve (lo que hace en otra operación no cuenta: lo delataría)
        $vigenteQueVe = fn (Builder $q, Closure $donde) => $q->whereHas('asignacionesVigentes', fn (Builder $a) => $donde($a->queVe($yo)));

        $usuarios = User::query()
            ->alcanceDe($yo)
            ->with([
                'rolUsuario:id,nombre,clave,permisos,alcance,base,nivel',
                // Dónde presta el servicio y si trabaja también donde quien mira no gestiona (se leen en cada fila)
                ...User::CON_VIGENTES,
                ...User::CON_ACTUALES,
            ])
            ->when($filtros['q'] ?? null, function (Builder $q, string $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('cedula', 'like', $like));
            })
            ->when($filtros['rol'] ?? null, fn (Builder $q, int|string $rol) => $q->where('rol_id', (int) $rol))
            ->when($filtros['estado'] ?? null, fn (Builder $q, string $estado) => $q->where('activo', $estado === 'activos'))
            ->when($filtros['acceso'] ?? null, fn (Builder $q, string $acceso) => $acceso === 'codigo'
                ? $q->where('acceso', true)->where('debe_cambiar_contrasena', true)
                : $q->where('acceso', $acceso === 'con'))
            ->when($filtros['empresa'] ?? null, fn (Builder $q, int $id) => $vigenteQueVe($q, fn (Builder $a) => $a->where('asignaciones.empresa_id', $id)))
            // Desde una sede o sucursal: quienes trabajan ahí, también por estar asignados a toda la empresa o la sede
            ->when($filtros['sede'] ?? null, fn (Builder $q, int $id) => $vigenteQueVe($q, fn (Builder $a) => $a
                ->cubrenSede($id, Sede::withTrashed()->whereKey($id)->value('empresa_id'))))
            ->when($filtros['sucursal'] ?? null, function (Builder $q, int $id) use ($vigenteQueVe) {
                $sede = Sucursal::withTrashed()->whereKey($id)->value('sede_id');
                $empresa = $sede ? Sede::withTrashed()->whereKey($sede)->value('empresa_id') : null;
                $vigenteQueVe($q, fn (Builder $a) => $a->cubrenSucursal($id, $sede, $empresa));
            })
            ->when($filtros['linea'] ?? null, fn (Builder $q, int $id) => $vigenteQueVe($q, fn (Builder $a) => $a->whereHas('lineas', fn ($l) => $l->whereKey($id))))
            ->orderByDesc('activo')
            ->orderBy('primer_apellido')
            ->orderBy('segundo_apellido')
            ->orderBy('nombres')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $u) => $this->fila($u, $yo));

        return Inertia::render('usuarios/index', [
            'usuarios' => $usuarios,
            'total' => User::query()->alcanceDe($yo)->count(),
            'filtros' => [
                'q' => $filtros['q'] ?? '',
                'rol' => (string) ($filtros['rol'] ?? ''),
                'estado' => $filtros['estado'] ?? '',
                'acceso' => $filtros['acceso'] ?? '',
                'empresa' => (string) ($filtros['empresa'] ?? ''),
                'sede' => (string) ($filtros['sede'] ?? ''),
                'sucursal' => (string) ($filtros['sucursal'] ?? ''),
                'linea' => (string) ($filtros['linea'] ?? ''),
            ],
            // Empresa, sede y sucursal llegan desde los conteos de sus páginas: se muestran como filtro quitable
            'contexto' => [
                'empresa' => isset($filtros['empresa']) ? Empresa::withTrashed()->whereKey($filtros['empresa'])->value('nombre') : null,
                'sede' => isset($filtros['sede']) ? Sede::withTrashed()->whereKey($filtros['sede'])->value('nombre') : null,
                'sucursal' => isset($filtros['sucursal']) ? Sucursal::withTrashed()->whereKey($filtros['sucursal'])->value('nombre') : null,
                'linea' => isset($filtros['linea']) ? LineaServicio::whereKey($filtros['linea'])->value('nombre') : null,
            ],
            // Roles de la empresa con lo que permite cada uno; solo se asignan los que el propio rol cubre
            'roles' => RolUsuario::orderBy('nombre')->get()->map(fn (RolUsuario $r) => [
                'id' => $r->id,
                'nombre' => $r->nombre,
                'resumen' => $r->resumen(),
                'alcance' => Permisos::alcances()[$r->alcance] ?? '',
                'asignable' => (bool) $yo->rolUsuario?->cubre($r),
                'activo' => $r->activo,
            ]),
            'lineas' => $lineas,
        ]);
    }

    /** Una persona de la lista, con lo que quien mira puede hacer con ella. */
    private function fila(User $u, User $yo): array
    {
        // Solo se edita o desactiva a quien tiene, como mucho, los mismos permisos que uno
        $editable = $yo->cubreA($u);
        // Trabaja también donde quien mira no gestiona: no la desactiva ni la elimina para todos (solo termina lo suyo)
        // ni le cambia el rol, el acceso, el correo, la cédula ni la contraseña. No se dice dónde
        $parcial = $editable && $u->trabajaDondeNoGestiona($yo);

        return [
            'id' => $u->id,
            'nombre' => $u->name,
            'nombres' => $u->nombres,
            'primerApellido' => $u->primer_apellido,
            'segundoApellido' => $u->segundo_apellido,
            'cedula' => $u->cedula,
            'cargo' => $u->cargo,
            'rh' => $u->rh,
            'eps' => $u->eps,
            'arlEntidad' => $u->arl_entidad,
            'email' => $u->email,
            'acceso' => $u->acceso,
            'tieneContrasena' => filled($u->password),
            // Aún no crea su contraseña: entra con su código inicial, que solo ve quien puede editarlo para entregárselo
            // (y no quien gestiona solo una parte de lo suyo: con el código entraría a su cuenta)
            'contrasenaInicial' => $u->acceso && $u->debe_cambiar_contrasena,
            'codigoInicial' => $u->acceso && $u->debe_cambiar_contrasena && $u->codigo_inicial && $yo->puede('usuarios.editar') && $editable && ! $parcial
                ? User::formatoCodigo($u->codigo_inicial)
                : null,
            'telefono' => $u->telefono,
            'ciudad' => $u->ciudad,
            'fechaNacimiento' => $u->fecha_nacimiento?->toDateString(),
            'fechaIngreso' => $u->fecha_ingreso?->toDateString(),
            // Su rol dentro de la empresa
            'rolId' => $u->rol_id,
            'rolNombre' => $u->nombreRol(),
            'todasLasLineas' => $u->rolPermite(Permisos::TODAS_LAS_LINEAS),
            // Dónde presta el servicio hoy (sus asignaciones vigentes que quien mira alcanza a ver) y, si allí tiene otro
            // cargo que el suyo, cuál
            'asignaciones' => $u->vigentes()
                ->filter(fn (Asignacion $a) => $yo->sinLimites() || $yo->veAsignacion($a))
                ->values()
                ->map(fn (Asignacion $a) => [
                    'lugar' => $a->lugar(),
                    'lineas' => $a->lineas->pluck('nombre'),
                    'cargo' => ($cargo = $a->cargoEfectivo($u)) !== $u->cargoGeneral() ? $cargo : null,
                ]),
            'foto' => $this->direccionFoto($u),
            'arl' => $this->direccionArl($u),
            'arlEsPdf' => Carnet::esPdf($u->arl_path),
            'activo' => $u->activo,
            'ultimoAcceso' => $u->ultimo_acceso_en?->toIso8601String(),
            'esUsted' => $u->is($yo),
            'editable' => $editable,
            'otrasOperaciones' => $parcial,
        ];
    }

    /**
     * Los filtros de empresa, sede y sucursal que caben en lo que ve quien mira (llegan desde los conteos de sus
     * páginas). Uno de otro lugar se ignora: con él vería el nombre de otra empresa y quién de los suyos trabaja allí.
     */
    private function lugaresQueVe(array $filtros, User $yo): array
    {
        if ($yo->sinLimites()) {
            return $filtros;
        }

        $alcance = $yo->alcanceEn();
        if ($alcance->todo) {
            return $filtros;
        }
        // Algún lugar suyo toca el filtrado: la misma empresa y, si los fija, la misma sede o sucursal
        $toca = fn (?int $empresa, ?int $sede = null, ?int $sucursal = null) => collect($alcance->lugares)->contains(fn ($l) => $l['empresa'] === $empresa
            && ($sede === null || $l['sede'] === null || $l['sede'] === $sede)
            && ($sucursal === null || $l['sucursal'] === null || $l['sucursal'] === $sucursal));

        if (isset($filtros['empresa']) && ! $toca((int) $filtros['empresa'])) {
            unset($filtros['empresa']);
        }
        if (isset($filtros['sede'])) {
            $sede = Sede::withTrashed()->find($filtros['sede'], ['id', 'empresa_id']);
            if (! $sede || ! $toca($sede->empresa_id, $sede->id)) {
                unset($filtros['sede']);
            }
        }
        if (isset($filtros['sucursal'])) {
            $sucursal = Sucursal::withTrashed()->find($filtros['sucursal'], ['id', 'sede_id']);
            $sede = $sucursal?->sede_id ? Sede::withTrashed()->find($sucursal->sede_id, ['id', 'empresa_id']) : null;
            if (! $sede || ! $toca($sede->empresa_id, $sede->id, $sucursal->id)) {
                unset($filtros['sucursal']);
            }
        }

        return $filtros;
    }

    public function store(UsuarioRequest $request): RedirectResponse
    {
        $yo = $request->user();
        $eliminada = $request->eliminada();
        // Reingreso: la cédula es de alguien que se eliminó y vuelve esa misma persona (ver User::reincorporar)
        $usuario = $this->sinRepetir($request->datos(), fn (array $datos) => $eliminada
            ? $eliminada->reincorporar($datos)
            : User::create([...$datos, 'activo' => true]));
        // Lo crea el administrador: el correo ya se da por verificado
        if ($usuario->email) {
            $usuario->markEmailAsVerified();
        }
        $this->guardarArchivos($request, $usuario);
        $codigo = $this->avisoCodigo($usuario);
        $registrada = $eliminada
            ? "{$usuario->name} vuelve: ya había estado registrada, así que se recuperó con su historial (entregas, programación y seguimiento) en vez de crear otra.{$codigo}"
            : "Persona registrada: {$usuario->name}.{$codigo}";

        // Lo siguiente es decir dónde presta el servicio: se abre Asignaciones con la persona elegida. Si vuelve y su
        // última asignación fue en otra operación, se suma a la de quien la registra, como al buscarla por su cédula
        if ($yo->puede('asignaciones.crear') && $yo->cubreA($usuario)) {
            return to_route('asignaciones.index', ['usuario' => $usuario->id, 'nueva' => 1])
                ->with('success', "{$registrada} Ahora elige dónde presta el servicio y qué líneas hace.");
        }
        if ($eliminada && $yo->puede('asignaciones.crear') && $yo->puedeVincular($usuario)) {
            return AsignacionController::ofrecerVinculo($usuario)->with('success', "{$registrada} Ahora elige dónde presta el servicio en tu operación.");
        }

        return back()->with('success', match (true) {
            (bool) $eliminada => $registrada,
            $usuario->acceso => "Usuario creado: {$usuario->name} ya puede ingresar.{$codigo}",
            default => "Persona registrada: {$usuario->name}, con su carnet y sin acceso a la plataforma.",
        });
    }

    /**
     * Guarda sin repetir la cédula ni el correo de otra persona. UsuarioRequest ya lo revisó, pero dos registros
     * simultáneos con el mismo dato pasan los dos la revisión y el segundo choca con el índice único: ese choque se
     * responde con el mismo aviso de la revisión, no con una falla.
     *
     * @template T
     *
     * @param  array<string, mixed>  $datos
     * @param  callable(array<string, mixed>): T  $guardar
     * @return T
     */
    private function sinRepetir(array $datos, callable $guardar, ?User $usuario = null): mixed
    {
        try {
            return $guardar($datos);
        } catch (UniqueConstraintViolationException $e) {
            $deOtra = fn (string $campo) => filled($datos[$campo] ?? null)
                && User::where($campo, $datos[$campo])->when($usuario, fn ($q) => $q->whereKeyNot($usuario->id))->exists();

            throw match (true) {
                $deOtra('cedula') => ValidationException::withMessages(['cedula' => UsuarioRequest::CEDULA_REPETIDA]),
                $deOtra('email') => ValidationException::withMessages(['email' => UsuarioRequest::CORREO_REPETIDO]),
                default => $e,
            };
        }
    }

    public function update(UsuarioRequest $request, User $usuario): RedirectResponse
    {
        $datos = $request->datos();
        $antes = $this->paraBitacora($usuario);
        $this->sinRepetir($datos, fn (array $d) => $usuario->update($d), $usuario);
        $this->guardarArchivos($request, $usuario);
        $this->registrarCambios($usuario, $antes);

        // Contraseña nueva (o sin acceso): las sesiones abiertas con la anterior dejan de valer (menos la de quien edita)
        if (array_key_exists('password', $datos)) {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $usuario->id)
                ->where('id', '!=', $request->session()->getId())
                ->delete();
        }

        // Con un código inicial nuevo (o el primero, si antes no tenía acceso), se dice cuál es
        $codigo = array_key_exists('codigo_inicial', $datos) ? $this->avisoCodigo($usuario) : '';

        return back()->with('success', "Cambios guardados en {$usuario->name}.{$codigo}");
    }

    /**
     * Lo que decide qué puede hacer la persona y qué dice su carnet (su rol, su cargo, si entra a la plataforma y si
     * está activa), legible sin consultar otras tablas. Nada sensible: ni su contraseña ni su código inicial.
     */
    private function paraBitacora(User $usuario): array
    {
        return ['rol' => $usuario->nombreRol(), 'cargo' => $usuario->cargo, 'acceso' => (bool) $usuario->acceso, 'activo' => (bool) $usuario->activo];
    }

    /** Deja en la bitácora lo que cambió de eso, con el antes y el después (nada si no cambió). */
    private function registrarCambios(User $usuario, array $antes): void
    {
        $despues = $this->paraBitacora($usuario->load('rolUsuario'));
        $cambios = collect($despues)->filter(fn ($valor, $campo) => $valor !== $antes[$campo])
            ->map(fn ($valor, $campo) => ['antes' => $antes[$campo], 'despues' => $valor]);
        if ($cambios->isNotEmpty()) {
            Bitacora::registrar('editada', $usuario, ['nombre' => $usuario->name, ...$cambios->all()]);
        }
    }

    /** " Su código inicial es 4831 2290: …" para el mensaje de guardado (vacío si no tiene código pendiente). */
    private function avisoCodigo(User $usuario): string
    {
        return $usuario->codigo_inicial
            ? ' Su código inicial es '.User::formatoCodigo($usuario->codigo_inicial).': entrégaselo para que entre y cree su contraseña.'
            : '';
    }

    /** Foto de una persona que quien mira alcanza a ver (cada quien ve la suya en Mi carnet). */
    public function foto(Request $request, User $usuario): StreamedResponse
    {
        abort_unless($request->user()->alcanza($usuario), 404);

        return Carnet::respuestaFoto($usuario);
    }

    /** Certificado de ARL de una persona que quien mira alcanza a ver. */
    public function arl(Request $request, User $usuario): StreamedResponse
    {
        abort_unless($request->user()->alcanza($usuario), 404);

        return Carnet::respuestaArl($usuario);
    }

    /** El carnet de la persona, armado con su foto y sus datos sobre el diseño de la empresa. */
    public function carnet(Request $request, User $usuario): Response
    {
        abort_unless($request->user()->alcanza($usuario), 404);

        return Inertia::render('carnet/ver', [
            'persona' => Carnet::datos($usuario, $this->direccionFoto($usuario), $this->direccionArl($usuario)),
            'propio' => false,
            // Si quien mira puede completarle lo que falte
            'editable' => $request->user()->puede('usuarios.editar') && $request->user()->cubreA($usuario),
        ]);
    }

    private function direccionFoto(User $usuario): ?string
    {
        return $usuario->foto_path ? route('usuarios.foto', ['usuario' => $usuario->id, 'v' => Carnet::version($usuario->foto_path)]) : null;
    }

    private function direccionArl(User $usuario): ?string
    {
        return $usuario->arl_path ? route('usuarios.arl', ['usuario' => $usuario->id, 'v' => Carnet::version($usuario->arl_path)]) : null;
    }

    /** La foto y el certificado de ARL que vengan en el formulario (nuevos o para quitar). */
    private function guardarArchivos(UsuarioRequest $request, User $usuario): void
    {
        $this->guardarArchivo($request, $usuario, 'foto', 'foto_path', 'fotos');
        if ($this->guardarArchivo($request, $usuario, 'arl', 'arl_path', 'arl')) {
            $usuario->update(['arl_subida_en' => $usuario->arl_path ? now() : null]);
        }
    }

    /**
     * Guarda el archivo nuevo de un campo o lo quita. El anterior no se borra: queda en el disco y en la bitácora, con
     * quién y cuándo lo cambió. Devuelve si hubo cambio.
     */
    private function guardarArchivo(UsuarioRequest $request, User $usuario, string $campo, string $columna, string $carpeta): bool
    {
        $anterior = $usuario->{$columna};

        if ($request->hasFile($campo)) {
            $usuario->update([$columna => $request->file($campo)->store("{$carpeta}/{$usuario->id}", 'local')]);
        } elseif ($request->boolean("quitar_{$campo}")) {
            $usuario->update([$columna => null]);
        } else {
            return false;
        }

        if ($anterior && $anterior !== $usuario->{$columna}) {
            Bitacora::registrar($usuario->{$columna} ? 'archivo_reemplazado' : 'archivo_quitado', $usuario, ['campo' => $campo, 'anterior' => $anterior]);
        }

        return true;
    }

    public function estado(Request $request, User $usuario): RedirectResponse
    {
        $activo = $request->validate(['activo' => ['required', 'boolean']])['activo'];

        if ($usuario->is($request->user())) {
            return back()->with('error', 'No puedes desactivar tu propio usuario.');
        }
        if (! $request->user()->cubreA($usuario)) {
            return back()->with('error', "{$usuario->name} tiene más acceso que tu rol: no puedes cambiar su acceso.");
        }
        // Si también trabaja donde quien actúa no gestiona, allá todo sigue igual: solo sale de lo que él gestiona
        if ($usuario->trabajaDondeNoGestiona($request->user())) {
            return $activo
                ? back()->with('error', "{$usuario->name} también trabaja donde no gestionas: su acceso lo cambia quien gestiona todas sus operaciones.")
                : $this->retirarDeLaOperacion($usuario, $request->user(), 'desactivar');
        }
        if (! $activo && ($error = $this->unicoAdministrador($usuario))) {
            return back()->with('error', $error);
        }

        $antes = $this->paraBitacora($usuario);
        $usuario->update(['activo' => $activo]);
        $this->registrarCambios($usuario, $antes);

        // Sin esperar a que caduque: quien queda inactivo pierde la sesión abierta
        if (! $activo) {
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->id)->delete();
        }

        return back()->with('success', $activo
            ? "{$usuario->name} vuelve a tener acceso a la plataforma."
            : "{$usuario->name} ya no puede ingresar a la plataforma.");
    }

    /**
     * Elimina a una persona sin borrar nada: deja de verse y no puede entrar, sus asignaciones terminan (siguen en su
     * historial) y sale de la programación de los días por venir. Lo que hizo (entregas, programación, acciones…)
     * conserva su nombre. Su foto y su ARL se conservan. Si también trabaja donde quien actúa no gestiona, no se
     * elimina: solo sale de lo que él gestiona.
     */
    public function destroy(Request $request, User $usuario): RedirectResponse
    {
        if ($usuario->is($request->user())) {
            return back()->with('error', 'No puedes eliminar tu propio usuario.');
        }
        if (! $request->user()->cubreA($usuario)) {
            return back()->with('error', "{$usuario->name} tiene más acceso que tu rol: no puedes eliminarlo.");
        }
        if ($usuario->trabajaDondeNoGestiona($request->user())) {
            return $this->retirarDeLaOperacion($usuario, $request->user(), 'eliminar');
        }
        if ($error = $this->unicoAdministrador($usuario)) {
            return back()->with('error', $error);
        }

        return $this->eliminarRegistro($usuario, $usuario->name, function () use ($usuario) {
            $retiro = Retiro::persona($usuario->id);
            $usuario->update(['activo' => false]);
            // Si tenía la sesión abierta, sale de inmediato
            DB::table(config('session.table', 'sessions'))->where('user_id', $usuario->id)->delete();

            return $retiro;
        });
    }

    /**
     * Desactivar o eliminar a quien también trabaja donde quien actúa no gestiona (otra empresa, otra sede, líneas de
     * otra persona): allá todo sigue igual, con su acceso y su carnet. Solo terminan sus asignaciones en lo que quien
     * actúa gestiona (quedan en su historial) y sale de su programación de los días por venir. El aviso no dice dónde
     * más trabaja.
     */
    private function retirarDeLaOperacion(User $usuario, User $yo, string $pedido): RedirectResponse
    {
        $retiro = DB::transaction(function () use ($usuario, $yo, $pedido) {
            $retiro = Retiro::deLaOperacion($usuario, $yo);
            Bitacora::registrar('retirada_de_la_operacion', $usuario, ['nombre' => $usuario->name, 'pedido' => $pedido, ...$retiro]);

            return $retiro;
        });

        $lugares = collect($retiro['lugares']);
        $donde = $lugares->count() > 1 ? $lugares->slice(0, -1)->implode(', ').' y '.$lugares->last() : $lugares->first();
        // La lista lo ofrece como «Retirar de tu operación»; una pantalla de antes, como desactivar o eliminar
        $no = $pedido === 'eliminar' ? 'no se eliminó' : 'no se desactivó';

        return back()->with('success', ($donde
            ? "{$usuario->name} salió de tu operación: terminó su asignación en {$donde} (queda en su historial) y salió de tu programación de los días por venir."
            : "{$usuario->name} salió de tu programación de los días por venir.")
            ." Como también trabaja donde no gestionas, {$no}: en lo demás sigue igual, con su acceso y su carnet.");
    }

    /** Siempre queda al menos una persona activa, con acceso, con el rol Administrador: el aviso si esta es la última. */
    private function unicoAdministrador(User $usuario): ?string
    {
        $administrador = RolUsuario::administrador();
        if (! $administrador || $usuario->rol_id !== $administrador->id
            || User::where('rol_id', $administrador->id)->where('activo', true)->where('acceso', true)->whereKeyNot($usuario->id)->exists()) {
            return null;
        }

        return "{$usuario->name} es la única persona con el rol {$administrador->nombre} que puede entrar a la plataforma: dáselo antes a otra persona.";
    }
}
