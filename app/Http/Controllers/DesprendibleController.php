<?php

namespace App\Http\Controllers;

use App\Models\Bitacora;
use App\Models\DeudaPersonal;
use App\Models\FormaPago;
use App\Models\MovimientoNomina;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Services\Liquidacion\Desprendible;
use App\Services\Liquidacion\ExportadorDesprendibles;
use App\Services\Liquidacion\Nomina;
use App\Support\Quincena;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Los desprendibles de pago: se elige la quincena, se revisa lo que le toca a cada persona (sus turnos del cuadro, su
 * forma de pago, sus abonos y descuentos) y se descargan en Excel, uno o todos.
 */
class DesprendibleController extends Controller
{
    /** Un turno más corto o más largo se señala para revisar sus horas: suele ser una hora mal escrita. */
    private const MINUTOS_NORMALES = [60, 16 * 60];

    public function __construct(private Nomina $nomina) {}

    public function index(Request $request): Response
    {
        $ultimo = TurnoTrabajado::max('fecha');
        if (! $ultimo) {
            return Inertia::render('desprendibles/index', ['corte' => null]);
        }
        $quincena = $this->quincena($request) ?? Quincena::de(Carbon::parse($ultimo)->min(today()));
        ['desprendibles' => $todos, 'ocultas' => $ocultas] = $this->nomina->de($quincena, $request->user()->alcanceEn());
        $listos = $todos->filter(fn (Desprendible $d) => $d->falta() === null);

        return Inertia::render('desprendibles/index', [
            'corte' => [
                'quincena' => [...$quincena->fechas(), 'nombre' => $quincena->nombre(), 'abierta' => ! $quincena->hasta->isPast() || $quincena->hasta->isToday()],
                'anterior' => $quincena->anterior()->desde->toDateString(),
                'siguiente' => $quincena->siguiente()?->desde->toDateString(),
                'personas' => $todos->map(fn (Desprendible $d) => $this->fila($d)),
                'totales' => [
                    'personas' => $listos->count(),
                    ...collect(['devengado', 'auxilio', 'saludPension', 'descuentos', 'pagos', 'neto'])->mapWithKeys(fn (string $c) => [$c => $listos->sum($c)]),
                ],
                'ocultas' => $ocultas,
                'raros' => $todos->flatMap(fn (Desprendible $d) => $this->raros($d))->values(),
                'bloqueo' => $this->bloqueo($todos),
            ],
        ]);
    }

