<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Support\Festivos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * La prefactura en Excel sobre la plantilla aprobada (resources/plantillas/prefactura.xlsx): su logo, sus colores y sus
 * columnas, con una fila por turno. Los cálculos van como fórmulas, iguales en todas las filas, para que el cliente
 * los pueda revisar; dan lo mismo que CalculadoraTurno.
 *
 * Los valores de las horas van una sola vez por hoja, así que cada hoja es de una tarifa: si cambió dentro del corte
 * (o una sede tiene la suya), sale una hoja por tarifa.
 */
class ExportadorPrefactura
{
    /** Filas de la plantilla: la del turno (modelo de formato) y las del pie, que bajan al agregar turnos. */
    private const FILA_VALORES = 5;

    private const FILA_TURNO = 7;

    private const AMARILLO = 'FFFF00';

    private const PLANTILLA = 'plantillas/prefactura.xlsx';

    /** @param Collection<int, TurnoTrabajado> $turnos */
    public function escribir(string $ruta, Collection $turnos, Carbon $desde, Carbon $hasta, ?string $elaboro = null, ?string $reviso = null): void
    {
        $libro = $this->libro($turnos, $desde, $hasta, $elaboro, $reviso);
        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /** @param Collection<int, TurnoTrabajado> $turnos */
    public function libro(Collection $turnos, Carbon $desde, Carbon $hasta, ?string $elaboro = null, ?string $reviso = null): Spreadsheet
    {
        if ($turnos->isEmpty()) {
            throw new InvalidArgumentException('No hay turnos para la prefactura.');
        }

        $tarifas = [];
        $grupos = [];
        foreach ($turnos->sortBy(fn (TurnoTrabajado $t) => [$t->fecha->toDateString(), $t->hora_inicio, $t->id]) as $turno) {
            $tarifa = $turno->tarifa(Tarifa::COBRO)
                ?? throw new InvalidArgumentException("El turno del {$turno->fecha->format('d/m/Y')} no tiene tarifa de cobro.");
            $tarifas[$tarifa->id] = $tarifa;
            $grupos[$tarifa->id][] = $turno;
        }

        $libro = IOFactory::load(resource_path(self::PLANTILLA));
        $modelo = $libro->getActiveSheet();
        $hojas = [$modelo];
        for ($n = 2; $n <= count($grupos); $n++) {
            $copia = clone $modelo;
            $copia->setTitle("Prefactura {$n}");
            $hojas[] = $libro->addSheet($copia);
        }
        foreach (array_keys($grupos) as $i => $id) {
            $this->hoja($hojas[$i], $tarifas[$id], $grupos[$id], $desde, $hasta, $elaboro, $reviso);
        }
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    /** @param list<TurnoTrabajado> $turnos */
    private function hoja(Worksheet $hoja, Tarifa $tarifa, array $turnos, Carbon $desde, Carbon $hasta, ?string $elaboro, ?string $reviso): void
    {
        $ultima = self::FILA_TURNO + count($turnos) - 1;
        if (count($turnos) > 1) {
            // Las filas nuevas copian el formato de la del modelo y empujan el pie
            $hoja->insertNewRowBefore(self::FILA_TURNO + 1, count($turnos) - 1);
        }
        [$total, $pie] = [$ultima + 1, $ultima + 4];

        $hoja->setCellValue('C3', 'FECHA DE CORTE: '.$this->periodo($desde, $hasta));
        $hoja->setCellValue('D4', "=T{$pie}");
        $this->texto($hoja, 'P3', $elaboro);
        $this->texto($hoja, 'P4', $reviso);
        $hoja->fromArray([
            $tarifa->extra_diurna, $tarifa->extra_nocturna, $tarifa->recargo_nocturno,
            $tarifa->extra_dominical_diurna, $tarifa->extra_dominical_nocturna, $tarifa->recargo_nocturno_dominical,
        ], null, 'N'.self::FILA_VALORES);

        foreach ($turnos as $i => $turno) {
            $this->turno($hoja, self::FILA_TURNO + $i, $turno, $tarifa);
        }

        $hoja->setCellValue("T{$total}", '=SUM(T'.self::FILA_TURNO.":T{$ultima})");
        $hoja->setCellValue("N{$pie}", "=T{$total}");
        $hoja->setCellValue("P{$pie}", "=N{$pie}*{$this->numero($tarifa->administracion)}%");
        $hoja->setCellValue("Q{$pie}", "=N{$pie}*{$this->numero($tarifa->imprevistos)}%");
        $hoja->setCellValue("R{$pie}", "=N{$pie}*{$this->numero($tarifa->utilidad)}%");
        $hoja->setCellValue("S{$pie}", "=R{$pie}*{$this->numero($tarifa->iva_utilidad)}%");
        $hoja->setCellValue("T{$pie}", "=N{$pie}+P{$pie}+Q{$pie}+R{$pie}+S{$pie}");
    }

    private function turno(Worksheet $hoja, int $f, TurnoTrabajado $turno, Tarifa $tarifa): void
    {
        $persona = $turno->persona;
        $hoja->setCellValue("A{$f}", FechaExcel::PHPToExcel($turno->fecha->toDateString()));
        $this->texto($hoja, "B{$f}", $this->servicio($turno));
        $this->texto($hoja, "C{$f}", $turno->vehiculo?->placa ?? 'BODEGA');
        $this->texto($hoja, "D{$f}", $turno->analista ? mb_strtoupper($turno->analista) : null);
        $this->texto($hoja, "E{$f}", mb_strtoupper((string) ($turno->sucursal?->ciudad ?? $persona?->ciudad)));
        $this->texto($hoja, "F{$f}", mb_strtoupper((string) $persona?->name));
        $this->texto($hoja, "G{$f}", $persona?->cedula ? 'CC' : null);
        ctype_digit((string) $persona?->cedula)
            ? $hoja->setCellValueExplicit("H{$f}", $persona->cedula, DataType::TYPE_NUMERIC)
            : $this->texto($hoja, "H{$f}", $persona?->cedula);
        $dominical = Festivos::esDominical($turno->fecha);
        $this->texto($hoja, "I{$f}", $dominical ? 'DOMINGO' : 'DIURNO');
        if ($dominical) {
            // Los domingos y festivos van resaltados, como en el cuadro
            $hoja->getStyle("A{$f}:T{$f}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB(self::AMARILLO);
        }
        $hoja->setCellValue("K{$f}", $this->hora($turno->hora_inicio));
        $hoja->setCellValue("L{$f}", $this->hora($turno->hora_fin));

        foreach ($this->formulas($f, $tarifa) as $columna => $formula) {
            $hoja->setCellValue($columna.$f, $formula);
        }
    }

    /**
     * Las fórmulas de una fila, con las reglas de la tarifa. Las horas son fracciones de día: el turno termina en
     * L+(L<K), que pasa de 1 cuando acaba al día siguiente.
     *
     * @return array<string, string>
     */
    private function formulas(int $f, Tarifa $t): array
    {
        $v = self::FILA_VALORES;
        $fin = "(L{$f}+(L{$f}<K{$f}))";
        $extra = "(K{$f}+{$t->minutos_turno}/1440)";
        $anochece = $this->minutos($t->noche_desde);
        $amanece = $this->minutos($t->noche_hasta);
        // Lo que cae de noche entre dos horas: hasta el amanecer siguiente y, si sigue, desde el otro anochecer
        $noche = fn (string $a, string $b) => "MAX(0,MIN({$b},1+{$amanece}/1440)-MAX({$a},{$anochece}/1440))"
            ."+MAX(0,{$b}-MAX({$a},1+{$anochece}/1440))"
            .($t->recargo_madrugada ? "+MAX(0,MIN({$b},{$amanece}/1440)-{$a})" : '');
        $si = fn (string $dia, string $formula) => "=IF(I{$f}=\"{$dia}\",{$formula},0)";

        $nocturnas = $noche($extra, $fin);
        $recargo = $noche("K{$f}", $t->recargo_en_extra ? $fin : "MIN({$extra},{$fin})");

        return [
            'J' => "=IF(I{$f}=\"DIURNO\",{$this->numero($t->turno)},IF(I{$f}=\"DOMINGO\",{$this->numero($t->turno_dominical)},\"\"))",
            'M' => "=IF(L{$f}<K{$f},L{$f}+1-K{$f},L{$f}-K{$f})",
            'N' => $si('DIURNO', "MAX(0,{$fin}-{$extra}-O{$f})"),
            'O' => $si('DIURNO', $nocturnas),
            'P' => $si('DIURNO', $recargo),
            'Q' => $si('DOMINGO', "MAX(0,{$fin}-{$extra}-R{$f})"),
            'R' => $si('DOMINGO', $nocturnas),
            'S' => $si('DOMINGO', $recargo),
            'T' => "=J{$f}+(N{$f}*\$N\${$v}*24)+(O{$f}*\$O\${$v}*24)+(P{$f}*\$P\${$v}*24)+(Q{$f}*\$Q\${$v}*24)+(R{$f}*\$R\${$v}*24)+(S{$f}*\$S\${$v}*24)",
        ];
    }

    /** La sede y su sucursal como en el cuadro: "TUGO SUR" para la sucursal Cali Sur (de Cali) de TuGo. */
    private function servicio(TurnoTrabajado $turno): string
    {
        $sede = $turno->sede?->nombre ?? $turno->empresa?->nombre ?? '';
        $sucursal = $turno->sucursal;
        $zona = $sucursal ? Str::of($sucursal->nombre)->replace([$sede, (string) $sucursal->ciudad], '', false)->squish() : '';

        return mb_strtoupper(Str::squish("{$sede} {$zona}"));
    }

    /** Siempre como texto: un nombre que empiece por "=" no se vuelve fórmula. */
    private function texto(Worksheet $hoja, string $celda, ?string $valor): void
    {
        $hoja->setCellValueExplicit($celda, $valor, $valor === null ? DataType::TYPE_NULL : DataType::TYPE_STRING);
    }

    private function hora(string $hora): float
    {
        return $this->minutos($hora) / 1440;
    }

    private function minutos(string $hora): int
    {
        return (int) substr($hora, 0, 2) * 60 + (int) substr($hora, 3, 2);
    }

    /** Un número dentro de una fórmula: con punto decimal y sin ceros de más. */
    private function numero(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 4, '.', ''), '0'), '.');
    }

    private function periodo(Carbon $desde, Carbon $hasta): string
    {
        $formato = fn (Carbon $f, string $patron) => $f->copy()->locale('es')->isoFormat($patron);
        $inicio = $formato($desde, $desde->year === $hasta->year ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY');

        return mb_strtoupper("del {$inicio} al {$formato($hasta, 'D [de] MMMM [de] YYYY')}");
    }
}
