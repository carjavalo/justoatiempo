<?php

namespace App\Http\Controllers;

use App\Models\Empresa;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Services\Liquidacion\ExportadorPrefactura;
use App\Services\Liquidacion\ResumenPrefactura;
use App\Services\Liquidacion\Tarifario;
use App\Services\Liquidacion\TurnoLiquidado;
use App\Support\SemanaCorte;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * La prefactura de un cliente: se eligen sus fechas de corte, se revisa lo que se va a cobrar y se descarga en Excel. Los
 * turnos y sus valores son los del cuadro de operaciones. Es de toda la empresa, así que solo la ve quien ve la
 * empresa completa: a quien ve una sede le saldría un cobro incompleto.
 */
class PrefacturaController extends Controller
{
    /** Un turno más corto o más largo se señala para revisar sus horas: suele ser una hora mal escrita. */
    private const MINUTOS_NORMALES = [60, 16 * 60];

    /** Más turnos en un solo archivo lo hacen muy lento. */
    private const MAXIMO = 2000;

    public function index(Request $request): Response
    {
        [$clientes, $cliente, $desde, $hasta] = $this->corte($request);
        if (! $cliente) {
            return Inertia::render('prefacturas/index', ['corte' => null]);
        }

        $turnos = $this->turnos($cliente, $desde, $hasta);
        $tarifario = new Tarifario(Tarifa::COBRO);
        $liquidados = $turnos->map(fn (TurnoTrabajado $t) => ['turno' => $t, 'valor' => $tarifario->liquidar($t)]);
        $cobrados = $liquidados->filter(fn (array $l) => $l['valor'] !== null);
        $valores = $cobrados->mapWithKeys(fn (array $l) => [$l['turno']->id => $l['valor']->total]);
        $hojas = collect($tarifario->agrupar($turnos))->filter(fn (array $g) => $g['tarifa'] !== null)->values()
            ->map(fn (array $g) => $this->hoja($g['tarifa'], $g['turnos'], $valores));
        $suma = fn (string $campo) => $hojas->sum($campo);

        return Inertia::render('prefacturas/index', [
            'corte' => [
                'clientes' => $clientes->map(fn (Empresa $e) => ['id' => $e->id, 'nombre' => $e->nombre])->values(),
                'filtros' => ['empresa' => (string) $cliente->id, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()],
                'primera' => ($primera = TurnoTrabajado::where('empresa_id', $cliente->id)->min('fecha')) ? Carbon::parse($primera)->toDateString() : null,
                'semanas' => SemanaCorte::vecinas($desde),
                'turnos' => $turnos->count(),
                'personas' => $turnos->unique('user_id')->count(),
                'totales' => collect(['servicios', 'administracion', 'imprevistos', 'utilidad', 'ivaUtilidad', 'total'])->mapWithKeys(fn (string $c) => [$c => $suma($c)]),
                'hojas' => $hojas,
                'porServicio' => $this->desglose($cobrados, fn (TurnoTrabajado $t) => $t->servicio())->sortByDesc('total')->values(),
                'porPersona' => $this->desglose($cobrados, fn (TurnoTrabajado $t) => (string) $t->persona?->name, fn (TurnoTrabajado $t) => $t->user_id)->sortBy('nombre', SORT_NATURAL | SORT_FLAG_CASE)->values(),
                'sinTarifa' => $this->sinTarifa($liquidados),
                'raros' => $cobrados->filter(fn (array $l) => $l['valor']->minutos < self::MINUTOS_NORMALES[0] || $l['valor']->minutos > self::MINUTOS_NORMALES[1])->values()->map(fn (array $l) => [
                    'id' => $l['turno']->id, 'persona' => $l['turno']->persona?->name, 'fecha' => $l['turno']->fecha->toDateString(), 'minutos' => $l['valor']->minutos,
                    'inicio' => substr($l['turno']->hora_inicio, 0, 5), 'fin' => substr($l['turno']->hora_fin, 0, 5),
                ]),
                'sinCedula' => $turnos->filter(fn (TurnoTrabajado $t) => ! $t->persona?->cedula)->unique('user_id')->map(fn (TurnoTrabajado $t) => $t->persona?->name)->values(),
                'bloqueo' => $this->bloqueo($turnos, $tarifario),
                'elaboro' => $request->user()->name,
            ],
        ]);
    }

    public function descargar(Request $request, ExportadorPrefactura $exportador): StreamedResponse|RedirectResponse
    {
        $reviso = trim((string) ($request->validate(['reviso' => ['nullable', 'string', 'max:80']])['reviso'] ?? '')) ?: null;
        [, $cliente, $desde, $hasta] = $this->corte($request);
        abort_unless($cliente !== null, 404);

        $turnos = $this->turnos($cliente, $desde, $hasta);
        if ($bloqueo = $this->bloqueo($turnos, new Tarifario(Tarifa::COBRO))) {
            return to_route('prefacturas.index', ['empresa' => $cliente->id, 'desde' => $desde->toDateString(), 'hasta' => $hasta->toDateString()])->with('error', $bloqueo);
        }
        // El nombre de la empresa puede traer signos que no van en un archivo
        $empresa = Str::squish((string) preg_replace('/[^\pL\pN .&-]+/u', ' ', $cliente->nombre));

        return response()->streamDownload(
            fn () => $exportador->escribir('php://output', $turnos, $desde, $hasta, $request->user()->name, $reviso),
            "Prefactura {$empresa} {$desde->toDateString()} a {$hasta->toDateString()}.xlsx",
            ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
        );
    }