    public function descargar(Request $request, ExportadorDesprendibles $exportador): StreamedResponse|RedirectResponse
    {
        $personaId = $request->validate(['persona' => ['nullable', 'integer']])['persona'] ?? null;
        $quincena = $this->quincena($request) ?? abort(404);
        $todos = $this->nomina->de($quincena, $request->user()->alcanceEn(), $personaId === null ? null : (int) $personaId)['desprendibles'];
        abort_if($personaId !== null && $todos->isEmpty(), 404);
        if ($bloqueo = $this->bloqueo($todos)) {
            return to_route('desprendibles.index', ['quincena' => $quincena->desde->toDateString()])->with('error', $bloqueo);
        }
        $deQuien = $personaId === null ? 'Desprendibles' : 'Desprendible '.$todos->first()->persona->name;

        return response()->streamDownload(
            fn () => $exportador->escribir('php://output', $todos, resumen: $personaId === null),
            Str::squish((string) preg_replace('/[^\pL\pN .-]+/u', ' ', $deQuien))." {$quincena->desde->toDateString()} a {$quincena->hasta->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /** La forma de pago de una persona desde esta quincena, y sus abonos, descuentos y pagos en ella. */
    public function update(Request $request, int $persona): RedirectResponse
    {
        $quincena = $this->quincena($request) ?? abort(404);
        $actual = $this->nomina->de($quincena, $request->user()->alcanceEn(), $persona)['desprendibles']->first() ?? abort(404);
        $datos = $this->validar($request, $actual);

        DB::transaction(function () use ($request, $quincena, $actual, $datos) {
            // Dos personas guardando a la vez no pueden abonar más de lo que se debe
            User::withTrashed()->whereKey($actual->persona->id)->lockForUpdate()->first();
            $antes = $this->rastro($actual);
            $this->guardarForma($actual->persona->id, $quincena, $datos, $request->user()->id, $actual->forma);
            $this->guardarMovimientos($actual, $datos, $request->user()->id);
            $despues = $this->rastro($this->nomina->de($quincena, $request->user()->alcanceEn(), $actual->persona->id)['desprendibles']->first());
            if ($antes !== $despues) {
                Bitacora::registrar('desprendible_editado', $actual->persona, ['nombre' => $actual->persona->name, 'quincena' => $quincena->nombre(), 'antes' => $antes, 'despues' => $despues]);
            }
        });

        return back()->with('success', "Desprendible de {$actual->persona->name} guardado.");
    }

    /** Deja con prestaciones (turno de la tarifa, auxilio y descuento) a todos los que no tienen forma de pago. */
    public function formaDeTodos(Request $request): RedirectResponse
    {
        $quincena = $this->quincena($request) ?? abort(404);
        $faltan = $this->nomina->de($quincena, $request->user()->alcanceEn())['desprendibles']->filter(fn (Desprendible $d) => $d->forma === null);
        DB::transaction(function () use ($faltan, $quincena, $request) {
            foreach ($faltan as $d) {
                FormaPago::firstOrCreate(['user_id' => $d->persona->id, 'desde' => $quincena->desde->toDateString()], ['auxilio' => true, 'salud_pension' => true, 'registrada_por' => $request->user()->id]);
                Bitacora::registrar('desprendible_editado', $d->persona, ['nombre' => $d->persona->name, 'quincena' => $quincena->nombre(), 'forma' => 'Con prestaciones']);
            }
        });

        return back()->with('success', $faltan->count() === 1 ? 'Una persona quedó con prestaciones.' : "{$faltan->count()} personas quedaron con prestaciones.");
    }

    /** La que contiene el día pedido, o null si no se pidió. */
    private function quincena(Request $request): ?Quincena
    {
        $dia = $request->validate(['quincena' => ['nullable', 'date_format:Y-m-d']])['quincena'] ?? null;

        return $dia ? Quincena::de(Carbon::parse($dia)) : null;
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, Desprendible $actual): array
    {
        $pesos = ['numeric', 'min:0', 'max:999999999'];
        $datos = $request->validate([
            'propio' => ['required', 'boolean'],
            'turno' => ['nullable', 'required_if_accepted:propio', 'numeric', 'min:1000', 'max:99999999'],
            'turno_dominical' => ['nullable', 'numeric', 'min:1000', 'max:99999999'],
            'auxilio' => ['required', 'boolean'],
            'salud_pension' => ['required', 'boolean'],
            'deudas' => ['present', 'array', 'max:50'],
            'deudas.*.id' => ['nullable', 'integer'],
            'deudas.*.concepto' => ['required', 'string', 'max:120'],
            'deudas.*.valor' => ['required', ...$pesos, 'gt:0'],
            'deudas.*.abono' => ['required', ...$pesos],
            'movimientos' => ['present', 'array', 'max:50'],
            'movimientos.*.tipo' => ['required', 'in:'.MovimientoNomina::DESCUENTO.','.MovimientoNomina::PAGO],
            'movimientos.*.concepto' => ['required', 'string', 'max:120'],
            'movimientos.*.valor' => ['required', ...$pesos, 'gt:0'],
        ], [
            'turno.required_if_accepted' => 'Escribe cuánto gana por turno.',
            'turno.min' => 'Revisa el valor: es menor que $1.000.',
            'turno_dominical.min' => 'Revisa el valor: es menor que $1.000.',
            '*.*.concepto.required' => 'Escribe de qué es.',
            '*.*.valor.gt' => 'Escribe un valor mayor que 0.',
            'required' => 'Escribe este valor.',
            'numeric' => 'Escribe solo el número.',
            'min' => 'El valor es muy bajo.',
            'max' => 'Es demasiado largo o muy alto.',
        ]);

        $suyas = $actual->deudas->keyBy(fn (array $d) => $d['deuda']->id);
        $errores = [];
        foreach ($datos['deudas'] as $i => $d) {
            $deuda = isset($d['id']) ? ($suyas[$d['id']]['deuda'] ?? abort(404)) : null;
            // Cuentan también los abonos de quincenas siguientes ya registrados
            $otros = $deuda ? $deuda->abonos->reject(fn (MovimientoNomina $m) => $m->quincena->isSameDay($actual->quincena->desde))->sum('valor') : 0;
            if (round($otros + $d['abono'] - ($deuda?->valor ?? $d['valor']), 2) > 0) {
                $errores["deudas.{$i}.abono"] = 'Es más de lo que debe.';
            }
        }
        if ($errores) {
            throw ValidationException::withMessages($errores);
        }

        return $datos;
    }

    private function guardarForma(int $personaId, Quincena $quincena, array $datos, int $quien, ?FormaPago $actual): void
    {
        $forma = [
            'turno' => $datos['propio'] ? (float) $datos['turno'] : null,
            'turno_dominical' => $datos['propio'] && isset($datos['turno_dominical']) ? (float) $datos['turno_dominical'] : null,
            'auxilio' => (bool) $datos['auxilio'],
            'salud_pension' => (bool) $datos['salud_pension'],
        ];
        if ($actual && $actual->only(array_keys($forma)) === $forma) {
            return;
        }
        FormaPago::updateOrCreate(['user_id' => $personaId, 'desde' => $quincena->desde->toDateString()], [...$forma, 'registrada_por' => $quien]);
    }

    private function guardarMovimientos(Desprendible $actual, array $datos, int $quien): void
    {
        $de = ['user_id' => $actual->persona->id, 'quincena' => $actual->quincena->desde->toDateString()];
        MovimientoNomina::where('user_id', $de['user_id'])->whereDate('quincena', $de['quincena'])->delete();

        // Solo se quitan las que no tienen abonos de otras quincenas: esos ya se descontaron
        $quedan = collect($datos['deudas'])->pluck('id')->filter();
        foreach ($actual->deudas as $d) {
            if (! $quedan->contains($d['deuda']->id) && ! $d['otrosAbonos']) {
                $d['deuda']->delete();
            }
        }
        foreach ($datos['deudas'] as $d) {
            $id = $d['id'] ?? DeudaPersonal::create(['user_id' => $de['user_id'], 'desde' => $de['quincena'], 'concepto' => $d['concepto'], 'valor' => $d['valor'], 'registrada_por' => $quien])->id;
            if ($d['abono'] > 0) {
                MovimientoNomina::create([...$de, 'tipo' => MovimientoNomina::ABONO, 'deuda_id' => $id, 'valor' => $d['abono'], 'registrado_por' => $quien]);
            }
        }
        foreach ($datos['movimientos'] as $m) {
            MovimientoNomina::create([...$de, ...collect($m)->only(['tipo', 'concepto', 'valor'])->all(), 'registrado_por' => $quien]);
        }
    }

    /** Lo editable de un desprendible, para el historial. */
    private function rastro(Desprendible $d): array
    {
        return [
            'forma' => $d->forma?->only(['turno', 'turno_dominical', 'auxilio', 'salud_pension']),
            'deudas' => $d->deudas->map(fn (array $x) => ['concepto' => $x['deuda']->concepto, 'valor' => $x['deuda']->valor, 'abono' => $x['abono']])->all(),
            'movimientos' => $d->movimientos->map(fn (MovimientoNomina $m) => $m->only(['tipo', 'concepto', 'valor']))->all(),
        ];
    }

    private function fila(Desprendible $d): array
    {
        return [
            'id' => $d->persona->id,
            'nombre' => $d->persona->name,
            'cedula' => $d->persona->cedula,
            'falta' => $d->falta(),
            'forma' => $d->forma?->only(['turno', 'turno_dominical', 'auxilio', 'salud_pension']),
            'turnos' => count($d->turnos) + ($d->forma ? $d->sinTarifa->count() : 0),
            ...collect(['dias', 'devengado', 'auxilio', 'saludPension', 'descuentos', 'pagos', 'neto'])->mapWithKeys(fn (string $c) => [$c === 'auxilio' ? 'valorAuxilio' : $c => $d->{$c}]),
            'deudas' => $d->deudas->map(fn (array $x) => ['id' => $x['deuda']->id, 'concepto' => $x['deuda']->concepto, 'valor' => $x['deuda']->valor, 'abono' => $x['abono'], 'saldo' => $x['saldo'], 'fija' => $x['otrosAbonos']]),
            'movimientos' => $d->movimientos->map(fn (MovimientoNomina $m) => $m->only(['tipo', 'concepto', 'valor'])),
            'sinTarifa' => $d->sinTarifa->map(fn (TurnoTrabajado $t) => $t->servicio())->unique()->values(),
        ];
    }

    /** Turnos con horas dudosas: muy cortos, muy largos o que se cruzan con el anterior de la misma persona. */
    private function raros(Desprendible $d): array
    {
        $raros = [];
        $fin = null;
        foreach ($d->turnos as ['turno' => $t, 'valor' => $v]) {
            $inicio = Carbon::parse("{$t->fecha->toDateString()} {$t->hora_inicio}");
            $cruza = $fin !== null && $inicio->lt($fin);
            if ($cruza || $v->minutos < self::MINUTOS_NORMALES[0] || $v->minutos > self::MINUTOS_NORMALES[1]) {
                $raros[] = [
                    'id' => $t->id, 'persona' => $d->persona->name, 'fecha' => $t->fecha->toDateString(), 'minutos' => $v->minutos,
                    'inicio' => substr($t->hora_inicio, 0, 5), 'fin' => substr($t->hora_fin, 0, 5), 'cruza' => $cruza,
                ];
            }
            $suFin = $inicio->copy()->addMinutes($v->minutos);
            $fin = $fin === null || $suFin->gt($fin) ? $suFin : $fin;
        }

        return $raros;
    }

    /** Por qué no se pueden descargar todavía, o null si ya se puede. */
    private function bloqueo(Collection $desprendibles): ?string
    {
        $faltan = $desprendibles->filter(fn (Desprendible $d) => $d->falta() !== null);

        return match (true) {
            $desprendibles->isEmpty() => 'No hay turnos en esta quincena.',
            $faltan->count() === 1 => "{$faltan->first()->persona->name}: ".Str::lcfirst($faltan->first()->falta()).'.',
            $faltan->isNotEmpty() => "A {$faltan->count()} personas les falta la forma de pago o una tarifa de pago.",
            default => null,
        };
    }
}
