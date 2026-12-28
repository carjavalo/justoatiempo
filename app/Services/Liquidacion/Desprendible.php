<?php

namespace App\Services\Liquidacion;

use App\Models\DeudaPersonal;
use App\Models\FormaPago;
use App\Models\MovimientoNomina;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Support\Quincena;
use Illuminate\Support\Collection;

/**
 * Lo que se le paga a una persona en una quincena, sin redondear: sus turnos, el auxilio de transporte por día
 * trabajado, el descuento de salud y pensión sobre lo que ganó en los turnos, y sus demás descuentos y pagos.
 */
final readonly class Desprendible
{
    /** Días del mes entre los que se reparte el auxilio. */
    public const DIAS_MES = 30;

    public int $dias;

    public float $devengado;

    public float $auxilio;

    public float $saludPension;

    public float $descuentos;

    public float $pagos;

    public float $neto;

    /**
     * @param  list<array{turno: TurnoTrabajado, tarifa: Tarifa, valor: TurnoLiquidado, primero: bool}>  $turnos  por fecha y hora; "primero" es el primero de su día, el que lleva el auxilio
     * @param  Collection<int, TurnoTrabajado>  $sinTarifa
     * @param  Collection<int, array{deuda: DeudaPersonal, abono: float, saldo: float, otrosAbonos: bool}>  $deudas  con su saldo después de esta quincena
     * @param  Collection<int, MovimientoNomina>  $movimientos  los que no son abonos
     */
    public function __construct(
        public User $persona,
        public Quincena $quincena,
        public ?FormaPago $forma,
        public array $turnos,
        public Collection $sinTarifa,
        public Collection $deudas,
        public Collection $movimientos,
    ) {
        $conAuxilio = collect($turnos)->where('primero', true);
        $this->dias = $conAuxilio->count();
        $this->devengado = collect($turnos)->sum(fn (array $t) => $t['valor']->total);
        $this->auxilio = $conAuxilio->sum(fn (array $t) => $t['tarifa']->auxilio_mes / self::DIAS_MES);
        $this->saludPension = collect($turnos)->sum(fn (array $t) => $t['valor']->total * $t['tarifa']->salud_pension / 100);
        $this->descuentos = $deudas->sum('abono') + $movimientos->where('tipo', MovimientoNomina::DESCUENTO)->sum('valor');
        $this->pagos = $movimientos->where('tipo', MovimientoNomina::PAGO)->sum('valor');
        $this->neto = $this->devengado + $this->auxilio + $this->pagos - $this->saludPension - $this->descuentos;
    }

    /** Por qué no se puede pagar todavía, o null si está completo. */
    public function falta(): ?string
    {
        return match (true) {
            $this->forma === null => 'Falta su forma de pago',
            $this->sinTarifa->isNotEmpty() => 'Tiene turnos sin tarifa de pago',
            default => null,
        };
    }
}
