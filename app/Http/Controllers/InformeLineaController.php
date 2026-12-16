<?php

namespace App\Http\Controllers;

use App\Models\AccionDesempeno;
use App\Models\Asignacion;
use App\Models\LineaServicio;
use App\Models\NovedadLinea;
use App\Models\Programacion;
use App\Models\ProgramacionAsignacion;
use App\Services\InformeLinea\ExportadorInformeLinea;
use App\Services\InformeLinea\JornadaLinea;
use App\Support\OperacionLinea;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Informe diario de una línea sin Drivin: por cada lugar programado, su personal, la asistencia, la cobertura y las
 * novedades del día. Se descarga en Excel con el formato del informe de logística.
 */
class InformeLineaController extends Controller
{
    public function index(Request $request, LineaServicio $linea, JornadaLinea $jornada): Response|RedirectResponse
    {
        // Logística tiene su informe (el de Drivin)
        if ($linea->esLogistica()) {
            return redirect()->route('informes.index');
        }
        $op = OperacionLinea::para($request->user(), $linea, 'informes.ver');
        $pedida = $request->validate(['fecha' => ['nullable', 'date_format:Y-m-d']])['fecha'] ?? null;

        // Sin fecha: la última jornada con programación o novedades (hasta hoy)
        $fechas = fn () => $op->filtrar(Programacion::query(), 'programaciones')->where('linea_servicio_id', $linea->id)->select('fecha')
            ->union($op->filtrar(NovedadLinea::query(), 'novedades_linea')->where('linea_servicio_id', $linea->id)->select('fecha'));
        $ultima = DB::query()->fromSub($fechas(), 'f')->where('fecha', '<=', today()->toDateString())->max('fecha');
        $fecha = Carbon::parse($pedida ?? $ultima ?? today());
        $anterior = DB::query()->fromSub($fechas(), 'f')->where('fecha', '<', $fecha->toDateString())->max('fecha');
        $siguiente = DB::query()->fromSub($fechas(), 'f')->where('fecha', '>', $fecha->toDateString())->min('fecha');

        $lugares = $jornada->lugares($op, $fecha, $fecha);
        $personas = $lugares->flatMap(fn ($l) => $l['personas']->pluck('user_id'))->unique()->values();
        // Las acciones del día de cada persona. En cada fila, las de ese lugar, las del lugar que lo contiene o que él
        // contiene (la de una novedad de toda la empresa sale en la fila de su sede) y las que no tienen uno (las de antes
        // de guardarlo). Quien ve a la persona en dos sedes no ve la acción de la una en la fila de la otra
        $acciones = AccionDesempeno::where('linea_servicio_id', $linea->id)->whereDate('fecha', $fecha)
            ->whereIn('user_id', $personas)
            // Las de lo que ve: no las que la otra empresa de la persona le registró
            ->visiblesPara($request->user(), $op->alcance)
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');
        $accionesEn = function (int $persona, Programacion $p) use ($acciones) {
            $lugar = [$p->empresa_id, $p->sede_id, $p->sucursal_id];

            return ($acciones[$persona] ?? collect())->filter(fn (AccionDesempeno $a) => $a->empresa_id === null
                || Asignacion::abarca([$a->empresa_id, $a->sede_id, $a->sucursal_id], $lugar)
                || Asignacion::abarca($lugar, [$a->empresa_id, $a->sede_id, $a->sucursal_id]))->values();
        };
        // Su cargo en ese lugar (el de su asignación allí), no el general
        $cargos = OperacionLinea::cargos($linea, $personas);

        return Inertia::render('lineas/informe', [
            'linea' => ['id' => $linea->id, 'slug' => $linea->slug, 'nombre' => $linea->nombre, 'icono' => $linea->icono],
            'fecha' => $fecha->toDateString(),
            // Para el selector de fecha: el hoy del servidor y la jornada más reciente (a la que vuelve)
            'hoy' => today()->toDateString(),
            'ultima' => $ultima ? Carbon::parse($ultima)->toDateString() : null,
            'anterior' => $anterior ? Carbon::parse($anterior)->toDateString() : null,
            'siguiente' => $siguiente ? Carbon::parse($siguiente)->toDateString() : null,
            // Con las cuentas del día del tablero y la programación (JornadaLinea::resumenDia): la misma franja, las mismas reglas
            'resumen' => [
                'lugares' => $lugares->whereNotNull('programacion')->count(),
                'incompletos' => $lugares->whereNotNull('programacion')->filter(fn ($l) => $l['programadas'] < $l['requeridas'])->count(),
                'requeridas' => $lugares->sum('requeridas'),
                'necesarias' => $lugares->sum(fn ($l) => $l['requeridas'] ?: $l['programadas']),
                'programadas' => $lugares->sum('programadas'),
                'presentes' => $lugares->sum('presentes'),
                'tarde' => $lugares->sum('tarde'),
                'faltas' => $lugares->sum('faltas'),
                'justificadas' => $lugares->sum('justificadas'),
                'sinRegistrar' => $lugares->sum('sinRegistrar'),
                'novedades' => $lugares->sum(fn ($l) => $l['novedades']->count()),
                'cobertura' => JornadaLinea::cobertura($lugares),
            ],
            'lugares' => $lugares->map(fn ($l) => [
                'lugar' => $l['lugar'],
                'programado' => $l['programacion'] !== null,
                'requeridas' => $l['requeridas'],
                'programadas' => $l['programadas'],
                'presentes' => $l['presentes'],
                'faltas' => $l['faltas'],
                'sinRegistrar' => $l['sinRegistrar'],
                'cobertura' => $l['cobertura'],
                'observaciones' => $l['programacion']?->observaciones,
                'personas' => $l['personas']->map(fn (ProgramacionAsignacion $a) => [
                    'id' => $a->id,
                    'nombre' => $a->persona?->name ?? 'Persona eliminada',
                    'cargo' => $cargos($a->persona?->id, $l['programacion']->empresa_id, $l['programacion']->sede_id, $l['programacion']->sucursal_id),
                    'turno' => $a->hora_entrada ? substr($a->hora_entrada, 0, 5).($a->hora_salida ? ' a '.substr($a->hora_salida, 0, 5) : '') : null,
                    'asistencia' => $a->asistencia?->value,
                    'asistenciaTexto' => $a->asistencia?->label(),
                    'llegada' => $a->hora_llegada ? substr($a->hora_llegada, 0, 5) : null,
                    'observacion' => $a->observacion,
                    'novedades' => $l['novedades']->where('user_id', $a->user_id)->map(fn (NovedadLinea $n) => "{$n->tipo}: {$n->descripcion}")->values(),
                    'acciones' => $accionesEn($a->user_id, $l['programacion'])->map(fn (AccionDesempeno $x) => $x->tipo->label())->values(),
                ])->values(),
                // Las novedades del lugar que no son de una persona programada
                'novedades' => $l['novedades']->reject(fn (NovedadLinea $n) => $n->user_id && $l['personas']->contains('user_id', $n->user_id))
                    ->map(fn (NovedadLinea $n) => ['id' => $n->id, 'tipo' => $n->tipo, 'gravedad' => $n->gravedad, 'descripcion' => $n->descripcion, 'persona' => $n->persona?->name, 'estado' => NovedadLinea::ESTADOS[$n->estado] ?? $n->estado])
                    ->values(),
            ])->values(),
        ]);
    }

    public function descargar(Request $request, LineaServicio $linea, ExportadorInformeLinea $exportador): StreamedResponse
    {
        abort_if($linea->esLogistica(), 404);
        $op = OperacionLinea::para($request->user(), $linea, 'informes.descargar');
        $datos = $request->validate([
            'desde' => ['required', 'date'],
            'hasta' => ['required', 'date', 'after_or_equal:desde'],
        ], ['hasta.after_or_equal' => 'La fecha final no puede ser antes de la inicial.']);
        $desde = Carbon::parse($datos['desde']);
        $hasta = Carbon::parse($datos['hasta']);
        if ($desde->diffInDays($hasta) > 92) {
            throw ValidationException::withMessages(['hasta' => 'El periodo puede ser de hasta tres meses.']);
        }
        $nombre = "Informe diario {$linea->nombre} ".($desde->isSameDay($hasta) ? $desde->toDateString() : $desde->toDateString().' a '.$hasta->toDateString()).'.xlsx';

        return response()->streamDownload(fn () => $exportador->escribir($op, $desde, $hasta), $nombre, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }
}