    /**
     * El cliente y las fechas pedidos; sin pedirlos, el cliente del último turno y la semana de su último turno.
     *
     * @return array{Collection<int, Empresa>, Empresa|null, Carbon, Carbon}
     */
    private function corte(Request $request): array
    {
        $datos = $request->validate([
            'empresa' => ['nullable', 'integer'],
            'desde' => ['nullable', 'date_format:Y-m-d', 'required_with:hasta'],
            'hasta' => ['nullable', 'date_format:Y-m-d', 'required_with:desde', 'after_or_equal:desde'],
        ]);
        $clientes = $this->clientes($request->user());
        $cliente = isset($datos['empresa'])
            ? $clientes->firstWhere('id', (int) $datos['empresa']) ?? abort(404)
            : $clientes->sortByDesc('ultimo_turno')->first();
        [$desde, $hasta] = isset($datos['desde'])
            ? [Carbon::parse($datos['desde']), Carbon::parse($datos['hasta'])]
            : SemanaCorte::de(Carbon::parse($cliente->ultimo_turno ?? today()));

        return [$clientes, $cliente, $desde, $hasta];
    }

    /**
     * Las empresas con turnos que ve completas, también las que ya no están activas: lo trabajado se les cobra igual.
     *
     * @return Collection<int, Empresa>
     */
    private function clientes(User $user): Collection
    {
        $alcance = $user->alcanceEn();
        $ultimos = TurnoTrabajado::groupBy('empresa_id')->selectRaw('empresa_id, max(fecha) as ultimo')->pluck('ultimo', 'empresa_id');

        return Empresa::withTrashed()->whereKey($ultimos->keys())->orderBy('nombre')->get(['id', 'nombre'])
            ->filter(fn (Empresa $e) => $alcance->incluye($e->id, null, null))
            ->each(fn (Empresa $e) => $e->ultimo_turno = $ultimos[$e->id])
            ->values();
    }

    /** @return Collection<int, TurnoTrabajado> */
    private function turnos(Empresa $cliente, Carbon $desde, Carbon $hasta): Collection
    {
        return TurnoTrabajado::with(['persona', 'empresa', 'sede', 'sucursal', 'vehiculo'])
            ->where('empresa_id', $cliente->id)
            ->whereBetween('fecha', [$desde->toDateString(), $hasta->toDateString()])
            ->orderBy('fecha')->orderBy('hora_inicio')->orderBy('id')
            ->get();
    }

    /** Por qué no se puede descargar todavía, o null si ya se puede. */
    private function bloqueo(Collection $turnos, Tarifario $tarifario): ?string
    {
        return match (true) {
            $turnos->isEmpty() => 'No hay turnos en estas fechas.',
            $turnos->contains(fn (TurnoTrabajado $t) => $tarifario->de($t) === null) => 'Hay turnos sin tarifa de cobro: el total saldría incompleto.',
            $turnos->count() > self::MAXIMO => 'Son más de '.number_format(self::MAXIMO, 0, ',', '.').' turnos: elige unas fechas más cortas.',
            default => null,
        };
    }

    /**
     * Una hoja del archivo: los turnos de una tarifa, con su pie.
     *
     * @param  list<TurnoTrabajado>  $turnos
     * @param  Collection<int, float>  $valores  el valor de cada turno, por su id
     */
    private function hoja(Tarifa $tarifa, array $turnos, Collection $valores): array
    {
        return [
            'tarifa' => $tarifa->nombre,
            'tarifaDesde' => $tarifa->desde->toDateString(),
            'turnos' => count($turnos),
            'porcentajes' => ['administracion' => $tarifa->administracion, 'imprevistos' => $tarifa->imprevistos, 'utilidad' => $tarifa->utilidad, 'ivaUtilidad' => $tarifa->iva_utilidad],
            ...get_object_vars(new ResumenPrefactura(collect($turnos)->sum(fn (TurnoTrabajado $t) => $valores[$t->id]), $tarifa)),
        ];
    }

    /** Los turnos cobrados sumados por servicio o por persona. */
    private function desglose(Collection $cobrados, callable $nombre, ?callable $clave = null): Collection
    {
        return $cobrados->groupBy(fn (array $l) => ($clave ?? $nombre)($l['turno']))->map(function (Collection $filas, $id) use ($nombre) {
            $valores = $filas->pluck('valor');

            return [
                'id' => (string) $id,
                'nombre' => $nombre($filas->first()['turno']),
                'turnos' => $filas->count(),
                'dominicales' => $valores->where('dominical', true)->count(),
                'extras' => $valores->sum(fn (TurnoLiquidado $v) => $v->extraDiurna + $v->extraNocturna),
                'recargo' => $valores->sum('recargoNocturno'),
                'total' => $valores->sum('total'),
            ];
        });
    }

    /** @return array{turnos: int, servicios: list<string>} */
    private function sinTarifa(Collection $liquidados): array
    {
        $sin = $liquidados->filter(fn (array $l) => $l['valor'] === null);

        return ['turnos' => $sin->count(), 'servicios' => $sin->map(fn (array $l) => $l['turno']->servicio())->unique()->sort()->values()->all()];
    }
}
