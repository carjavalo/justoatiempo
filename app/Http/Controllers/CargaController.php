<?php

namespace App\Http\Controllers;

use App\Enums\EstadoCarga;
use App\Enums\EstadoOrden;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\InformeDiario;
use App\Models\LineaServicio;
use App\Models\Orden;
use App\Models\Sede;
use App\Models\User;
use App\Services\Drivin\ImportadorPreliquidacion;
use App\Services\Drivin\MapeoColumnas;
use App\Support\Alcance;
use App\Support\OperacionLogistica;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Módulo 2: carga de la preliquidación de Drivin (RF-03, RF-04) con revisión previa.
 *
 * Cada carga es de una operación (empresa, sede y sucursal) que se elige al subir el archivo: solo se importan sus
 * filas y solo se muestra su personal. Quien ve solo algunas empresas sube y revisa las de su operación y no ve las
 * demás; la de todas las operaciones es solo de quien las ve todas.
 */
class CargaController extends Controller
{
    public function __construct(private ImportadorPreliquidacion $importador) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $cargas = Carga::query()
            ->cabenEn($this->alcance($user))
            ->with('usuario:id,name', 'empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre')
            ->latest('id')
            ->paginate(12)
            ->through(fn (Carga $c) => [
                'id' => $c->id,
                'archivo' => $c->archivo_nombre,
                'operacion' => $c->lugar(),
                'fechaOperacion' => $c->fecha_operacion?->toDateString(),
                'estado' => $c->estado->value,
                'estadoLabel' => $c->estado->label(),
                'filas' => $c->total_filas,
                'ordenes' => $c->ordenes_importadas,
                'filasError' => $c->filas_error,
                'advertencias' => $c->advertencias,
                'usuario' => $c->usuario?->name,
                'creada' => $c->created_at->toIso8601String(),
                'duracionMs' => $c->duracion_ms,
            ]);

        return Inertia::render('cargas/index', [
            'cargas' => $cargas,
            'jornadaPendiente' => $this->jornadaPendiente($user),
            // Las operaciones a las que puede subir un archivo
            'operaciones' => $user->puede('cargas.subir') ? $this->operaciones($user) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'archivo' => ['required', 'file', 'max:10240', 'mimes:xlsx,xls,csv,txt'],
            'empresa_id' => ['nullable', 'integer'],
            'sede_id' => ['nullable', 'integer'],
            'sucursal_id' => ['nullable', 'integer'],
        ], [
            'archivo.required' => 'Selecciona el archivo de la preliquidación.',
            'archivo.mimes' => 'El archivo debe ser Excel (.xlsx, .xls) o CSV.',
            'archivo.max' => 'El archivo no debe pesar más de 10 MB.',
        ]);

        $user = $request->user();
        $operacion = $this->operacionElegida($user, $request->integer('empresa_id') ?: null, $request->integer('sede_id') ?: null, $request->integer('sucursal_id') ?: null);

        $archivo = $request->file('archivo');
        $hash = hash_file('sha256', $archivo->getRealPath());

        // El mismo archivo no se carga dos veces para operaciones que se cruzan (la misma, o una que contiene a la otra):
        // se importarían las mismas filas. Una carga anulada no cuenta: el archivo se importa como una carga nueva
        $cruzadas = Carga::where('archivo_hash', $hash)
            ->where('estado', '!=', EstadoCarga::Anulada)
            ->cruzanCon($operacion['empresa_id'], $operacion['sede_id'], $operacion['sucursal_id'])
            ->orderBy('id')
            ->get();
        if ($cruzadas->isNotEmpty()) {
            $alcance = $this->alcance($user);
            $misma = $cruzadas->first(fn (Carga $c) => $c->enRevision() && $c->operacionElegida() == $operacion && $c->cabeEn($alcance));
            if ($misma) {
                return to_route('cargas.show', $misma)->with('success', 'Este archivo ya estaba en revisión: puedes continuar donde quedaste.');
            }

            // De una carga que no ve no se dice cuál es ni de qué operación
            $visible = $cruzadas->first(fn (Carga $c) => $c->cabeEn($alcance));

            return back()->withErrors(['archivo' => match (true) {
                $visible === null => 'Este archivo ya se cargó en otra carga que incluye tu operación: lo que te corresponde ya está allí o en revisión. Si falta algo, pide a quien administra todas las operaciones que la revise.',
                $visible->enRevision() => "Este archivo ya está en revisión para {$visible->lugar()} (carga #{$visible->id}): continúa esa revisión o descártala para subirlo con otra operación.",
                default => "Este archivo ya se importó el {$visible->procesado_en?->format('d/m/Y H:i')} para {$visible->lugar()} (carga #{$visible->id}).",
            }]);
        }

