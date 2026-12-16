<?php

namespace App\Http\Controllers;

use App\Enums\EstadoAsistencia;
use App\Models\Bitacora;
use App\Models\LineaServicio;
use App\Models\Programacion;
use App\Models\ProgramacionAsignacion;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\InformeLinea\JornadaLinea;
use App\Support\OperacionLinea;
use App\Support\TurnosDelDia;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Programación diaria de cada línea de servicio: cuántas personas se requieren en cada empresa, sede o sucursal,
 * quiénes van (con su turno y, en logística, su vehículo y su ruta) y su asistencia.
 */
class ProgramacionController extends Controller
{
    public function index(Request $request, LineaServicio $linea): Response
    {
        $op = OperacionLinea::para($request->user(), $linea, 'programacion.ver');
        $filtros = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d'], 'lugar' => ['nullable', 'string', 'max:40']]);
        $fecha = Carbon::parse($filtros['fecha'] ?? today());
        $lugar = $op->lugarDe($filtros['lugar'] ?? null);

        $programaciones = $op->filtrar(Programacion::query(), 'programaciones')
            ->where('linea_servicio_id', $linea->id)
            ->whereDate('fecha', $fecha)
            ->when($lugar, fn ($q) => $q->where('empresa_id', $lugar['empresa_id'])
                ->when($lugar['sede_id'], fn ($s, int $id) => $s->where('sede_id', $id))
                ->when($lugar['sucursal_id'], fn ($s, int $id) => $s->where('sucursal_id', $id)))
            ->with(['empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre', 'asignaciones.persona:id,name,cedula,cargo', 'asignaciones.vehiculo:id,placa', 'asignaciones.registradaPor:id,name'])
            ->get()
            ->sortBy(fn (Programacion $p) => $p->lugar())
            ->values();

        // A quién se puede programar en cada lugar, y dónde más tiene turno ese día: en cualquier línea o empresa, aunque
        // quien mira no la vea (entonces se dice "otra operación", con el horario, sin nombrar la empresa)
        $candidatos = $programaciones->mapWithKeys(fn (Programacion $p) => [$p->id => $op->personasEn($p->empresa_id, $p->sede_id, $p->sucursal_id, $fecha)]);
        $deLaLinea = $op->personasDeLaLinea($fecha);
        $ids = $programaciones->flatMap(fn (Programacion $p) => $p->asignaciones->pluck('user_id'))
            ->merge($candidatos->flatMap(fn ($c) => $c->pluck('id')))
            ->merge($deLaLinea->pluck('persona.id'));
        $turnos = new TurnosDelDia($request->user(), $fecha, $linea->id, $ids);
        // Junto a cada persona, su cargo en ese lugar (el de su asignación allí) y su cédula
        $cargos = OperacionLinea::cargos($linea, $ids);
        $detalle = fn (?User $u, Programacion $p) => $u ? OperacionLinea::detalle($cargos($u->id, $p->empresa_id, $p->sede_id, $p->sucursal_id), $u->cedula) : '';

        $filas = $programaciones->map(function (Programacion $p) use ($candidatos, $turnos, $detalle) {
            $personas = $p->asignaciones->sortBy(fn ($a) => sprintf('%05d', $a->orden ?? 99999).'|'.($a->hora_entrada ?? '99').'|'.$a->persona?->name)->values();
            $presentes = $personas->filter(fn ($a) => $a->asistencia?->presente())->count();

            return [
                'id' => $p->id,
                'lugar' => $p->lugar(),
                'clave' => OperacionLinea::clave($p->empresa_id, $p->sede_id, $p->sucursal_id),
                'requeridas' => $p->personas_requeridas,
                'vehiculos' => $p->vehiculos_requeridos,
                'observaciones' => $p->observaciones,
                'presentes' => $presentes,
                'personas' => $personas->map(fn (ProgramacionAsignacion $a) => [
                    'id' => $a->id,
                    'userId' => $a->user_id,
                    'nombre' => $a->persona?->name ?? 'Persona eliminada',
                    'detalle' => $detalle($a->persona, $p),
                    'entrada' => $a->hora_entrada ? substr($a->hora_entrada, 0, 5) : null,
                    'salida' => $a->hora_salida ? substr($a->hora_salida, 0, 5) : null,
                    'vehiculoId' => $a->vehiculo_id,
                    'placa' => $a->vehiculo?->placa,
                    'ruta' => $a->ruta,
                    'asistencia' => $a->asistencia?->value,
                    'llegada' => $a->hora_llegada ? substr($a->hora_llegada, 0, 5) : null,
                    'observacion' => $a->observacion,
                    'registradaPor' => $a->registradaPor?->name,
                    // También programada en otro lugar ese día
                    'otrosLugares' => $turnos->describirOtros($a->user_id, $p->id),
                ])->values(),
                'candidatos' => $candidatos[$p->id]
                    ->reject(fn (User $u) => $p->asignaciones->contains('user_id', $u->id))
                    ->map(fn (User $u) => [
                        'id' => $u->id,
                        'nombre' => $u->name,
                        'detalle' => $detalle($u, $p),
                        'otrosLugares' => $turnos->describirOtros($u->id),
                    ])->values(),
            ];
        });

        $todas = $filas->flatMap(fn ($f) => $f['personas']);
        $registradas = $todas->whereNotNull('asistencia');
        $lugares = $filas->map(fn ($f) => ['requeridas' => $f['requeridas'], 'programadas' => $f['personas']->count(), 'presentes' => $f['presentes']]);

        // Cualquiera de la línea se puede programar en cualquier lugar: cada lugar ofrece primero a las suyas. Fuera de
        // su asignación, su cargo es el suyo (o el de toda la línea)
        $personasLinea = $deLaLinea->map(fn (array $x) => [
            'id' => $x['persona']->id,
            'nombre' => $x['persona']->name,
            'detalle' => OperacionLinea::detalle($cargos($x['persona']->id), $x['persona']->cedula),
            'asignadaEn' => $x['asignadaEn'],
            'otrosLugares' => $turnos->describirOtros($x['persona']->id),
        ])->values();

        // Para copiar: el último día anterior con programación en lo que ve
        $anterior = $op->filtrar(Programacion::query(), 'programaciones')->where('linea_servicio_id', $linea->id)
            ->whereDate('fecha', '<', $fecha)->max('fecha');

        return Inertia::render('lineas/programacion', [
            'linea' => ['id' => $linea->id, 'slug' => $linea->slug, 'nombre' => $linea->nombre, 'icono' => $linea->icono, 'logistica' => $linea->esLogistica()],
            'fecha' => $fecha->toDateString(),
            // El hoy del servidor (el de los datos): el selector de fecha dice "Hoy" y ofrece volver a él
            'hoy' => today()->toDateString(),
            'esFutura' => $fecha->isAfter(today()),
            'filtros' => ['lugar' => $lugar['clave'] ?? ''],
            'lugares' => $op->lugares()->map(fn ($l) => ['valor' => $l['clave'], 'texto' => $l['nombre'], 'detalle' => $l['detalle']])->values(),
            'programaciones' => $filas,
            'personasLinea' => $personasLinea,
            // Con las mismas cuentas del día en el tablero y el inicio (JornadaLinea::resumenDia), sobre lo que se ve
            'resumen' => [
                'lugares' => $lugares->count(),
                'incompletos' => $lugares->filter(fn ($l) => $l['programadas'] < $l['requeridas'])->count(),
                'requeridas' => $filas->sum('requeridas'),
                'necesarias' => $lugares->sum(fn ($l) => $l['requeridas'] ?: $l['programadas']),
                'programadas' => $todas->count(),
                'presentes' => $registradas->filter(fn ($a) => EstadoAsistencia::from($a['asistencia'])->presente())->count(),
                'tarde' => $registradas->where('asistencia', EstadoAsistencia::Tarde->value)->count(),
                'faltas' => $registradas->where('asistencia', EstadoAsistencia::Falta->value)->count(),
                'justificadas' => $registradas->filter(fn ($a) => EstadoAsistencia::from($a['asistencia'])->justificada())->count(),
                'sinRegistrar' => $todas->whereNull('asistencia')->count(),
                'cobertura' => JornadaLinea::cobertura($lugares),
            ],
            'copiarDe' => $anterior ? Carbon::parse($anterior)->toDateString() : null,
            'estados' => EstadoAsistencia::opciones(),
            'vehiculos' => $linea->esLogistica()
                ? Vehiculo::where('activo', true)->orderBy('placa')->get(['id', 'placa', 'tipo'])->map(fn (Vehiculo $v) => ['valor' => (string) $v->id, 'texto' => $v->placa, 'detalle' => $v->tipo])
                : [],
        ]);
    }

