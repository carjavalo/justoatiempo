<?php

namespace App\Services\Liquidacion;

/** Un turno ya calculado: sus tiempos en minutos y sus valores en pesos, sin redondear. */
final readonly class TurnoLiquidado
{
    public function __construct(
        public bool $dominical,
        public int $minutos,
        public int $extraDiurna,
        public int $extraNocturna,
        public int $recargoNocturno,
        public float $valorTurno,
        public float $total,
    ) {}
}
