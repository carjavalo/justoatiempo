<?php

namespace App\Http\Controllers;

use App\Enums\TipoAccion;
use App\Models\AccionDesempeno;
use App\Models\Bitacora;
use App\Models\InformeDiario;
use App\Models\Orden;
use App\Models\Sede;
use App\Models\User;
use App\Services\ConsolidadorInforme;
use App\Support\OperacionLinea;
use App\Support\OperacionLogistica;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Seguimiento y desempeño de la operación logística: cómo le va a cada auxiliar en el periodo (entregas,
 * cumplimiento, evidencias) y las acciones que se toman con él: felicitaciones, retroalimentaciones y llamados de
 * atención (la columna "Acción / Seguimiento" del informe diario).
 */
class SeguimientoController extends Controller
{
    private const PERIODOS = [7, 30, 90];

    public function index(Request $request): Response
    {
        $yo = $request->user();
        $op = OperacionLogistica::para($yo, $request->integer('sede') ?: null);
        $periodo = in_array($request->integer('periodo'), self::PERIODOS, true) ? $request->integer('periodo') : 30;
        $ultima = $op->ubicacion(Orden::query())->max('fecha_operacion');
        $hasta = $ultima ? Carbon::parse($ultima) : today();
        $desde = $hasta->copy()->subDays($periodo - 1);
        $texto = trim((string) $request->input('q'));

        // Cada auxiliar con entregas en el periodo, dentro de lo que se ve
        $porPersona = $op->ubicacion(Orden::query(), 'ordenes')
            ->whereBetween('ordenes.fecha_operacion', [$desde->toDateString(), $hasta->toDateString()])
            ->whereNotNull('ordenes.auxiliar_id')
            ->leftJoin('auditorias_pod as a', 'a.orden_id', '=', 'ordenes.id')
            ->groupBy('ordenes.auxiliar_id')
            // Entregas por producto, como el informe diario
            // Dónde operó (para su cargo allí): su sede y su sucursal, si fueron una sola
            ->selectRaw('ordenes.auxiliar_id,
                SUM(ordenes.productos) as asignadas,
                SUM(ordenes.productos_entregados) as realizadas,
                COUNT(DISTINCT ordenes.fecha_operacion) as jornadas,
                SUM(ordenes.tiene_imagenes = 0 OR a.sin_evidencia = 1) as sin_evidencia,
                COUNT(a.auditado_en) as auditadas,
                SUM(a.cumple_protocolo) as cumplen,
                MAX(ordenes.fecha_operacion) as ultima,
                MIN(ordenes.sede_id) as sede,
                COUNT(DISTINCT ordenes.sede_id) as sedes,
                MIN(ordenes.sucursal_id) as sucursal,
                COUNT(DISTINCT ordenes.sucursal_id) + MAX(ordenes.sucursal_id IS NULL) as sucursales')
            ->toBase()
            ->get()
            ->keyBy('auxiliar_id');

        $personas = User::whereIn('id', $porPersona->keys())
            ->when($texto !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', '%'.addcslashes($texto, '%_\\').'%')->orWhere('cedula', 'like', '%'.addcslashes($texto, '%_\\').'%')))
            ->get(['id', 'name', 'cedula', 'activo']);
        // Su cargo donde operó (el de su asignación allí) si fue en una sola sede; si no, el suyo
        $cargos = OperacionLinea::cargos($op->linea, $personas->pluck('id'));
        $cargoDe = function (User $p, object $r) use ($cargos, $op): ?string {
            $sede = (int) $r->sedes === 1 ? $op->sedes->firstWhere('id', (int) $r->sede) : null;

            return $sede
                ? $cargos($p->id, $sede->empresa_id, $sede->id, (int) $r->sucursales === 1 && $r->sucursal !== null ? (int) $r->sucursal : null)
                : $cargos($p->id);
        };
        $acciones = AccionDesempeno::whereIn('user_id', $personas->pluck('id'))
            ->where('linea_servicio_id', $op->linea->id)
            // Solo las de lo que ve: quien trabaja también en otra empresa no trae aquí los llamados de atención de allá
            ->visiblesPara($yo, $op->alcance, $op->sedeId)
            // Las acciones se registran después de la jornada (el informe es a día vencido): hasta hoy
            ->whereBetween('fecha', [$desde->toDateString(), max($hasta, today())->toDateString()])
            ->with('registradoPor:id,name', 'informe:id,estado')
            ->latest('fecha')->latest('id')
            ->get()
            ->groupBy('user_id');

        // Como en el informe: la corrige o la quita quien la registró (o quien no tiene límites), y no si su informe está cerrado
        $editable = fn (AccionDesempeno $a) => ($a->registrado_por === $yo->id || $yo->sinLimites()) && ! $a->informe?->estaCerrado();

        $filas = $personas->map(function (User $p) use ($porPersona, $acciones, $editable, $cargoDe) {
            $r = $porPersona[$p->id];
            $suyas = $acciones[$p->id] ?? collect();
            $cargo = $cargoDe($p, $r);

            return [
                'id' => $p->id,
                'nombre' => $p->name,
                'cargo' => $cargo,
                // Lo que acompaña su nombre en la lista: "Conductor · C.C. 1001", como en las demás listas
                'detalle' => OperacionLinea::detalle($cargo, $p->cedula),
                'activo' => $p->activo,
                'jornadas' => (int) $r->jornadas,
                'asignadas' => (int) $r->asignadas,
                'realizadas' => (int) $r->realizadas,
                'cumplimiento' => ConsolidadorInforme::efectividad((int) $r->realizadas, (int) $r->asignadas),
                'sinEvidencia' => (int) $r->sin_evidencia,
                'protocolo' => $r->auditadas ? round($r->cumplen / $r->auditadas * 100, 1) : null,
                'ultimaJornada' => Carbon::parse($r->ultima)->toDateString(),
                'conteo' => collect(TipoAccion::cases())->mapWithKeys(fn (TipoAccion $t) => [$t->value => $suyas->where('tipo', $t)->count()]),
                'acciones' => $suyas->take(8)->map(fn (AccionDesempeno $a) => [
                    'id' => $a->id,
                    'fecha' => $a->fecha->toDateString(),
                    'tipo' => $a->tipo->value,
                    'tipoLabel' => $a->tipo->label(),
                    'descripcion' => $a->descripcion,
                    'efectividad' => $a->efectividad_referencia !== null ? (float) $a->efectividad_referencia : null,
                    'registradaPor' => $a->registradoPor?->name,
                    'editable' => $editable($a),
                ])->values(),
            ];
        })->sortBy([['cumplimiento', 'asc'], ['nombre', 'asc']])->values();

        return Inertia::render('seguimiento/index', [
            'filtros' => ['q' => $texto, 'sede' => $op->sedeId ? (string) $op->sedeId : '', 'periodo' => (string) $periodo],
            'periodo' => ['desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString(), 'dias' => $periodo],
            // Con su empresa (ya cargada): dos empresas pueden tener una sede con el mismo nombre
            'sedes' => $op->opcionesSede()->map(fn ($s) => ['id' => $s->id, 'nombre' => $s->nombre, 'empresa' => $s->empresa?->nombre]),
            'personas' => $filas,
            'tiposAccion' => TipoAccion::opciones(),
        ]);
    }

    /** Registra una felicitación, retroalimentación o llamado de atención (desde el informe o desde aquí). */
    public function registrar(Request $request): RedirectResponse
    {
        $yo = $request->user();
        $datos = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'informe_id' => ['nullable', 'integer', Rule::exists('informes_diarios', 'id')],
            'tipo' => ['required', Rule::in(TipoAccion::values())],
            'descripcion' => ['nullable', 'string', 'max:500'],
            // La sede que se está viendo (el filtro del seguimiento): ahí se registra. El formulario de antes no la envía
            'sede' => ['nullable', 'integer'],
        ], ['tipo.required' => 'Elige qué acción se toma.', 'tipo.in' => 'Elige una de las acciones de la lista.']);

        $persona = User::find($datos['user_id']);
        $informe = isset($datos['informe_id']) ? InformeDiario::find($datos['informe_id']) : null;
        $pedida = $request->integer('sede') ?: null;
        $op = OperacionLogistica::para($yo, $pedida);
        // El error de la sede va en su campo; el formulario de antes no lo tiene y lo muestra con el de la acción
        $campoSede = $request->exists('sede') ? 'sede' : 'tipo';

        if ($persona->is($yo)) {
            throw ValidationException::withMessages(['tipo' => 'No puedes registrarte acciones a ti mismo.']);
        }
        if ($pedida !== null && $op->sedeId !== $pedida) {
            throw ValidationException::withMessages([$campoSede => 'Elige una de las sedes de la lista.']);
        }
        // La persona debe operar dentro de lo que se ve (sus entregas) y el informe, si lo hay, también
        $operaAqui = $op->ubicacion(Orden::query())->where('auxiliar_id', $persona->id)->exists();
        abort_unless($operaAqui || $yo->alcanza($persona), 404);
        if ($informe) {
            abort_unless($op->ubicacion(InformeDiario::whereKey($informe->id))->exists(), 404);
            if ($informe->estaCerrado()) {
                throw ValidationException::withMessages(['tipo' => 'El informe está cerrado: reábrelo para registrar acciones.']);
            }
        }

        $linea = $informe?->lineas()->where('auxiliar_id', $persona->id)->first();
        $tipo = TipoAccion::from($datos['tipo']);
        // Dónde se registra: el lugar del informe (AccionDesempeno lo toma de él) o, sin informe, donde trabaja la
        // persona dentro de lo que ve quien registra (en la sede que está viendo)
        [$empresa, $sede, $sucursal] = $informe ? [null, null, null] : $this->lugarEnAlcance($persona, $op, $campoSede, $pedida !== null);
        AccionDesempeno::create([
            'user_id' => $persona->id,
            'linea_servicio_id' => $op->linea->id,
            'informe_id' => $informe?->id,
            'empresa_id' => $empresa,
            'sede_id' => $sede,
            'sucursal_id' => $sucursal,
            // El día en que se revisa la operación (el informe es a día vencido)
            'fecha' => today(),
            'tipo' => $tipo,
            'descripcion' => trim((string) ($datos['descripcion'] ?? '')),
            'efectividad_referencia' => $linea?->efectividad,
            'notificado' => false,
            'registrado_por' => $yo->id,
        ]);

        return back()->with('success', "{$tipo->label()} registrada para {$persona->name}.");
    }

    /** Corrige el tipo o el detalle de una acción: lo mismo que se revisa para quitarla. */
    public function actualizar(Request $request, AccionDesempeno $accion): RedirectResponse
    {
        $this->autorizarCambio($request, $accion);
        $datos = $request->validate([
            'tipo' => ['required', Rule::in(TipoAccion::values())],
            'descripcion' => ['nullable', 'string', 'max:500'],
        ], ['tipo.required' => 'Elige qué acción se toma.', 'tipo.in' => 'Elige una de las acciones de la lista.']);

        $accion->update(['tipo' => TipoAccion::from($datos['tipo']), 'descripcion' => trim((string) ($datos['descripcion'] ?? ''))]);
        Bitacora::registrar('editada', $accion, collect($accion->getChanges())->except('updated_at')->all());

        return back()->with('success', 'Cambios guardados en la acción.');
    }

    public function eliminar(Request $request, AccionDesempeno $accion): RedirectResponse
    {
        $this->autorizarCambio($request, $accion);

        // No se borra: deja de contar y queda en la bitácora, con quién y cuándo
        return $this->eliminarRegistro($accion, "la acción «{$accion->tipo->label()}» de {$accion->persona?->name}");
    }

    /**
     * El lugar de una acción sin informe, dentro de lo que ve quien la registra y, si eligió una, en la sede que está
     * viendo: el de la última entrega de la persona allí (su sede y su sucursal) o, sin entregas allí, el de su
     * asignación en la línea (si es más amplia, como toda la sede, la parte que se ve). Nunca un lugar fuera de su
     * alcance: la otra empresa de la persona no la ve. No se adivina: si quien registra ve varias empresas, no eligió
     * sede y la persona trabaja en más de una de ellas, se le pide la sede; si la eligió y la persona no trabaja allí,
     * otra.
     *
     * @param  string  $campo  dónde va el error de la sede (el formulario de antes no tiene ese campo)
     * @param  bool  $sedePedida  si quien registra eligió la sede (si no, puede ser la única que ve)
     * @return array{0: int|null, 1: int|null, 2: int|null} empresa, sede y sucursal
     *
     * @throws ValidationException
     */
    private function lugarEnAlcance(User $persona, OperacionLogistica $op, string $campo, bool $sedePedida): array
    {
        $empresaDe = fn (int $sede): ?int => $op->sedes->firstWhere('id', $sede)?->empresa_id ?? Sede::withTrashed()->whereKey($sede)->value('empresa_id');
        $entregas = $op->ubicacion(Orden::query())->where('auxiliar_id', $persona->id);
        $asignaciones = $this->asignacionesEnAlcance($persona, $op);

        if ($op->sedeId === null && $op->sedes->pluck('empresa_id')->unique()->count() > 1) {
            $empresas = $entregas->clone()->distinct()->pluck('sede_id')->map($empresaDe)
                ->merge(array_column($asignaciones, 0))->unique();
            if ($empresas->count() > 1) {
                // El formulario de antes no tiene dónde elegirla: desde el informe diario de la sede sí se puede
                throw ValidationException::withMessages([$campo => $campo === 'sede'
                    ? 'Elige la sede para registrar la acción.'
                    : "{$persona->name} trabaja en varias empresas y no se sabe en cuál registrar la acción: regístrala desde el informe diario de su sede."]);
            }
        }

        $orden = $entregas->latest('fecha_operacion')->latest('id')->first(['sede_id', 'sucursal_id']);
        if ($orden) {
            return [$empresaDe($orden->sede_id), $orden->sede_id, $orden->sucursal_id];
        }
        if ($asignaciones !== [] || $op->sedeId === null) {
            return $asignaciones[0] ?? [null, null, null];
        }
        // En la sede que eligió no trabaja: se dice. Si la sede no se eligió (es la única que ve), queda en ella
        if ($sedePedida) {
            throw ValidationException::withMessages([$campo => "{$persona->name} no tiene entregas ni asignación en esa sede: elige otra."]);
        }

        return [$empresaDe($op->sedeId), $op->sedeId, null];
    }

    /**
     * Los lugares de las asignaciones de la persona en la línea que caben en lo que ve quien registra (y en la sede que
     * está viendo, si eligió una): lo que tienen en común, lo más preciso de los dos.
     *
     * @return list<array{0: int, 1: int|null, 2: int|null}> empresa, sede y sucursal
     */
    private function asignacionesEnAlcance(User $persona, OperacionLogistica $op): array
    {
        $vista = $op->sedeId ? $op->sedesVista->first() : null;
        $lugares = [];
        foreach ($persona->vigentes() as $a) {
            if ($a->empresa_id === null || ! $a->lineas->contains('id', $op->linea->id)) {
                continue;
            }
            $vistos = $op->alcance->todo ? [['empresa' => $a->empresa_id, 'sede' => null, 'sucursal' => null]] : $op->alcance->lugares;
            foreach ($vistos as $l) {
                // Con una sede elegida, solo la parte de lo que ve que está en ella
                if ($vista) {
                    if ($l['empresa'] !== $vista->empresa_id || ($l['sede'] !== null && $l['sede'] !== $vista->id)) {
                        continue;
                    }
                    $l['sede'] = $vista->id;
                }
                if ($l['empresa'] === $a->empresa_id
                    && ($l['sede'] === null || $a->sede_id === null || $l['sede'] === $a->sede_id)
                    && ($l['sucursal'] === null || $a->sucursal_id === null || $l['sucursal'] === $a->sucursal_id)) {
                    $lugares[] = [$a->empresa_id, $a->sede_id ?? $l['sede'], $a->sucursal_id ?? $l['sucursal']];
                }
            }
        }

        return $lugares;
    }

    private function autorizarCambio(Request $request, AccionDesempeno $accion): void
    {
        $yo = $request->user();
        abort_unless($accion->registrado_por === $yo->id || $yo->sinLimites(), 403, 'Solo quien registró la acción puede cambiarla.');
        if ($accion->informe_id) {
            abort_unless(OperacionLogistica::para($yo)->ubicacion(InformeDiario::whereKey($accion->informe_id))->exists(), 404);
            abort_if($accion->informe?->estaCerrado(), 409, 'El informe está cerrado: reábrelo para cambiar la acción.');
        }
    }
}