        $extension = strtolower($archivo->getClientOriginalExtension() ?: 'xlsx');
        $ruta = $archivo->storeAs('cargas/'.now()->format('Y/m'), $hash.'.'.$extension, 'local');

        $carga = Carga::create([
            'archivo_nombre' => mb_substr($archivo->getClientOriginalName(), 0, 255),
            'archivo_path' => $ruta,
            'archivo_hash' => $hash,
            'estado' => EstadoCarga::EnRevision,
            'cargado_por' => $user->id,
            ...$operacion,
        ]);

        // Si no se puede leer, mejor avisar ya que dejar una revisión inservible (queda marcada, con su archivo)
        try {
            $this->importador->analizar($carga, $user);
        } catch (RuntimeException $e) {
            Bitacora::registrar('descartada', $carga, ['archivo' => $carga->archivo_nombre, 'motivo' => $e->getMessage()]);
            $carga->delete();

            return back()->withErrors(['archivo' => $e->getMessage()]);
        }

        Bitacora::registrar('subida', $carga, ['operacion' => $carga->lugar()]);

        return to_route('cargas.show', $carga);
    }

    public function show(Request $request, Carga $carga): Response
    {
        $this->autorizar($request->user(), $carga);
        $carga->load('usuario:id,name', 'anuladaPor:id,name');

        $base = [
            'id' => $carga->id,
            'archivo' => $carga->archivo_nombre,
            'operacion' => $carga->lugar(),
            'estado' => $carga->estado->value,
            'estadoLabel' => $carga->estado->label(),
            'usuario' => $carga->usuario?->name,
            'creada' => $carga->created_at->toIso8601String(),
        ];

        if ($carga->enRevision()) {
            return $this->revision($request->user(), $carga, $base);
        }

        $resumen = $carga->resumen ?? [];
        $informes = InformeDiario::query()
            ->with('sede:id,nombre', 'sucursal:id,nombre')
            ->whereIn('id', $resumen['informes'] ?? [])
            // Una carga de antes de elegir la operación puede traer informes de varias: solo los que ve
            ->when(! $this->alcance($request->user())->todo, fn ($q) => OperacionLogistica::para($request->user())->ubicacion($q))
            ->orderBy('fecha_operacion')
            ->get()
            ->map(fn (InformeDiario $i) => [
                'id' => $i->id,
                'fecha' => $i->fecha_operacion->toDateString(),
                'sede' => $i->sede?->nombre,
                'sucursal' => $i->sucursal?->nombre,
                'estado' => $i->estado->value,
                'estadoLabel' => $i->estado->label(),
                'asignadas' => $i->total_asignadas,
                'aprobadas' => $i->total_aprobadas,
                'efectividad' => (float) $i->efectividad,
            ]);

        return Inertia::render('cargas/resultado', [
            ...$this->ordenesDe($request, $carga),
            'carga' => [
                ...$base,
                'fechaOperacion' => $carga->fecha_operacion?->toDateString(),
                'hoja' => $carga->hoja,
                'filas' => $carga->total_filas,
                'filasError' => $carga->filas_error,
                'filasOtraOperacion' => $resumen['otraOperacion']['filas'] ?? 0,
                'ordenes' => $carga->ordenes_importadas,
                'duracionMs' => $carga->duracion_ms,
                'procesada' => $carga->procesado_en?->toIso8601String(),
                'anuladaPor' => $carga->anuladaPor?->name,
                'anulada' => $carga->anulada_en?->toIso8601String(),
            ],
            'totales' => $resumen['totales'] ?? null,
            'advertencias' => $resumen['advertencias'] ?? [],
            'errores' => $carga->errores ?? [],
            'informes' => $informes,
            'puedeAnular' => $carga->estado !== EstadoCarga::Anulada
                && ! $informes->contains(fn ($i) => $i['estado'] === 'cerrado')
                && $request->user()->puede('cargas.anular'),
        ]);
    }

    /**
     * Las órdenes que trajo la carga, con su nota (el código de Drivin), para buscarlas y abrir su recorrido. Las de una
     * carga anulada siguen a la vista: se retiraron de los informes, no de la plataforma. Son todas de su operación, que
     * quien la abre ve completa.
     *
     * @return array{ordenes: mixed, filtrosOrdenes: array{q: string, estado: string}, verRecorrido: bool}
     */
    private function ordenesDe(Request $request, Carga $carga): array
    {
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', Rule::in(EstadoOrden::values())],
        ]);
        $texto = trim($filtros['q'] ?? '');
        $like = '%'.addcslashes($texto, '%_\\').'%';

        $ordenes = Orden::withTrashed()
            ->where('carga_id', $carga->id)
            ->when($texto !== '', fn ($q) => $q->where(fn ($q) => $q->where('codigo_orden', 'like', $like)->orWhere('destinatario', 'like', $like)
                ->orWhere('placa', 'like', $like)->orWhere('auxiliar_nombre', 'like', $like)->orWhere('ciudad', 'like', $like)))
            ->when($filtros['estado'] ?? null, fn ($q, $estado) => $q->where('estado', $estado))
            ->with('auxiliar:id,name')
            ->orderBy('fecha_operacion')
            ->orderBy('placa')
            ->orderBy('codigo_orden')
            ->paginate(25, ['id', 'codigo_orden', 'fecha_operacion', 'destinatario', 'ciudad', 'placa', 'auxiliar_id', 'auxiliar_nombre', 'estado', 'productos', 'productos_entregados', 'faltante', 'averia', 'deleted_at'], 'pagina')
            ->withQueryString()
            ->through(fn (Orden $o) => [
                'id' => $o->id,
                'codigo' => $o->codigo_orden,
                'fecha' => $o->fecha_operacion->toDateString(),
                'destinatario' => $o->destinatario,
                'ciudad' => $o->ciudad,
                'placa' => $o->placa,
                'auxiliar' => $o->auxiliar?->name ?? $o->auxiliar_nombre,
                'estado' => $o->estado->value,
                'estadoLabel' => $o->estado->label(),
                'productos' => $o->productos,
                'entregados' => $o->productos_entregados,
                'novedad' => $o->averia ? 'Avería' : ($o->faltante ? 'Faltante' : null),
                'retirada' => $o->trashed(),
            ]);

        return [
            'ordenes' => $ordenes,
            'filtrosOrdenes' => ['q' => $texto, 'estado' => $filtros['estado'] ?? ''],
            'verRecorrido' => $request->user()->puede('auditoria.ver'),
        ];
    }

    /** Ajustes de la revisión: hoja, mapeo de columnas, sede/sucursal por defecto y a quién se incluye de otra operación. */
    public function update(Request $request, Carga $carga): RedirectResponse
    {
        $this->autorizar($request->user(), $carga);
        abort_unless($carga->enRevision(), 409, 'La carga ya fue procesada.');

        $sedes = $this->sedesPorDefecto($carga, $request->user());
        $datos = $request->validate([
            'hoja' => ['nullable', 'string', 'max:120'],
            'mapeo' => ['nullable', 'array'],
            'mapeo.*' => ['nullable', 'integer', 'min:0', 'max:500'],
            'sede_id' => ['nullable', 'integer', Rule::in($sedes->modelKeys())],
            // Si la carga es de una sola sucursal, la sede por defecto va con esa sucursal
            'sucursal_id' => [
                Rule::requiredIf(fn () => $request->filled('sede_id') && $carga->sucursal_id !== null),
                'nullable', 'integer', Rule::in($sedes->firstWhere('id', $request->integer('sede_id'))?->sucursales->modelKeys() ?? []),
            ],
            'incluir' => ['nullable', 'array', 'max:500'],
            'incluir.*' => ['string', 'max:150'],
        ], [
            'sede_id.in' => 'Elige una sede activa de la operación de esta carga.',
            'sucursal_id.required' => 'Elige la sucursal de la operación de esta carga.',
            'sucursal_id.in' => 'Elige una sucursal activa de la sede elegida.',
        ]);

        // Cada ajuste llega por separado desde la revisión: solo se toca lo que viene en la petición
        $cambios = [];

        if ($request->has('sede_id')) {
            $cambios['opciones'] = [...($carga->opciones ?? []), 'sede_id' => $datos['sede_id'] ?? null, 'sucursal_id' => $datos['sucursal_id'] ?? null];
        }

        if ($request->has('incluir')) {
            $cambios['opciones'] = [...($cambios['opciones'] ?? $carga->opciones ?? []), 'incluir' => array_values(array_unique($datos['incluir'] ?? []))];
        }

        if ($request->filled('hoja') && $datos['hoja'] !== $carga->hoja) {
            // Otra hoja = otros encabezados: se vuelve a detectar el mapeo
            $cambios['hoja'] = $datos['hoja'];
            $cambios['mapeo_columnas'] = null;
        } elseif (array_key_exists('mapeo', $datos)) {
            $cambios['mapeo_columnas'] = collect(MapeoColumnas::CAMPOS)
                ->keys()
                ->mapWithKeys(fn ($campo) => [$campo => isset($datos['mapeo'][$campo]) ? (int) $datos['mapeo'][$campo] : null])
                ->all();
        }

        $carga->update($cambios);

        return to_route('cargas.show', $carga);
    }

    public function confirmar(Request $request, Carga $carga): RedirectResponse
    {
        $this->autorizar($request->user(), $carga);

        try {
            $r = $this->importador->importar($carga, $request->user());
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        $informes = count($r['informes']);

        return to_route('cargas.show', $carga)->with('success', "Se importaron {$r['ordenes']} órdenes y se ".($informes === 1 ? 'actualizó 1 informe diario' : "actualizaron {$informes} informes diarios").'.');
    }

    /** Descarta una carga que aún está en revisión (no se importó nada). */
    public function destroy(Request $request, Carga $carga): RedirectResponse
    {
        $this->autorizar($request->user(), $carga);
        abort_unless($carga->enRevision(), 409, 'Solo se puede descartar una carga en revisión. Para deshacer una importación, anúlala.');

        // No se borra nada: la carga sale del historial de cargas (borrado suave), su archivo se conserva y la bitácora dice
        // quién la descartó. El mismo archivo se puede volver a subir
        Bitacora::registrar('descartada', $carga, ['archivo' => $carga->archivo_nombre]);
        $carga->delete();

        return to_route('cargas.index')->with('success', 'Se descartó la carga. No se importó ninguna orden.');
    }

    /** Retira solo las órdenes de esta carga (todas de su operación) y recalcula sus informes. */
    public function anular(Request $request, Carga $carga): RedirectResponse
    {
        $this->autorizar($request->user(), $carga);
        abort_if($carga->enRevision() || $carga->estado === EstadoCarga::Anulada, 409);

        try {
            $this->importador->anular($carga);
        } catch (RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        return to_route('cargas.show', $carga)->with('success', 'Carga anulada: se retiraron sus órdenes y se recalcularon los informes.');
    }

    private function revision(User $user, Carga $carga, array $base): Response
    {
        try {
            ['lectura' => $lectura, 'mapeo' => $mapeo, 'analisis' => $analisis] = $this->importador->analizar($carga, $user);
        } catch (RuntimeException $e) {
            return Inertia::render('cargas/revision', ['carga' => $base, 'errorLectura' => $e->getMessage()]);
        }

        // Primer valor no vacío de cada columna, para reconocerla al mapear
        $muestras = [];
        foreach ($lectura['encabezados'] as $i => $h) {
            foreach ($lectura['filas'] as $f) {
                $v = $f['valores'][$i] ?? null;
                if ($v !== null && trim((string) $v) !== '') {
                    $muestras[$i] = mb_substr((string) $v, 0, 60);
                    break;
                }
            }
        }

        unset($analisis['ordenes']);
        $analisis['fueraDeOperacion'] = $this->conQuienPuedeAsignar($user, $analisis['fueraDeOperacion']);

        return Inertia::render('cargas/revision', [
            'carga' => [...$base, 'opciones' => ($carga->opciones ?? []) + ['sede_id' => null, 'sucursal_id' => null, 'incluir' => []]],
            'lectura' => [
                'hojas' => $lectura['hojas'],
                'hoja' => $lectura['hoja'],
                'filaEncabezados' => $lectura['filaEncabezados'],
                'columnas' => collect($lectura['encabezados'])->map(fn ($h, $i) => [
                    'indice' => $i,
                    'encabezado' => $h !== '' ? $h : 'Columna '.($i + 1),
                    'muestra' => $muestras[$i] ?? null,
                ])->values(),
            ],
            'campos' => collect(MapeoColumnas::CAMPOS)->map(fn ($c, $clave) => [
                'clave' => $clave,
                'etiqueta' => $c[0],
                'obligatorio' => $c[1],
                'columna' => $mapeo[$clave] ?? null,
            ])->values(),
            'analisis' => $analisis,
            // Sede por defecto para las órdenes sin plan ni cliente corporativo reconocible, dentro de la operación
            'sedes' => $this->sedesPorDefecto($carga, $user)
                ->map(fn (Sede $s) => ['id' => $s->id, 'nombre' => $s->nombre, 'empresa' => $s->empresa?->nombre, 'sucursales' => $s->sucursales->map->only(['id', 'nombre'])]),
            'sucursalObligatoria' => $carga->sucursal_id !== null,
        ]);
    }

    /**
     * Del personal fuera de la operación, la persona (el enlace «Asignar» de la revisión) va solo si quien revisa la puede
     * asignar: lo mismo que le ofrece Asignaciones (AsignacionController::index) y acepta AsignacionRequest. Está activa,
     * la cubre (dentro de lo que ve y sin más acceso que su rol) y no es él mismo, salvo quien lo ve todo. A las demás
     * no se les ofrece un formulario vacío; dónde está asignada ya viene limitado a lo que ve.
     *
     * A quien no ve (trabaja en otra operación) no se la nombra: si la podría sumar por su cédula (User::puedeVincular,
     * lo mismo que revisa la búsqueda de Asignaciones), `sumarConCedula` dice que se le sugiera ese camino. A quien ve
     * pero no puede asignar (más acceso que su rol, inactiva o él mismo) no se le sugiere nada: ese camino también falla.
     *
     * @param  list<array<string, mixed>>  $fuera
     * @return list<array<string, mixed>>
     */
    private function conQuienPuedeAsignar(User $user, array $fuera): array
    {
        $ids = collect($fuera)->pluck('usuarioId')->filter()->unique()->values();
        $personas = $user->puede('asignaciones.crear') && $ids->isNotEmpty()
            ? User::with(['rolUsuario', ...User::CON_ACTUALES])->whereIn('id', $ids)->get()->keyBy('id')
            : collect();

        return array_map(function (array $f) use ($user, $personas) {
            $persona = $personas->get($f['usuarioId'] ?? 0);
            $asignable = $persona && $persona->activo && $user->cubreA($persona) && (! $persona->is($user) || $user->sinLimites());

            return $asignable
                ? [...$f, 'sumarConCedula' => false]
                : [...$f, 'usuarioId' => null, 'sumarConCedula' => $persona !== null && ! $user->alcanza($persona) && $user->puedeVincular($persona)];
        }, $fuera);
    }

    /**
     * La carga es a día vencido: se espera la jornada operativa anterior (los domingos no se opera, así que el lunes se
     * espera la del sábado). Quien ve solo su operación espera la de su operación.
     */
    private function jornadaPendiente(User $user): ?string
    {
        $esperada = today()->subDay();
        if ($esperada->isSunday()) {
            $esperada->subDay();
        }

        $ordenes = Orden::whereDate('fecha_operacion', $esperada);
        if (! $this->alcance($user)->todo) {
            OperacionLogistica::para($user)->ubicacion($ordenes);
        }

        return $ordenes->exists() ? null : $esperada->toDateString();
    }

    /** Lo que ve de la operación logística: con eso se filtran las cargas y se eligen las operaciones. */
    private function alcance(User $user): Alcance
    {
        return $user->alcanceEn(LineaServicio::logistica());
    }

    /** Una carga se abre, se ajusta, se confirma, se descarta o se anula solo si su operación cabe en lo que ve. */
    private function autorizar(User $user, Carga $carga): void
    {
        abort_unless($carga->cabeEn($this->alcance($user)), 403, 'Esta carga es de una operación que no está a tu cargo.');
    }

    /**
     * Las operaciones a las que puede subir un archivo: las empresas, sedes y sucursales activas que ve (de empresas que
     * reciben la línea logística). "completa" dice si puede elegir toda la empresa o toda la sede; "todas", si puede
     * subirlo para todas las operaciones (solo quien las ve todas).
     *
     * @return array{todas: bool, empresas: list<array{id: int, nombre: string, completa: bool, sedes: list<array{id: int, nombre: string, completa: bool, sucursales: list<array{id: int, nombre: string}>}>}>}
     */
    private function operaciones(User $user): array
    {
        $op = OperacionLogistica::para($user);
        $alcance = $op->alcance;
        $sedes = $op->opcionesSede()->load(['sucursales' => fn ($q) => $q->where('activo', true)->orderBy('nombre')->select('id', 'sede_id', 'nombre')]);

        $empresas = $sedes->groupBy('empresa_id')->map(function ($deLaEmpresa) use ($alcance) {
            $empresa = $deLaEmpresa->first()->empresa;

            return [
                'id' => $empresa->id,
                'nombre' => $empresa->nombre,
                'completa' => $alcance->incluye($empresa->id),
                'sedes' => $deLaEmpresa->map(fn (Sede $s) => [
                    'id' => $s->id,
                    'nombre' => $s->nombre,
                    'completa' => $alcance->incluye($empresa->id, $s->id),
                    'sucursales' => $s->sucursales->filter(fn ($u) => $alcance->incluye($empresa->id, $s->id, $u->id))->map->only(['id', 'nombre'])->values()->all(),
                ])->filter(fn ($s) => $s['completa'] || $s['sucursales'] !== [])->values()->all(),
            ];
        })->sortBy('nombre')->values()->all();

        return ['todas' => $alcance->todo, 'empresas' => $empresas];
    }

    /**
     * La operación elegida al subir, validada contra las que puede elegir: la empresa (sin ella, todas, solo para quien
     * las ve todas), la sede (sin ella, toda la empresa, si la ve completa) y la sucursal (sin ella, toda la sede, si la
     * ve completa).
     *
     * @return array{empresa_id: int|null, sede_id: int|null, sucursal_id: int|null}
     */
    private function operacionElegida(User $user, ?int $empresaId, ?int $sedeId, ?int $sucursalId): array
    {
        $opciones = $this->operaciones($user);
        $falla = fn (string $campo, string $mensaje) => throw ValidationException::withMessages([$campo => $mensaje]);

        if ($empresaId === null) {
            if (! $opciones['todas']) {
                $falla('empresa_id', 'Elige la empresa de este archivo: solo se importan las filas de su operación.');
            }
            if ($sedeId !== null || $sucursalId !== null) {
                $falla('empresa_id', 'Elige primero la empresa.');
            }

            return ['empresa_id' => null, 'sede_id' => null, 'sucursal_id' => null];
        }

        $empresa = collect($opciones['empresas'])->firstWhere('id', $empresaId) ?? $falla('empresa_id', 'Elige una de las empresas de tu operación.');
        if ($sedeId === null) {
            if (! $empresa['completa']) {
                $falla('sede_id', 'Elige la sede de este archivo.');
            }
            if ($sucursalId !== null) {
                $falla('sede_id', 'Elige primero la sede.');
            }

            return ['empresa_id' => $empresaId, 'sede_id' => null, 'sucursal_id' => null];
        }

        $sede = collect($empresa['sedes'])->firstWhere('id', $sedeId) ?? $falla('sede_id', 'Elige una sede de la empresa elegida.');
        if ($sucursalId === null && ! $sede['completa']) {
            $falla('sucursal_id', 'Elige la sucursal de este archivo.');
        }
        if ($sucursalId !== null && ! collect($sede['sucursales'])->contains('id', $sucursalId)) {
            $falla('sucursal_id', 'Elige una sucursal de la sede elegida.');
        }

        return ['empresa_id' => $empresaId, 'sede_id' => $sedeId, 'sucursal_id' => $sucursalId];
    }

    /**
     * Sedes que se pueden elegir como destino por defecto de una preliquidación: activas, de empresas activas que
     * reciben servicios logísticos (las demás quedarían por fuera del tablero de la línea), dentro de la operación de la
     * carga y de lo que ve quien revisa, con sus sucursales activas (si la carga es de una sucursal, solo esa).
     *
     * @return Collection<int, Sede>
     */
    private function sedesPorDefecto(Carga $carga, User $user): Collection
    {
        return $this->alcance($user)->filtrarSedes(Sede::query())
            ->where('activo', true)
            ->whereHas('empresa', fn ($q) => $q->where('activo', true)->whereHas('lineas', fn ($l) => $l->where('modulo', LineaServicio::LOGISTICA)))
            ->when($carga->empresa_id, fn ($q, int $id) => $q->where('sedes.empresa_id', $id))
            ->when($carga->sede_id, fn ($q, int $id) => $q->whereKey($id))
            ->with(['empresa:id,nombre', 'sucursales' => fn ($q) => $q->where('activo', true)->when($carga->sucursal_id, fn ($s, int $id) => $s->whereKey($id))->orderBy('nombre')->select('id', 'sede_id', 'nombre')])
            ->orderBy('nombre')
            ->get(['id', 'empresa_id', 'nombre']);
    }
}
