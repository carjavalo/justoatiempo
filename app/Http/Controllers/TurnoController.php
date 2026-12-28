<?php

namespace App\Http\Controllers;

use App\Models\Bitacora;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Liquidacion\Tarifario;
use App\Services\Liquidacion\TurnoLiquidado;
use App\Support\Festivos;
use App\Support\Lugares;
use App\Support\OperacionLinea;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * El cuadro de operaciones: cada turno trabajado con su persona, su lugar, su vehículo y sus horas de inicio y fin; las
 * horas extra, los recargos y el valor los calcula el sistema con la tarifa de cobro. Cada quien ve los lugares de su
 * alcance, y los valores en pesos solo quien también ve las tarifas.
 */
class TurnoController extends Controller
{
    private const MENSAJES = [
        'fecha.required' => 'Elige la fecha.',
        'fecha.date_format' => 'Elige una fecha válida.',
        'fecha.before_or_equal' => 'La fecha no puede ser futura.',
        'fecha.after' => 'Revisa el año: la fecha es de hace más de dos años.',
        'lugar.required' => 'Elige dónde trabajó.',
        'lugar.in' => 'Elige un lugar de la lista.',
        'user_id.required' => 'Elige a la persona.',
        'user_id.in' => 'Elige una persona activa de la lista.',
        'vehiculo_id.in' => 'Elige un vehículo activo de la lista, o bodega.',
        'hora_inicio.required' => 'Escribe la hora de inicio.',
        'hora_inicio.date_format' => 'Escribe la hora de 00:00 a 23:59 (p. ej. 6:30).',
        'hora_fin.required' => 'Escribe la hora de fin.',
        'hora_fin.date_format' => 'Escribe la hora de 00:00 a 23:59 (p. ej. 17:03).',
        'hora_fin.different' => 'La hora de fin es igual a la de inicio.',
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $filtros = $request->validate([
            'desde' => ['nullable', 'date_format:Y-m-d', 'required_with:hasta'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'required_with:desde', 'after_or_equal:desde'],
            'lugar' => ['nullable', 'regex:/^\d+-\d+-\d+$/'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $visibles = fn () => $user->alcanceEn()->filtrarLugares(TurnoTrabajado::query(), 'turnos_trabajados');
        [$desde, $hasta] = isset($filtros['desde'])
            ? [Carbon::parse($filtros['desde']), Carbon::parse($filtros['hasta'])]
            // Sin elegir fechas, la semana del último turno: el corte en el que se está trabajando
            : $this->semana(Carbon::parse($visibles()->max('fecha') ?? today()));

        $consulta = $visibles()
            ->with(['persona:id,name,cedula,deleted_at', 'empresa:id,nombre,deleted_at', 'sede:id,nombre,deleted_at', 'sucursal:id,nombre,ciudad,deleted_at', 'vehiculo:id,placa,deleted_at'])
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->when($filtros['lugar'] ?? null, fn (Builder $q, string $clave) => $q->where(array_filter(Lugares::columnas($clave))))
            ->when($filtros['q'] ?? null, function (Builder $q, string $texto) {
                $like = '%'.addcslashes($texto, '%_\\').'%';
                $placa = Vehiculo::normalizarPlaca($texto);
                $q->where(fn (Builder $w) => $w->where('analista', 'like', $like)
                    ->orWhereHas('persona', fn (Builder $p) => $p->where(fn (Builder $o) => $o->where('name', 'like', $like)->orWhere('cedula', 'like', $like)))
                    ->when($placa, fn (Builder $o) => $o->orWhereHas('vehiculo', fn (Builder $v) => $v->where('placa', 'like', '%'.addcslashes($placa, '%_\\').'%'))));
            });

        $tarifario = new Tarifario(Tarifa::COBRO);
        $conValores = $user->puede('tarifas.ver');
        $puedeAnotar = $user->puedeAlguno('turnos.registrar', 'turnos.editar');
        $lugares = Lugares::para($user->alcanceEn());

        return Inertia::render('turnos/index', [
            'turnos' => (clone $consulta)->orderByDesc('fecha')->orderBy('hora_inicio')->orderBy('id')
                ->paginate(50)->withQueryString()
                ->through(fn (TurnoTrabajado $t) => $this->fila($t, $tarifario->liquidar($t), $conValores)),
            'resumen' => $this->resumen($consulta->get(), $tarifario, $conValores),
            'hay' => $visibles()->exists(),
            'filtros' => ['lugar' => $filtros['lugar'] ?? '', 'q' => $filtros['q'] ?? '', 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
            'primera' => ($primera = $visibles()->min('fecha')) ? Carbon::parse($primera)->toDateString() : null,
            'semanas' => $this->semanasVecinas($desde),
            'conValores' => $conValores,
            'lugares' => $lugares->map(fn (array $l) => ['clave' => $l['clave'], 'nombre' => $l['nombre'], 'detalle' => $l['detalle'], 'hoja' => $l['hoja']]),
            // Lo del formulario, solo para quien registra o edita
            'personas' => $puedeAnotar ? $this->personas($user)->orderBy('name')->get(['id', 'name', 'cedula', 'cargo'])
                ->map(fn (User $u) => ['id' => $u->id, 'nombre' => $u->name, 'detalle' => OperacionLinea::detalle($u->cargo, $u->cedula)]) : [],
            'vehiculos' => $puedeAnotar ? Vehiculo::where('activo', true)->orderBy('placa')->get(['id', 'placa', 'tipo']) : [],
            'analistas' => $puedeAnotar ? $visibles()->whereNotNull('analista')->select('analista')->groupBy('analista')->orderByRaw('max(id) desc')->limit(6)->pluck('analista') : [],
        ]);
    }

    /** Cómo queda un turno mientras se escribe: el mismo cálculo con el que se liquida. */
    public function calcular(Request $request): JsonResponse
    {
        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d'],
            'lugar' => ['required', 'regex:/^\d+-\d+-\d+$/'],
            'hora_inicio' => ['required', 'date_format:H:i'],
            'hora_fin' => ['required', 'date_format:H:i', 'different:hora_inicio'],
        ]);
        $turno = new TurnoTrabajado([...Lugares::columnas($datos['lugar']), ...collect($datos)->except('lugar')->all()]);
        $this->autorizar($request->user(), $turno);

        return response()->json($this->calculo($turno, (new Tarifario(Tarifa::COBRO))->liquidar($turno), $request->user()->puede('tarifas.ver')));
    }

    public function store(Request $request): RedirectResponse
    {
        $datos = $this->validar($request);
        $turno = $this->guardarSinCruce(new TurnoTrabajado([...$datos, 'registrado_por' => $request->user()->id]));

        return back()->with('success', "Turno de {$turno->persona->name} guardado: {$turno->fecha->format('d/m/Y')}, de {$this->hora($turno->hora_inicio)} a {$this->hora($turno->hora_fin)}.");
    }

    public function update(Request $request, TurnoTrabajado $turno): RedirectResponse
    {
        $this->autorizar($request->user(), $turno);
        $datos = $this->validar($request, $turno);
        $antes = $this->paraBitacora($turno);
        DB::transaction(function () use ($turno, $datos, $antes) {
            $this->guardarSinCruce($turno->fill($datos));
            $despues = $this->paraBitacora($turno->fresh());
            $cambios = collect($despues)->filter(fn ($v, string $k) => $v !== $antes[$k])->map(fn ($v, string $k) => ['antes' => $antes[$k], 'despues' => $v]);
            if ($cambios->isNotEmpty()) {
                Bitacora::registrar('editada', $turno, ['turno' => "{$antes['persona']}, {$antes['fecha']}", ...$cambios->all()]);
            }
        });

        return back()->with('success', 'Cambios guardados en el turno.');
    }

    public function destroy(Request $request, TurnoTrabajado $turno): RedirectResponse
    {
        $this->autorizar($request->user(), $turno);

        return $this->eliminarRegistro($turno, "el turno de {$turno->persona?->name} del {$turno->fecha->format('d/m/Y')}", null, $this->paraBitacora($turno));
    }

    private function autorizar(User $user, TurnoTrabajado $turno): void
    {
        abort_unless($user->alcanceEn()->incluye($turno->empresa_id, $turno->sede_id, $turno->sucursal_id), 403, 'Este turno es de un lugar que no ves.');
    }

    /** Las personas activas que alcanza a ver. */
    private function personas(User $user): Builder
    {
        return User::where('users.activo', true)->alcanceDe($user);
    }

    /** @return array<string, mixed> */
    private function validar(Request $request, ?TurnoTrabajado $turno = null): array
    {
        $request->merge([
            'analista' => trim((string) $request->input('analista')) ?: null,
            'vehiculo_id' => $request->input('vehiculo_id') ?: null,
        ]);
        // Lo que ya tenía el turno se conserva aunque hoy no se ofrezca (una persona retirada, un vehículo inactivo)
        $o = fn (Closure $vale, mixed $actual) => function (string $campo, mixed $valor, Closure $falla) use ($vale, $actual) {
            if ((string) $valor !== (string) $actual && ! $vale($valor)) {
                $falla(self::MENSAJES["{$campo}.in"]);
            }
        };
        $lugares = Lugares::para($request->user()->alcanceEn())->where('hoja', true)->pluck('clave');
        $suLugar = $turno ? OperacionLinea::clave($turno->empresa_id, $turno->sede_id, $turno->sucursal_id) : null;

        $datos = $request->validate([
            'fecha' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after:'.today()->subYears(2)->toDateString()],
            'lugar' => ['required', 'string', $o(fn ($v) => $lugares->contains($v), $suLugar)],
            'user_id' => ['required', 'integer', $o(fn ($v) => $this->personas($request->user())->whereKey($v)->exists(), $turno?->user_id)],
            'vehiculo_id' => ['nullable', 'integer', $o(fn ($v) => Vehiculo::where('activo', true)->whereKey($v)->exists(), $turno?->vehiculo_id)],
            'analista' => ['nullable', 'string', 'max:120'],
            'hora_inicio' => ['required', 'date_format:H:i'],
            'hora_fin' => ['required', 'date_format:H:i', 'different:hora_inicio'],
        ], self::MENSAJES);

        return [...collect($datos)->except('lugar')->all(), ...Lugares::columnas($datos['lugar'])];
    }

    /** Guarda el turno si no se cruza con otro de la misma persona: se cobraría dos veces el mismo tiempo. */
    private function guardarSinCruce(TurnoTrabajado $turno): TurnoTrabajado
    {
        return DB::transaction(function () use ($turno) {
            // Dos envíos a la vez de la misma persona esperan uno al otro
            User::withTrashed()->whereKey($turno->user_id)->lockForUpdate()->first();
            [$inicio, $fin] = $this->tramo($turno);
            $cruce = TurnoTrabajado::where('user_id', $turno->user_id)
                ->when($turno->exists, fn (Builder $q) => $q->whereKeyNot($turno->id))
                ->whereBetween('fecha', [$turno->fecha->copy()->subDay()->toDateString(), $turno->fecha->copy()->addDay()->toDateString()])
                ->get()
                ->first(function (TurnoTrabajado $otro) use ($inicio, $fin) {
                    [$a, $b] = $this->tramo($otro);

                    return $a->lt($fin) && $b->gt($inicio);
                });
            if ($cruce) {
                throw ValidationException::withMessages(['hora_inicio' => "Se cruza con otro turno de esta persona: el {$cruce->fecha->format('d/m/Y')} de {$this->hora($cruce->hora_inicio)} a {$this->hora($cruce->hora_fin)}, en {$cruce->servicio()}."]);
            }
            $turno->save();

            return $turno;
        });
    }

    /** @return array{Carbon, Carbon} */
    private function tramo(TurnoTrabajado $turno): array
    {
        $inicio = $turno->fecha->copy()->setTimeFromTimeString($turno->hora_inicio);
        $fin = $turno->fecha->copy()->setTimeFromTimeString($turno->hora_fin);

        return [$inicio, $fin->lte($inicio) ? $fin->addDay() : $fin];
    }

    private function fila(TurnoTrabajado $t, ?TurnoLiquidado $l, bool $conValores): array
    {
        return [
            'id' => $t->id,
            'fecha' => $t->fecha->toDateString(),
            'userId' => $t->user_id,
            'persona' => $t->persona?->name,
            'cedula' => $t->persona?->cedula,
            'lugar' => OperacionLinea::clave($t->empresa_id, $t->sede_id, $t->sucursal_id),
            'servicio' => $t->servicio(),
            'ciudad' => $t->sucursal?->ciudad,
            'vehiculoId' => $t->vehiculo_id,
            'placa' => $t->vehiculo?->placa,
            'analista' => $t->analista,
            'inicio' => substr($t->hora_inicio, 0, 5),
            'fin' => substr($t->hora_fin, 0, 5),
            ...$this->calculo($t, $l, $conValores),
        ];
    }

    /** Lo calculado de un turno, en minutos y pesos; sin tarifa, solo el tiempo total. */
    private function calculo(TurnoTrabajado $t, ?TurnoLiquidado $l, bool $conValores): array
    {
        [$inicio, $fin] = $this->tramo($t);

        return [
            'minutos' => (int) $inicio->diffInMinutes($fin),
            'dominical' => Festivos::esDominical($t->fecha),
            'festivo' => Festivos::es($t->fecha),
            'otroDia' => ! $fin->isSameDay($inicio),
            'sinTarifa' => $l === null,
            'extraDiurna' => $l?->extraDiurna,
            'extraNocturna' => $l?->extraNocturna,
            'recargoNocturno' => $l?->recargoNocturno,
            'valorTurno' => $conValores ? $l?->valorTurno : null,
            'total' => $conValores ? $l?->total : null,
        ];
    }

    /** @param Collection<int, TurnoTrabajado> $turnos */
    private function resumen(Collection $turnos, Tarifario $tarifario, bool $conValores): array
    {
        $liquidados = $turnos->map(fn (TurnoTrabajado $t) => $tarifario->liquidar($t));
        $con = $liquidados->filter();

        return [
            'turnos' => $turnos->count(),
            'personas' => $turnos->unique('user_id')->count(),
            'sinTarifa' => $liquidados->count() - $con->count(),
            'extras' => $con->sum(fn (TurnoLiquidado $l) => $l->extraDiurna + $l->extraNocturna),
            'recargo' => $con->sum('recargoNocturno'),
            'total' => $conValores ? $con->sum('total') : null,
        ];
    }

    /** @return array{Carbon, Carbon} de lunes a domingo, sin pasar de hoy */
    private function semana(Carbon $dia): array
    {
        return [$dia->copy()->startOfWeek(Carbon::MONDAY), $dia->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay()->min(today())];
    }

    /** @return array{anterior: array{string, string}, siguiente: array{string, string}|null} */
    private function semanasVecinas(Carbon $desde): array
    {
        $de = fn (Carbon $dia) => array_map(fn (Carbon $c) => $c->toDateString(), $this->semana($dia));
        $siguiente = $desde->copy()->startOfWeek(Carbon::MONDAY)->addWeek();

        return ['anterior' => $de($desde->copy()->startOfWeek(Carbon::MONDAY)->subWeek()), 'siguiente' => $siguiente->isFuture() ? null : $de($siguiente)];
    }

    /** @return array<string, string|null> */
    private function paraBitacora(TurnoTrabajado $t): array
    {
        return [
            'fecha' => $t->fecha->toDateString(),
            'persona' => $t->persona?->name,
            'servicio' => $t->servicio(),
            'vehiculo' => $t->vehiculo?->placa ?? 'Bodega',
            'analista' => $t->analista,
            'horas' => "{$this->hora($t->hora_inicio)} a {$this->hora($t->hora_fin)}",
        ];
    }

    private function hora(string $hora): string
    {
        return ltrim(substr($hora, 0, 2), '0') === '' ? '0'.substr($hora, 2, 3) : ltrim(substr($hora, 0, 5), '0');
    }
}
