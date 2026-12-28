<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;
use App\Support\Festivos;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * Liquida un turno con una tarifa a partir de su fecha y sus horas de inicio y fin, como el cuadro de operaciones:
 * el valor del turno, más las horas extra (lo que pasa del turno completo) y los recargos nocturnos.
 *
 * A diferencia de las fórmulas del Excel, un turno que pasa de medianoche conserva sus horas extra diurnas. El día
 * (ordinario o dominical) es el de inicio, para todo el turno.
 */
class CalculadoraTurno
{
    private const DIA = 1440;

    public function calcular(Tarifa $tarifa, Carbon $fecha, string $horaInicio, string $horaFin): TurnoLiquidado
    {
        $inicio = self::minutos($horaInicio);
        $fin = self::minutos($horaFin);
        if ($inicio === $fin) {
            throw new InvalidArgumentException('La hora de inicio y la de fin son iguales.');
        }
        if ($fin < $inicio) {
            $fin += self::DIA;
        }

        $finOrdinario = min($inicio + $tarifa->minutos_turno, $fin);
        $extraNocturna = $this->nocturnos($tarifa, $finOrdinario, $fin);
        $extraDiurna = $fin - $finOrdinario - $extraNocturna;
        // El recargo cuenta también las horas extra de la noche, si la tarifa los suma
        $recargo = $this->nocturnos($tarifa, $inicio, $tarifa->recargo_en_extra ? $fin : $finOrdinario);

        $dominical = Festivos::esDominical($fecha);
        [$turno, $diurna, $nocturna, $recargoHora] = $dominical
            ? [$tarifa->turno_dominical, $tarifa->extra_dominical_diurna, $tarifa->extra_dominical_nocturna, $tarifa->recargo_nocturno_dominical]
            : [$tarifa->turno, $tarifa->extra_diurna, $tarifa->extra_nocturna, $tarifa->recargo_nocturno];

        if ($tarifa->turno_proporcional) {
            $turno *= min(1, ($fin - $inicio) / $tarifa->minutos_turno);
        }

        return new TurnoLiquidado(
            dominical: $dominical,
            minutos: $fin - $inicio,
            extraDiurna: $extraDiurna,
            extraNocturna: $extraNocturna,
            recargoNocturno: $recargo,
            valorTurno: $turno,
            total: $turno + ($extraDiurna * $diurna + $extraNocturna * $nocturna + $recargo * $recargoHora) / 60,
        );
    }

    /** Minutos de un tramo que caen de noche. Un tramo puede pasar al día siguiente (más de 1440). */
    private function nocturnos(Tarifa $tarifa, int $desde, int $hasta): int
    {
        $anochece = self::minutos($tarifa->noche_desde);
        $amanece = self::minutos($tarifa->noche_hasta);
        $cruce = fn (int $a, int $b) => max(0, min($hasta, $b) - max($desde, $a));

        return ($tarifa->recargo_madrugada ? $cruce(0, $amanece) : 0)
            + $cruce($anochece, self::DIA + $amanece)
            + $cruce(self::DIA + $anochece, 2 * self::DIA);
    }

    /** "19:30" o "19:30:00" a minutos desde la medianoche. */
    private static function minutos(string $hora): int
    {
        if (! preg_match('/^([01]\d|2[0-3]):([0-5]\d)(:[0-5]\d)?$/', $hora, $m)) {
            throw new InvalidArgumentException("La hora «{$hora}» no es válida.");
        }

        return (int) $m[1] * 60 + (int) $m[2];
    }
}