    /** Programa un lugar ese día (o cambia cuántas personas requiere, si ya estaba programado). */
    public function store(Request $request, LineaServicio $linea): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $linea, 'programacion.editar');
        $datos = $this->validar($request, $linea) + $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'lugar' => ['required', 'string'],
        ], ['lugar.required' => 'Elige dónde se presta el servicio.']);
        $lugar = $op->lugarDe($datos['lugar']);
        if (! $lugar) {
            throw ValidationException::withMessages(['lugar' => 'Elige uno de los lugares de la lista.']);
        }

        $programacion = Programacion::firstOrNew([
            'fecha' => $datos['fecha'], 'linea_servicio_id' => $linea->id,
            'empresa_id' => $lugar['empresa_id'], 'sede_id' => $lugar['sede_id'], 'sucursal_id' => $lugar['sucursal_id'],
        ]);
        $nueva = ! $programacion->exists;
        $programacion->fill([
            'personas_requeridas' => $datos['personas_requeridas'],
            'vehiculos_requeridos' => $datos['vehiculos_requeridos'] ?? 0,
            'observaciones' => $datos['observaciones'],
            'creado_por' => $programacion->creado_por ?? $request->user()->id,
        ])->save();

        return back()->with('success', $nueva ? "{$lugar['nombre']} quedó programado: ahora agrega a las personas." : "Programación de {$lugar['nombre']} actualizada.");
    }

    public function update(Request $request, Programacion $programacion): RedirectResponse
    {
        $this->autorizar($request->user(), $programacion, 'programacion.editar');
        $programacion->update($this->validar($request, $programacion->linea));

        return back()->with('success', "Programación de {$programacion->lugar()} actualizada.");
    }

    public function destroy(Request $request, Programacion $programacion): RedirectResponse
    {
        $this->autorizar($request->user(), $programacion, 'programacion.editar');
        // No se borra nada: queda marcada como quitada, con su asistencia (si la tenía) en el historial
        $lugar = $programacion->lugar();
        Bitacora::registrar('eliminada', $programacion, ['lugar' => $lugar, 'fecha' => $programacion->fecha->toDateString()]);
        $programacion->delete();

        return back()->with('success', "Se quitó la programación de {$lugar}.");
    }

    /**
     * Quita la programación completa de un día (los lugares que se ven), aunque tenga asistencia: no se borra nada,
     * queda marcada con quién y cuándo, y la asistencia se conserva en el historial. Ese día queda para programar
     * desde cero o copiando otro.
     */
    public function quitarDia(Request $request, LineaServicio $linea): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $linea, 'programacion.editar');
        $fecha = $request->validate(['fecha' => ['required', 'date_format:Y-m-d']])['fecha'];
        $programaciones = $op->filtrar(Programacion::query(), 'programaciones')->where('linea_servicio_id', $linea->id)->whereDate('fecha', $fecha)->get();
        if ($programaciones->isEmpty()) {
            return back()->with('error', 'Ese día no tiene programación que quitar.');
        }

        DB::transaction(function () use ($programaciones, $fecha) {
            foreach ($programaciones as $p) {
                Bitacora::registrar('eliminada', $p, ['lugar' => $p->lugar(), 'fecha' => $fecha, 'dia_completo' => true, 'personas' => $p->asignaciones()->count()]);
                $p->delete();
            }
        });
        $n = $programaciones->count();

        return back()->with('success', $n === 1 ? 'Se quitó la programación del día (1 lugar).' : "Se quitó la programación del día ({$n} lugares).");
    }

    /** Pasa a una persona programada a otro lugar el mismo día, con su turno y su asistencia. */
    public function moverPersona(Request $request, ProgramacionAsignacion $fila): RedirectResponse
    {
        $origen = $fila->programacion;
        $this->autorizar($request->user(), $origen, 'programacion.editar');
        $id = $request->validate(['programacion_id' => ['required', 'integer']], ['programacion_id.required' => 'Elige a qué lugar pasa.'])['programacion_id'];
        $destino = Programacion::whereKey($id)->where('linea_servicio_id', $origen->linea_servicio_id)->whereDate('fecha', $origen->fecha)->first();
        if (! $destino || $destino->is($origen)) {
            throw ValidationException::withMessages(['programacion_id' => 'Elige otro de los lugares programados ese día.']);
        }
        $this->autorizar($request->user(), $destino, 'programacion.editar');
        if ($destino->asignaciones()->where('user_id', $fila->user_id)->exists()) {
            throw ValidationException::withMessages(['programacion_id' => "{$fila->persona?->name} ya está programada en {$destino->lugar()} ese día."]);
        }
        // Lleva su turno: no puede quedar a la misma hora que otro suyo ese día, en esta u otra operación
        $turnos = new TurnosDelDia($request->user(), $origen->fecha, $origen->linea_servicio_id, [$fila->user_id]);
        if ($cruce = $turnos->cruce($fila->user_id, $fila->hora_entrada, $fila->hora_salida, $origen->id)) {
            throw ValidationException::withMessages(['programacion_id' => $turnos->mensajeCruce($fila->persona?->name ?? 'La persona', $cruce).' Cambia primero su turno.']);
        }

        $ultimo = $destino->asignaciones()->max('orden');
        Bitacora::registrar('movida', $fila, ['persona' => $fila->persona?->name, 'de' => $origen->lugar(), 'a' => $destino->lugar(), 'fecha' => $origen->fecha->toDateString()]);
        $fila->update(['programacion_id' => $destino->id, 'orden' => $ultimo === null ? null : $ultimo + 1]);

        return back()->with('success', "{$fila->persona?->name} pasó a {$destino->lugar()}.");
    }

    /** El orden de las personas de un lugar, como lo deja quien programa. */
    public function ordenar(Request $request, Programacion $programacion): RedirectResponse
    {
        $this->autorizar($request->user(), $programacion, 'programacion.editar');
        $ids = $request->validate(['personas' => ['required', 'array', 'max:500'], 'personas.*' => ['integer']])['personas'];
        $filas = $programacion->asignaciones()->get()->keyBy('id');
        $orden = collect($ids)->unique()->filter(fn ($id) => $filas->has($id))->values();

        DB::transaction(function () use ($orden, $filas) {
            foreach ($orden as $i => $id) {
                $filas[$id]->update(['orden' => $i + 1]);
            }
            // Quien no venía en la lista (agregado mientras tanto) va al final
            $n = $orden->count();
            foreach ($filas->except($orden->all()) as $fila) {
                $fila->update(['orden' => ++$n]);
            }
        });

        return back()->with('success', "Orden de {$programacion->lugar()} guardado.");
    }

    /** Copia la programación de otro día (lugares, personas y turnos; sin la asistencia) en los lugares aún sin programar. */
    public function copiar(Request $request, LineaServicio $linea): RedirectResponse
    {
        $op = OperacionLinea::para($request->user(), $linea, 'programacion.editar');
        $datos = $request->validate([
            'desde' => ['required', 'date_format:Y-m-d'],
            'fecha' => ['required', 'date_format:Y-m-d', 'different:desde'],
        ]);

        $origen = $op->filtrar(Programacion::query(), 'programaciones')->where('linea_servicio_id', $linea->id)
            ->whereDate('fecha', $datos['desde'])->with('asignaciones')->get();
        $yaProgramados = $op->filtrar(Programacion::query(), 'programaciones')->where('linea_servicio_id', $linea->id)
            ->whereDate('fecha', $datos['fecha'])->get()
            ->map(fn (Programacion $p) => OperacionLinea::clave($p->empresa_id, $p->sede_id, $p->sucursal_id));

        $copiadas = 0;
        $disponibles = null;
        $dia = Carbon::parse($datos['fecha']);
        // Los turnos que ya tienen ese día, en esta y en las demás operaciones: quien quedaría a la misma hora en dos
        // lugares no se copia (se dice quién), y quien tiene otro turno sin horas se copia con un aviso
        $turnos = new TurnosDelDia($request->user(), $dia, $linea->id, $origen->flatMap(fn (Programacion $p) => $p->asignaciones->pluck('user_id')));
        $cruzadas = [];
        $sinComparar = [];
        DB::transaction(function () use ($origen, $yaProgramados, $datos, $linea, $request, $op, $dia, $turnos, &$copiadas, &$disponibles, &$cruzadas, &$sinComparar) {
            foreach ($origen as $p) {
                $clave = OperacionLinea::clave($p->empresa_id, $p->sede_id, $p->sucursal_id);
                if ($yaProgramados->contains($clave) || ! $op->incluye($p->empresa_id, $p->sede_id, $p->sucursal_id)) {
                    continue;
                }
                $nueva = Programacion::create([
                    ...$p->only(['empresa_id', 'sede_id', 'sucursal_id', 'personas_requeridas', 'vehiculos_requeridos', 'observaciones']),
                    'fecha' => $datos['fecha'], 'linea_servicio_id' => $linea->id, 'creado_por' => $request->user()->id,
                ]);
                // Solo quien sigue en la línea ese día (aunque lo hayan programado fuera de su asignación)
                $disponibles ??= $op->personasDeLaLinea($dia)->pluck('persona.id');
                foreach ($p->asignaciones->whereIn('user_id', $disponibles) as $a) {
                    if ($turnos->cruce($a->user_id, $a->hora_entrada, $a->hora_salida)) {
                        $cruzadas[] = $a->user_id;

                        continue;
                    }
                    if ($turnos->sinComparar($a->user_id, $a->hora_entrada, $a->hora_salida)) {
                        $sinComparar[] = $a->user_id;
                    }
                    $copia = $nueva->asignaciones()->create($a->only(['user_id', 'orden', 'hora_entrada', 'hora_salida', 'vehiculo_id', 'ruta']));
                    $turnos->agregar($copia->setRelation('programacion', $nueva));
                }
                $copiadas++;
            }
        });

        if (! $copiadas) {
            return back()->with('error', 'No había nada que copiar: los lugares de ese día ya están programados.');
        }
        $nombres = fn (array $ids) => User::whereIn('id', array_unique($ids))->orderBy('name')->pluck('name')->all();
        $noCopiadas = $nombres($cruzadas);

        return back()->with('success', implode(' ', array_filter([
            $copiadas === 1 ? 'Se copió la programación de 1 lugar.' : "Se copió la programación de {$copiadas} lugares.",
            $noCopiadas ? 'No se copió a '.TurnosDelDia::enumerar($noCopiadas).': ese día ya '.(count($noCopiadas) === 1 ? 'tiene' : 'tienen').' un turno a la misma hora en otro lugar.' : null,
            TurnosDelDia::avisoSinComparar($nombres($sinComparar)),
        ])));
    }

    /** Agrega personas a la programación de un lugar, con el mismo turno. */
    public function agregarPersonas(Request $request, Programacion $programacion): RedirectResponse
    {
        $op = $this->autorizar($request->user(), $programacion, 'programacion.editar');
        $datos = $request->validate([
            'personas' => ['required', 'array', 'min:1', 'max:200'],
            'personas.*' => ['integer'],
            'hora_entrada' => ['nullable', 'date_format:H:i'],
            'hora_salida' => ['nullable', 'date_format:H:i'],
        ], ['personas.required' => 'Elige al menos una persona.', 'hora_entrada.date_format' => 'Escribe la hora como 07:00.', 'hora_salida.date_format' => 'Escribe la hora como 17:00.']);

        // Cualquiera de la línea, aunque su asignación sea en otro lugar
        $disponibles = $op->personasDeLaLinea($programacion->fecha)->pluck('persona.id');
        $elegidas = collect($datos['personas'])->unique()->filter(fn ($id) => $disponibles->contains($id));
        if ($elegidas->isEmpty()) {
            throw ValidationException::withMessages(['personas' => 'Esas personas no trabajan en esta línea.']);
        }

        // Nadie queda a la misma hora en dos lugares ese día (en esta línea o en otra empresa): si el turno se cruza no se
        // agrega a nadie y se dice con quién, para desmarcarla o cambiar la hora. Sin horas para comparar, solo se avisa
        $entrada = $datos['hora_entrada'] ?? null;
        $salida = $datos['hora_salida'] ?? null;
        $turnos = new TurnosDelDia($request->user(), $programacion->fecha, $programacion->linea_servicio_id, $elegidas);
        $nombres = User::whereIn('id', $elegidas)->orderBy('name')->pluck('name', 'id');
        $cruces = $nombres->map(fn (string $nombre, int $id) => ($t = $turnos->cruce($id, $entrada, $salida, $programacion->id)) ? $turnos->mensajeCruce($nombre, $t) : null)->filter();
        if ($cruces->isNotEmpty()) {
            throw ValidationException::withMessages(['personas' => $cruces->implode(' ').($cruces->count() === 1 ? ' Desmárcala o cambia el turno.' : ' Desmárcalas o cambia el turno.')]);
        }

        $ultimo = $programacion->asignaciones()->max('orden');
        foreach ($elegidas as $id) {
            $programacion->asignaciones()->firstOrCreate(['user_id' => $id], [
                'hora_entrada' => $entrada,
                'hora_salida' => $salida,
                // Si el lugar ya tiene un orden puesto a mano, quien llega va al final
                'orden' => $ultimo === null ? null : ++$ultimo,
            ]);
        }
        $n = $elegidas->count();
        $sinComparar = $nombres->filter(fn (string $nombre, int $id) => $turnos->sinComparar($id, $entrada, $salida, $programacion->id))->values()->all();

        return back()->with('success', trim(($n === 1 ? 'Se agregó 1 persona a la programación.' : "Se agregaron {$n} personas a la programación.").' '.TurnosDelDia::avisoSinComparar($sinComparar)));
    }

    /** Cambia el turno (y en logística el vehículo y la ruta) de una persona programada. */
    public function actualizarPersona(Request $request, ProgramacionAsignacion $fila): RedirectResponse
    {
        $this->autorizar($request->user(), $fila->programacion, 'programacion.editar');
        $logistica = $fila->programacion->linea->esLogistica();
        $datos = $request->validate([
            'hora_entrada' => ['nullable', 'date_format:H:i'],
            'hora_salida' => ['nullable', 'date_format:H:i'],
            'vehiculo_id' => [Rule::excludeIf(! $logistica), 'nullable', 'integer', Rule::exists('vehiculos', 'id')->where('activo', true)],
            'ruta' => [Rule::excludeIf(! $logistica), 'nullable', 'string', 'max:120'],
        ], ['hora_entrada.date_format' => 'Escribe la hora como 07:00.', 'hora_salida.date_format' => 'Escribe la hora como 17:00.', 'vehiculo_id.exists' => 'Elige un vehículo activo de la flota.']);
        $nombre = $fila->persona?->name ?? 'La persona';
        // El nuevo horario no puede pisar otro turno suyo ese día, en esta u otra operación
        $turnos = new TurnosDelDia($request->user(), $fila->programacion->fecha, $fila->programacion->linea_servicio_id, [$fila->user_id]);
        $entrada = $datos['hora_entrada'] ?? null;
        $salida = $datos['hora_salida'] ?? null;
        $cambia = $entrada !== ($fila->hora_entrada ? substr($fila->hora_entrada, 0, 5) : null) || $salida !== ($fila->hora_salida ? substr($fila->hora_salida, 0, 5) : null);
        if ($cambia && ($cruce = $turnos->cruce($fila->user_id, $entrada, $salida, $fila->programacion_id))) {
            throw ValidationException::withMessages(['hora_entrada' => $turnos->mensajeCruce($nombre, $cruce)]);
        }
        $fila->update($datos);
        $aviso = $cambia && $turnos->sinComparar($fila->user_id, $entrada, $salida, $fila->programacion_id) ? TurnosDelDia::avisoSinComparar([$nombre]) : null;

        return back()->with('success', trim("Turno de {$nombre} actualizado. {$aviso}"));
    }

    public function quitarPersona(Request $request, ProgramacionAsignacion $fila): RedirectResponse
    {
        $this->autorizar($request->user(), $fila->programacion, 'programacion.editar');
        $nombre = $fila->persona?->name ?? 'La persona';
        // No se borra nada: queda marcada como quitada (con su asistencia, si la tenía)
        Bitacora::registrar('eliminada', $fila, ['persona' => $nombre, 'lugar' => $fila->programacion->lugar(), 'fecha' => $fila->programacion->fecha->toDateString()]);
        $fila->delete();

        return back()->with('success', "{$nombre} ya no está en la programación de este día.");
    }

    /** Registra (o quita) la asistencia de una persona programada. */
    public function asistencia(Request $request, ProgramacionAsignacion $fila): RedirectResponse
    {
        $this->autorizar($request->user(), $fila->programacion, 'programacion.asistencia');
        $this->noEsFutura($fila->programacion);
        $datos = $request->validate([
            'asistencia' => ['nullable', Rule::enum(EstadoAsistencia::class)],
            'hora_llegada' => ['nullable', 'date_format:H:i'],
            'observacion' => ['nullable', 'string', 'max:255'],
        ], ['hora_llegada.date_format' => 'Escribe la hora como 07:20.']);
        $estado = isset($datos['asistencia']) ? EstadoAsistencia::from($datos['asistencia']) : null;
        // Nadie está presente en dos lugares a la misma hora (p. ej. en dos empresas que no ven la una la otra). Se revisa
        // al pasar a presente: a quien ya lo estaba se le puede corregir la hora de llegada o la observación
        if ($estado?->presente() && ! $fila->asistencia?->presente()) {
            $turnos = new TurnosDelDia($request->user(), $fila->programacion->fecha, $fila->programacion->linea_servicio_id, [$fila->user_id]);
            if ($cruce = $turnos->cruce($fila->user_id, $fila->hora_entrada, $fila->hora_salida, $fila->programacion_id, soloPresentes: true)) {
                throw ValidationException::withMessages(['asistencia' => $turnos->mensajeCruce($fila->persona?->name ?? 'La persona', $cruce, 'presente').' No puede estar en dos lugares a la misma hora.']);
            }
        }

        $fila->update([
            'asistencia' => $estado,
            // La hora de llegada solo dice algo si llegó tarde
            'hora_llegada' => $estado === EstadoAsistencia::Tarde ? ($datos['hora_llegada'] ?? null) : null,
            'observacion' => $estado ? (trim((string) ($datos['observacion'] ?? '')) ?: null) : null,
            'asistencia_por' => $estado ? $request->user()->id : null,
            'asistencia_en' => $estado ? now() : null,
        ]);

        return back()->with('success', $estado ? "{$fila->persona?->name}: {$estado->label()}." : "Se quitó la asistencia de {$fila->persona?->name}.");
    }

    /** Marca como presentes a todas las personas del lugar a las que aún no se les registra la asistencia. */
    public function asistenciaTodos(Request $request, Programacion $programacion): RedirectResponse
    {
        $this->autorizar($request->user(), $programacion, 'programacion.asistencia');
        $this->noEsFutura($programacion);
        // Quien ya quedó presente a la misma hora en otro lugar no se marca: se dice quién, para revisarlo una a una
        $pendientes = $programacion->asignaciones()->whereNull('asistencia')->with('persona:id,name')->get();
        $turnos = new TurnosDelDia($request->user(), $programacion->fecha, $programacion->linea_servicio_id, $pendientes->pluck('user_id'));
        $cruzadas = $pendientes->filter(fn (ProgramacionAsignacion $a) => $turnos->cruce($a->user_id, $a->hora_entrada, $a->hora_salida, $programacion->id, soloPresentes: true));
        $n = $programacion->asignaciones()->whereNull('asistencia')->whereNotIn('id', $cruzadas->pluck('id'))->update([
            'asistencia' => EstadoAsistencia::Asistio->value, 'asistencia_por' => $request->user()->id, 'asistencia_en' => now(),
        ]);
        $nombres = $cruzadas->map(fn (ProgramacionAsignacion $a) => $a->persona?->name ?? 'Persona eliminada')->sort()->values()->all();

        return back()->with('success', trim(($n === 1 ? '1 persona quedó presente.' : "{$n} personas quedaron presentes.")
            .($nombres ? ' '.TurnosDelDia::enumerar($nombres).(count($nombres) === 1 ? ' no: ya quedó presente' : ' no: ya quedaron presentes').' a la misma hora en otro lugar.' : '')));
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, LineaServicio $linea): array
    {
        $datos = $request->validate([
            'personas_requeridas' => ['required', 'integer', 'min:0', 'max:500'],
            'vehiculos_requeridos' => [Rule::excludeIf(! $linea->esLogistica()), 'nullable', 'integer', 'min:0', 'max:200'],
            'observaciones' => ['nullable', 'string', 'max:500'],
        ], ['personas_requeridas.required' => 'Escribe cuántas personas se requieren.']);
        $datos['observaciones'] = trim((string) ($datos['observaciones'] ?? '')) ?: null;

        return $datos;
    }

    private function autorizar(User $user, Programacion $programacion, string $permiso): OperacionLinea
    {
        $op = OperacionLinea::para($user, $programacion->linea, $permiso);
        abort_unless($op->incluye($programacion->empresa_id, $programacion->sede_id, $programacion->sucursal_id), 404);

        return $op;
    }

    private function noEsFutura(Programacion $programacion): void
    {
        if ($programacion->fecha->isAfter(today())) {
            throw ValidationException::withMessages(['asistencia' => 'Ese día aún no llega: la asistencia se registra el mismo día o después.']);
        }
    }
}
