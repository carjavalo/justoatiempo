<?php

namespace App\Http\Controllers;

use App\Enums\TipoAccion;
use App\Models\AccionDesempeno;
use App\Models\Asignacion;
use App\Models\Bitacora;
use App\Models\LineaServicio;
use App\Models\NovedadLinea;
use App\Models\ProgramacionAsignacion;
use App\Models\User;
use App\Support\OperacionLinea;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Novedades y seguimiento de cada línea: lo que pasa en la operación (una llegada tarde, una queja del cliente, un
 * faltante de insumos…), quién da el seguimiento hasta cerrarla y la acción de desempeño que se toma, si hay una.
 */
class NovedadController extends Controller
{
    /** Hasta cuántos días atrás se ofrecen, al registrar una novedad, quienes cubrieron un turno fuera de su asignación. */
    private const DIAS_TURNOS = 45;

    public function index(Request $request, LineaServicio $linea): Response
    {
        $op = OperacionLinea::para($request->user(), $linea, 'novedades.ver');
        $filtros = $request->validate([
            // Sin estado: las que no se han cerrado
            'estado' => ['nullable', Rule::in(array_keys(NovedadLinea::ESTADOS))],
            'lugar' => ['nullable', 'string', 'max:40'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $estado = $filtros['estado'] ?? null;
        $lugar = $op->lugarDe($filtros['lugar'] ?? null);
        $texto = trim($filtros['q'] ?? '');

        // Con el lugar y la búsqueda (no el estado): con ellas se cuentan también los estados, que así cuadran con la lista
        $filtradas = fn (): Builder => $op->filtrar(NovedadLinea::query(), 'novedades_linea')->where('linea_servicio_id', $linea->id)
            ->when($lugar, fn ($q) => $q->where('empresa_id', $lugar['empresa_id'])
                ->when($lugar['sede_id'], fn ($s, int $id) => $s->where('sede_id', $id))
                ->when($lugar['sucursal_id'], fn ($s, int $id) => $s->where('sucursal_id', $id)))
            ->when($texto !== '', fn ($q) => $q->where(fn ($w) => $w->where('tipo', 'like', '%'.addcslashes($texto, '%_\\').'%')
                ->orWhere('descripcion', 'like', '%'.addcslashes($texto, '%_\\').'%')
                ->orWhereHas('persona', fn ($p) => $p->where('name', 'like', '%'.addcslashes($texto, '%_\\').'%')->orWhere('cedula', 'like', '%'.addcslashes($texto, '%_\\').'%'))));
        $novedades = $filtradas()
            ->when($estado === null, fn ($q) => $q->where('estado', '!=', 'cerrada'))
            ->when($estado !== null, fn ($q) => $q->where('estado', $estado))
            // Las cerradas, de la más reciente a la más antigua. Las demás, por atender: primero las graves (abiertas o en
            // seguimiento) y, en cada gravedad, la que más lleva sin cerrar
            ->when($estado === 'cerrada', fn ($q) => $q->orderByDesc('fecha'), fn ($q) => $q
                ->orderByRaw("case gravedad when 'grave' then 0 when 'leve' then 1 else 2 end")
                ->orderBy('fecha'))
            ->orderByDesc('id')
            ->with(['empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre', 'persona:id,name,cedula', 'registradaPor:id,name', 'cerradaPor:id,name', 'acciones.registradoPor:id,name', 'seguimientos.usuario:id,name'])
            ->paginate(20)
            ->withQueryString()
            ->through(fn (NovedadLinea $n) => [
                'id' => $n->id,
                'fecha' => $n->fecha->toDateString(),
                'lugar' => $n->lugar(),
                'lugarClave' => OperacionLinea::clave($n->empresa_id, $n->sede_id, $n->sucursal_id),
                'personaId' => $n->user_id,
                'persona' => $n->persona?->name,
                'cedula' => $n->persona?->cedula,
                'tipo' => $n->tipo,
                'gravedad' => $n->gravedad,
                'descripcion' => $n->descripcion,
                'estado' => $n->estado,
                // Cada nota con quién y cuándo: el seguimiento no se reemplaza
                'seguimientos' => $n->historialSeguimiento(),
                'registradaPor' => $n->registradaPor?->name,
                'registradaEn' => $n->created_at?->toIso8601String(),
                'cerradaPor' => $n->cerradaPor?->name,
                'cerradaEn' => $n->cerrada_en?->toIso8601String(),
                'acciones' => $n->acciones->map(fn (AccionDesempeno $a) => ['id' => $a->id, 'tipo' => $a->tipo->value, 'texto' => $a->tipo->label(), 'fecha' => $a->fecha->toDateString(), 'descripcion' => $a->descripcion, 'registradaPor' => $a->registradoPor?->name])->values(),
            ]);

        $conteo = $filtradas()->selectRaw('estado, count(*) as total')->groupBy('estado')->pluck('total', 'estado');

        return Inertia::render('lineas/novedades', [
            'linea' => ['id' => $linea->id, 'slug' => $linea->slug, 'nombre' => $linea->nombre, 'icono' => $linea->icono],
            'novedades' => $novedades,
            'filtros' => ['estado' => $estado ?? '', 'lugar' => $lugar['clave'] ?? '', 'q' => $texto],
            'conteo' => ['abierta' => (int) ($conteo['abierta'] ?? 0), 'en_seguimiento' => (int) ($conteo['en_seguimiento'] ?? 0), 'cerrada' => (int) ($conteo['cerrada'] ?? 0)],
            'lugares' => $op->lugares()->map(fn ($l) => ['valor' => $l['clave'], 'texto' => $l['nombre'], 'detalle' => $l['detalle']])->values(),
            'personas' => $this->personas($op),
            'tipos' => collect(NovedadLinea::TIPOS)->map(fn ($gravedad, $tipo) => ['valor' => $tipo, 'gravedad' => $gravedad])->values(),
            'gravedades' => collect(NovedadLinea::GRAVEDADES)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values(),
            'estados' => collect(NovedadLinea::ESTADOS)->map(fn ($texto, $valor) => ['valor' => $valor, 'texto' => $texto])->values(),
            'tiposAccion' => TipoAccion::opciones(),
            'hoy' => today()->toDateString(),
        ]);
    }

    public function store(Request $request, LineaServicio $linea): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $linea, 'novedades.registrar');

        NovedadLinea::create([
            ...$this->validar($request, $op),
            'linea_servicio_id' => $linea->id,
            'estado' => 'abierta',
            'registrada_por' => $request->user()->id,
        ]);

        return back()->with('success', 'Novedad registrada: queda abierta hasta que se le dé seguimiento.');
    }

    /** Corrige lo que se escribió: una novedad cerrada ya no cambia (primero se reabre). */
    public function update(Request $request, NovedadLinea $novedad): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $novedad->linea, 'novedades.registrar');
        abort_unless($op->incluye($novedad->empresa_id, $novedad->sede_id, $novedad->sucursal_id), 404);
        if ($novedad->estado === 'cerrada') {
            return back()->with('error', 'Esta novedad está cerrada: reábrela para corregirla.');
        }

