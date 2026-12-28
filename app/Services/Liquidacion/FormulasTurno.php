<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;

/** Las fórmulas de Excel de una fila de turno, iguales en la prefactura y en el desprendible: dan lo mismo que CalculadoraTurno. */
final class FormulasTurno
{
    /** Las columnas de la prefactura: tipo de día, valor, inicio, fin, horas, los seis tiempos y total. */
    public const PREFACTURA = ['I', 'J', 'K', 'L', 'M', 'N', 'O', 'P', 'Q', 'R', 'S', 'T'];

    public const DESPRENDIBLE = ['D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O'];

    /**
     * Las horas son fracciones de día: el turno termina en fin+(fin<inicio), que pasa de 1 cuando acaba al día siguiente.
     *
     * @param  int  $v  la fila con el valor de cada hora, en las columnas de los seis tiempos
     * @param  list<string>  $columnas
     * @return array<string, string> la fórmula de cada columna
     */
    public static function fila(int $f, int $v, Tarifa $t, array $columnas = self::PREFACTURA): array
    {
        [$dia, $valor, $ini, $ter, $horas, $exD, $exN, $rec, $domD, $domN, $domRec, $total] = $columnas;
        $fin = "({$ter}{$f}+({$ter}{$f}<{$ini}{$f}))";
        $extra = "({$ini}{$f}+{$t->minutos_turno}/1440)";
        $anochece = self::minutos($t->noche_desde);
        $amanece = self::minutos($t->noche_hasta);
        // Lo que cae de noche entre dos horas: hasta el amanecer siguiente y, si sigue, desde el otro anochecer
        $noche = fn (string $a, string $b) => "MAX(0,MIN({$b},1+{$amanece}/1440)-MAX({$a},{$anochece}/1440))"
            ."+MAX(0,{$b}-MAX({$a},1+{$anochece}/1440))"
            .($t->recargo_madrugada ? "+MAX(0,MIN({$b},{$amanece}/1440)-{$a})" : '');
        $si = fn (string $tipo, string $formula) => "=IF({$dia}{$f}=\"{$tipo}\",{$formula},0)";

        $nocturnas = $noche($extra, $fin);
        $recargo = $noche("{$ini}{$f}", $t->recargo_en_extra ? $fin : "MIN({$extra},{$fin})");
        $turno = "IF({$dia}{$f}=\"DIURNO\",".self::numero($t->turno).",IF({$dia}{$f}=\"DOMINGO\",".self::numero($t->turno_dominical).',""))';

        return [
            $valor => "={$turno}".($t->turno_proporcional ? "*MIN(1,{$horas}{$f}*1440/{$t->minutos_turno})" : ''),
            $horas => "=IF({$ter}{$f}<{$ini}{$f},{$ter}{$f}+1-{$ini}{$f},{$ter}{$f}-{$ini}{$f})",
            $exD => $si('DIURNO', "MAX(0,{$fin}-{$extra}-{$exN}{$f})"),
            $exN => $si('DIURNO', $nocturnas),
            $rec => $si('DIURNO', $recargo),
            $domD => $si('DOMINGO', "MAX(0,{$fin}-{$extra}-{$domN}{$f})"),
            $domN => $si('DOMINGO', $nocturnas),
            $domRec => $si('DOMINGO', $recargo),
            $total => "={$valor}{$f}".implode('', array_map(fn (string $c) => "+({$c}{$f}*\${$c}\${$v}*24)", [$exD, $exN, $rec, $domD, $domN, $domRec])),
        ];
    }

    public static function hora(string $hora): float
    {
        return self::minutos($hora) / 1440;
    }

    /** Un número dentro de una fórmula: con punto decimal y sin ceros de más. */
    public static function numero(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 4, '.', ''), '0'), '.');
    }

    private static function minutos(string $hora): int
    {
        return (int) substr($hora, 0, 2) * 60 + (int) substr($hora, 3, 2);
    }
}
