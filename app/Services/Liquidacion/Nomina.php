<?php

namespace App\Services\Liquidacion;

use App\Models\DeudaPersonal;
use App\Models\FormaPago;
use App\Models\MovimientoNomina;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Support\Alcance;
use App\Support\Quincena;
use Illuminate\Support\Collection;

/** Los desprendibles de una quincena, de los turnos del cuadro de operaciones con las tarifas de pago. */
class Nomina
{
    public function __construct(private CalculadoraTurno $calculadora) {}

    /**
     * Uno por persona con turnos, por nombre. Un desprendible reúne todo lo que la persona trabajó, así que solo salen
     * las personas cuyos turnos se ven todos; de las demás se dice cuántas son.
     *
     * @return array{desprendibles: Collection<int, Desprendible>, ocultas: int}
     */
    public function de(Quincena $quincena, Alcance $alcance, ?int $personaId = null): array
    {
        [$desde, $hasta] = array_values($quincena->fechas());
        $porPersona = TurnoTrabajado::with(['persona', 'empresa', 'sede', 'sucursal', 'vehiculo'])
            ->whereBetween('fecha', [$desde, $hasta])
            ->when($personaId, fn ($q) => $q->where('user_id', $personaId))
            ->orderBy('fecha')->orderBy('hora_inicio')->orderBy('id')
            ->get()->groupBy('user_id');
        $visibles = $porPersona->filter(fn (Collection $turnos) => $turnos->every(fn (TurnoTrabajado $t) => $alcance->incluye($t->empresa_id, $t->sede_id, $t->sucursal_id)));

        $ids = $visibles->keys();
        $formas = FormaPago::whereIn('user_id', $ids)->whereDate('desde', '<=', $desde)->orderBy('desde')->get()->keyBy('user_id'); // queda la última
        $deudas = DeudaPersonal::with('abonos')->whereIn('user_id', $ids)->whereDate('desde', '<=', $desde)->orderBy('desde')->orderBy('id')->get()->groupBy('user_id');
        $movimientos = MovimientoNomina::whereIn('user_id', $ids)->whereDate('quincena', $desde)->whereNull('deuda_id')->orderBy('id')->get()->groupBy('user_id');
        $tarifario = new Tarifario(Tarifa::PAGO);

        return [
            'desprendibles' => $visibles->map(fn (Collection $turnos, int $id) => $this->desprendible(
                $turnos->first()->persona, $quincena, $formas->get($id), $turnos, $tarifario,
                $deudas->get($id, collect()), $movimientos->get($id, collect()),
            ))->sortBy(fn (Desprendible $d) => $d->persona->name, SORT_NATURAL | SORT_FLAG_CASE)->values(),
            'ocultas' => $porPersona->count() - $visibles->count(),
        ];
    }

    private function desprendible(User $persona, Quincena $quincena, ?FormaPago $forma, Collection $turnos, Tarifario $tarifario, Collection $deudas, Collection $movimientos): Desprendible
    {
        [$conTarifa, $sinTarifa] = $turnos->partition(fn (TurnoTrabajado $t) => $tarifario->de($t) !== null);
        $dia = null;
        $filas = [];
        // Sin forma de pago no se calcula: no se sabe cuánto vale su turno
        foreach ($forma ? $conTarifa : [] as $turno) {
            $tarifa = $forma->aplicar($tarifario->de($turno));
            $fecha = $turno->fecha->toDateString();
            $filas[] = [
                'turno' => $turno, 'tarifa' => $tarifa, 'primero' => $fecha !== $dia,
                'valor' => $this->calculadora->calcular($tarifa, $turno->fecha, $turno->hora_inicio, $turno->hora_fin),
            ];
            $dia = $fecha;
        }

        return new Desprendible($persona, $quincena, $forma, $filas, $sinTarifa->values(), $this->deudas($deudas, $quincena), $movimientos->values());
    }

    /** Las que se debían en la quincena, con lo abonado en ella y lo que queda. Las ya pagadas antes no salen. */
    private function deudas(Collection $deudas, Quincena $quincena): Collection
    {
        $inicio = $quincena->desde->toDateString();

        return $deudas->map(function (DeudaPersonal $d) use ($inicio) {
            $abono = $d->abonos->filter(fn (MovimientoNomina $m) => $m->quincena->toDateString() === $inicio)->sum('valor');
            $antes = $d->abonos->filter(fn (MovimientoNomina $m) => $m->quincena->toDateString() < $inicio)->sum('valor');

            return [
                'deuda' => $d, 'abono' => $abono, 'saldo' => round($d->valor - $antes - $abono, 2),
                'otrosAbonos' => $d->abonos->contains(fn (MovimientoNomina $m) => $m->quincena->toDateString() !== $inicio),
            ];
        })->filter(fn (array $d) => $d['saldo'] > 0 || $d['abono'] > 0)->values();
    }
}