        $novedad->update($this->validar($request, $op, $novedad));
        Bitacora::registrar('editada', $novedad, collect($novedad->getChanges())->except('updated_at')->all());

        return back()->with('success', 'Cambios guardados en la novedad.');
    }

    public function destroy(Request $request, NovedadLinea $novedad): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $novedad->linea, 'novedades.eliminar');
        abort_unless($op->incluye($novedad->empresa_id, $novedad->sede_id, $novedad->sucursal_id), 404);

        return $this->eliminarRegistro($novedad, "la novedad «{$novedad->tipo}» del {$novedad->fecha->format('d/m/Y')}");
    }

    /**
     * Lo que se guarda de una novedad. Al corregirla, quien ya estaba en ella se conserva aunque hoy no tenga asignación allí.
     *
     * @return array<string, mixed>
     */
    private function validar(Request $request, OperacionLinea $op, ?NovedadLinea $actual = null): array
    {
        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'lugar' => ['required', 'string'],
            'user_id' => ['nullable', 'integer'],
            'tipo' => ['required', 'string', 'max:80'],
            'gravedad' => ['required', Rule::in(array_keys(NovedadLinea::GRAVEDADES))],
            'descripcion' => ['required', 'string', 'max:2000'],
        ], [
            'fecha.before_or_equal' => 'La novedad es de hoy o de un día anterior.',
            'lugar.required' => 'Elige dónde pasó.',
            'tipo.required' => 'Elige el tipo de novedad.',
            'descripcion.required' => 'Cuenta qué pasó.',
        ]);
        $lugar = $op->lugarDe($datos['lugar']);
        if (! $lugar) {
            throw ValidationException::withMessages(['lugar' => 'Elige uno de los lugares de la lista.']);
        }
        // Quien trabaja allí según su asignación, o quien estaba programado allí ese día (cubrió el turno)
        $persona = (int) ($datos['user_id'] ?? 0);
        if ($persona && $persona !== $actual?->user_id
            && ! in_array($lugar['clave'], $this->lugaresDePersonas($op)[$persona] ?? [], true)
            && ! $this->programadaEn($op, $persona, $datos['fecha'], $lugar)) {
            throw ValidationException::withMessages(['user_id' => 'Esta persona no trabaja en ese lugar en la línea ni estaba programada allí ese día.']);
        }

        return [
            'fecha' => $datos['fecha'],
            'empresa_id' => $lugar['empresa_id'],
            'sede_id' => $lugar['sede_id'],
            'sucursal_id' => $lugar['sucursal_id'],
            'user_id' => $datos['user_id'] ?? null,
            'tipo' => trim($datos['tipo']),
            'gravedad' => $datos['gravedad'],
            'descripcion' => trim($datos['descripcion']),
        ];
    }

    /**
     * Un paso más del seguimiento: una nota nueva (en qué va o cómo se cerró), el estado y, si se toma, la acción de
     * desempeño con la persona. Lo anterior no se reemplaza: cada paso queda en la bitácora con quién y cuándo.
     */
    public function seguimiento(Request $request, NovedadLinea $novedad): RedirectResponse
    {
        $yo = $request->user();
        $op = OperacionLinea::para($yo, $novedad->linea, 'novedades.cerrar');
        abort_unless($op->incluye($novedad->empresa_id, $novedad->sede_id, $novedad->sucursal_id), 404);

        $datos = $request->validate([
            'estado' => ['required', Rule::in(array_keys(NovedadLinea::ESTADOS))],
            // Al cerrarla se cuenta cómo se resolvió, salvo que no haya sido una falta (una felicitación del cliente)
            'seguimiento' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn () => $request->input('estado') === 'cerrada' && $novedad->estado !== 'cerrada' && $novedad->gravedad !== 'ninguna')],
            'accion' => ['nullable', Rule::in(TipoAccion::values())],
            'accion_descripcion' => ['nullable', 'string', 'max:500'],
        ], ['seguimiento.required' => 'Para cerrarla, cuenta cómo se resolvió.', 'accion.in' => 'Elige una de las acciones de la lista.']);

        if (! empty($datos['accion'])) {
            if (! $novedad->user_id) {
                throw ValidationException::withMessages(['accion' => 'La novedad no tiene una persona: no se le puede registrar una acción.']);
            }
            if ($novedad->user_id === $yo->id) {
                throw ValidationException::withMessages(['accion' => 'No puedes registrarte acciones a ti mismo.']);
            }
        }

        DB::transaction(function () use ($novedad, $datos, $yo) {
            $cerrada = $datos['estado'] === 'cerrada';
            $de = $novedad->estado;
            $nota = trim((string) ($datos['seguimiento'] ?? '')) ?: null;
            $novedad->update([
                'estado' => $datos['estado'],
                // La última nota (la que va en el Excel con las demás); sin una nueva, sigue la anterior
                'seguimiento' => $nota ?? $novedad->seguimiento,
                'cerrada_por' => $cerrada ? ($novedad->cerrada_por ?? $yo->id) : null,
                'cerrada_en' => $cerrada ? ($novedad->cerrada_en ?? now()) : null,
            ]);

            if ($nota !== null || $de !== $datos['estado'] || ! empty($datos['accion'])) {
                Bitacora::registrar('seguimiento', $novedad, [
                    'de' => $de,
                    'estado' => $datos['estado'],
                    'nota' => $nota,
                    'accion' => ! empty($datos['accion']) ? TipoAccion::from($datos['accion'])->label() : null,
                ]);
            }

            if (! empty($datos['accion'])) {
                AccionDesempeno::create([
                    'user_id' => $novedad->user_id,
                    'linea_servicio_id' => $novedad->linea_servicio_id,
                    // Queda donde pasó la novedad (AccionDesempeno lo toma de ella): así solo la ve quien ve ese lugar,
                    // no la otra empresa de la persona
                    'novedad_id' => $novedad->id,
                    'fecha' => today(),
                    'tipo' => TipoAccion::from($datos['accion']),
                    'descripcion' => trim((string) ($datos['accion_descripcion'] ?? '')) ?: "Por la novedad «{$novedad->tipo}» del {$novedad->fecha->format('d/m/Y')}.",
                    'notificado' => false,
                    'registrado_por' => $yo->id,
                ]);
            }
        });

        return back()->with('success', match ($datos['estado']) {
            'cerrada' => 'Novedad cerrada.',
            'en_seguimiento' => 'Seguimiento guardado: la novedad queda en seguimiento.',
            default => 'Seguimiento guardado.',
        }.(! empty($datos['accion']) ? ' Se registró la acción de desempeño.' : ''));
    }

    /**
     * Las personas de la línea que ve, con los lugares donde pueden trabajar (para elegir a quién le pasó). Con la regla
     * de la programación (OperacionLinea::tocaAsignacion): quien está en toda la sede también trabaja en su sucursal. Y
     * quien se programó fuera de su asignación (cubrió un turno en otro lugar) cabe en las novedades de ese lugar y ese
     * día: sus turnos van como "fecha|lugar". Nadie llega sin un lugar ni un turno de los que se ven.
     *
     * Junto al nombre, su cargo y su cédula: `detalle`, con el cargo que tiene en sus lugares (o el suyo, si en cada
     * uno tiene otro), y `detalles`, el de cada lugar donde su cargo es otro (su clave => su detalle).
     *
     * @return list<array{id: int, nombre: string, detalle: string, detalles: array<string, string>, lugares: list<string>, turnos: list<string>}>
     */
    private function personas(OperacionLinea $op): array
    {
        $lugares = $this->lugaresDePersonas($op);

        // Los turnos de las últimas semanas en los lugares que ve, fuera de los de su asignación
        $turnos = ProgramacionAsignacion::query()
            ->whereHas('programacion', fn ($q) => $op->filtrar($q, 'programaciones')->where('linea_servicio_id', $op->linea->id)
                ->whereBetween('fecha', [today()->subDays(self::DIAS_TURNOS)->toDateString(), today()->toDateString()]))
            ->whereHas('persona', fn ($q) => $q->where('activo', true))
            ->with('programacion:id,fecha,empresa_id,sede_id,sucursal_id')
            ->get(['id', 'programacion_id', 'user_id'])
            ->map(fn (ProgramacionAsignacion $t) => [
                'user_id' => $t->user_id,
                'clave' => OperacionLinea::clave($t->programacion->empresa_id, $t->programacion->sede_id, $t->programacion->sucursal_id),
                'fecha' => $t->programacion->fecha->toDateString(),
            ])
            ->reject(fn ($t) => in_array($t['clave'], $lugares[$t['user_id']] ?? [], true))
            ->groupBy('user_id')
            ->map(fn (Collection $suyos) => $suyos->map(fn ($t) => "{$t['fecha']}|{$t['clave']}")->unique()->values()->all());

        $ids = $lugares->keys()->merge($turnos->keys())->unique()->values();
        $cargos = OperacionLinea::cargos($op->linea, $ids);
        $lugar = $op->lugares()->keyBy('clave');

        return User::whereIn('id', $ids)
            ->get(['id', 'name', 'cedula'])
            ->map(function (User $u) use ($lugares, $turnos, $cargos, $lugar) {
                $suyos = $lugares[$u->id] ?? [];
                $deTurno = $turnos[$u->id] ?? [];
                // Su cargo en cada lugar donde se le puede registrar una novedad (el de su asignación allí, o el suyo)
                $enCada = collect([...$suyos, ...array_map(fn (string $t) => Str::after($t, '|'), $deTurno)])->unique()
                    ->filter(fn (string $clave) => $lugar->has($clave))
                    ->mapWithKeys(fn (string $clave) => [$clave => $cargos($u->id, $lugar[$clave]['empresa_id'], $lugar[$clave]['sede_id'], $lugar[$clave]['sucursal_id'])]);
                $cargo = $enCada->unique()->count() === 1 ? $enCada->first() : $cargos($u->id);

                return [
                    'id' => $u->id,
                    'nombre' => $u->name,
                    'detalle' => OperacionLinea::detalle($cargo, $u->cedula),
                    'detalles' => $enCada->reject(fn (?string $c) => $c === $cargo)->map(fn (?string $c) => OperacionLinea::detalle($c, $u->cedula))->all(),
                    'lugares' => $suyos,
                    'turnos' => $deTurno,
                ];
            })
            ->sortBy('nombre')->values()->all();
    }

    /**
     * Los lugares que ve donde puede trabajar cada persona activa de la línea, por su asignación (la regla de la
     * programación: OperacionLinea::tocaAsignacion). Solo quien tiene alguno.
     *
     * @return Collection<int, list<string>> las claves de sus lugares, por el id de la persona
     */
    private function lugaresDePersonas(OperacionLinea $op): Collection
    {
        return Asignacion::vigentes()->whereHas('lineas', fn ($q) => $q->whereKey($op->linea->id))
            ->whereHas('usuario', fn ($q) => $q->where('activo', true))
            ->get(['id', 'user_id', 'empresa_id', 'sede_id', 'sucursal_id'])
            ->filter(fn (Asignacion $a) => $op->tocaAsignacion($a))
            ->groupBy('user_id')
            ->map(fn (Collection $suyas) => $suyas->flatMap(fn (Asignacion $a) => $op->lugaresDe($a))->unique()->values()->all())
            ->reject(fn (array $claves) => $claves === []);
    }

    /** Si la persona está programada ese día en ese lugar de la línea (aunque su asignación sea en otro). */
    private function programadaEn(OperacionLinea $op, int $persona, string $fecha, array $lugar): bool
    {
        return ProgramacionAsignacion::where('user_id', $persona)
            ->whereHas('programacion', fn ($q) => $q->where('linea_servicio_id', $op->linea->id)->whereDate('fecha', $fecha)
                ->where('empresa_id', $lugar['empresa_id'])->where('sede_id', $lugar['sede_id'])->where('sucursal_id', $lugar['sucursal_id']))
            ->exists();
    }
}
