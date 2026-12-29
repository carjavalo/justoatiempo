<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Festivos de Colombia, calculados para cualquier año: los de fecha fija, los que la Ley 51 de 1983 (Emiliani) pasa
 * al lunes siguiente y los que dependen de la Pascua.
 */
final class Festivos
{
    private const FIJOS = ['01-01', '05-01', '07-20', '08-07', '12-08', '12-25'];

    /** Si no caen lunes, se celebran el lunes siguiente. */
    private const AL_LUNES = ['01-06', '03-19', '06-29', '08-15', '10-12', '11-01', '11-11'];

    /** Días desde el Domingo de Pascua: Jueves y Viernes Santo, Ascensión, Corpus Christi y Sagrado Corazón. */
    private const DE_PASCUA = [-3, -2, 43, 64, 71];

    /** @var array<int, array<string, true>> */
    private static array $anios = [];

    public static function es(Carbon $fecha): bool
    {
        return isset(self::delAnio($fecha->year)[$fecha->toDateString()]);
    }

    /** Si se liquida con tarifa dominical: domingo o festivo. */
    public static function esDominical(Carbon $fecha): bool
    {
        return $fecha->isSunday() || self::es($fecha);
    }

    /** @return array<string, true> las fechas (AAAA-MM-DD) como claves */
    public static function delAnio(int $anio): array
    {
        return self::$anios[$anio] ??= self::calcular($anio);
    }

    /** @return array<string, true> */
    private static function calcular(int $anio): array
    {
        $fechas = array_map(fn (string $dia) => "$anio-$dia", self::FIJOS);
        foreach (self::AL_LUNES as $dia) {
            $fecha = Carbon::parse("$anio-$dia");
            $fechas[] = ($fecha->isMonday() ? $fecha : $fecha->next(Carbon::MONDAY))->toDateString();
        }
        $pascua = self::pascua($anio);
        foreach (self::DE_PASCUA as $dias) {
            $fechas[] = $pascua->copy()->addDays($dias)->toDateString();
        }
        sort($fechas);

        return array_fill_keys($fechas, true);
    }

    /** Domingo de Pascua (algoritmo gregoriano anónimo): no depende de la extensión calendar de PHP. */
    private static function pascua(int $anio): Carbon
    {
        $a = $anio % 19;
        $b = intdiv($anio, 100);
        $c = $anio % 100;
        $h = (19 * $a + $b - intdiv($b, 4) - intdiv($b - intdiv($b + 8, 25) + 1, 3) + 15) % 30;
        $l = (32 + 2 * ($b % 4) + 2 * intdiv($c, 4) - $h - $c % 4) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $n = $h + $l - 7 * $m + 114;

        return Carbon::create($anio, intdiv($n, 31), $n % 31 + 1)->startOfDay();
    }
}
