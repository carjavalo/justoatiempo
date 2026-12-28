<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use Illuminate\Database\Eloquent\Collection;

/**
 * Las tarifas de un tipo, leídas una sola vez, para liquidar muchos turnos. Elige con la misma regla de Tarifa::para.
 */
class Tarifario
{
    /** @var Collection<int, Tarifa> */
    private Collection $tarifas;

    /** @var array<string, Tarifa|null> */
    private array $elegidas = [];

    public function __construct(string $tipo, private CalculadoraTurno $calculadora = new CalculadoraTurno)
    {
        $this->tarifas = Tarifa::where('tipo', $tipo)->get();
    }

    public function de(TurnoTrabajado $turno): ?Tarifa
    {
        $ciudad = $turno->sucursal?->ciudad;
        $clave = "{$turno->fecha->toDateString()}|{$turno->empresa_id}|{$turno->sede_id}|{$turno->sucursal_id}|{$ciudad}";
        if (! array_key_exists($clave, $this->elegidas)) {
            $this->elegidas[$clave] = Tarifa::elegir($this->tarifas, $turno->fecha, $turno->empresa_id, $turno->sede_id, $turno->sucursal_id, $ciudad);
        }

        return $this->elegidas[$clave];
    }

    /** Null si su lugar y su fecha no tienen tarifa. */
    public function liquidar(TurnoTrabajado $turno): ?TurnoLiquidado
    {
        $tarifa = $this->de($turno);

        return $tarifa ? $this->calculadora->calcular($tarifa, $turno->fecha, $turno->hora_inicio, $turno->hora_fin) : null;
    }
}
