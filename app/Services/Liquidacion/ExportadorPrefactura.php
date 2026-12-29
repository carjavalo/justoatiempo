<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Support\Festivos;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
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

        $grupos = (new Tarifario(Tarifa::COBRO))->agrupar($turnos);
        foreach ($grupos as ['tarifa' => $tarifa, 'turnos' => $suyos]) {
            if (! $tarifa) {
                throw new InvalidArgumentException("El turno del {$suyos[0]->fecha->format('d/m/Y')} no tiene tarifa de cobro.");
            }
        }

        $libro = IOFactory::load(resource_path(self::PLANTILLA));
        $modelo = $libro->getActiveSheet();
        $hojas = [$modelo];
        for ($n = 2; $n <= count($grupos); $n++) {
            $copia = clone $modelo;
            $copia->setTitle("Prefactura {$n}");
            $hojas[] = $libro->addSheet($copia);
        }
        foreach ($grupos as $i => ['tarifa' => $tarifa, 'turnos' => $suyos]) {
            $this->hoja($hojas[$i], $tarifa, $suyos, $desde, $hasta, $elaboro, $reviso);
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
        $this->texto($hoja, "B{$f}", mb_strtoupper($turno->servicio()));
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
        $hoja->setCellValue("K{$f}", FormulasTurno::hora($turno->hora_inicio));
        $hoja->setCellValue("L{$f}", FormulasTurno::hora($turno->hora_fin));

        foreach (FormulasTurno::fila($f, self::FILA_VALORES, $tarifa) as $columna => $formula) {
            $hoja->setCellValue($columna.$f, $formula);
        }
    }

    /** Siempre como texto: un nombre que empiece por "=" no se vuelve fórmula. */
    private function texto(Worksheet $hoja, string $celda, ?string $valor): void
    {
        $hoja->setCellValueExplicit($celda, $valor, $valor === null ? DataType::TYPE_NULL : DataType::TYPE_STRING);
    }

    private function numero(float $valor): string
    {
        return FormulasTurno::numero($valor);
    }

    private function periodo(Carbon $desde, Carbon $hasta): string
    {
        $formato = fn (Carbon $f, string $patron) => $f->copy()->locale('es')->isoFormat($patron);
        $inicio = $formato($desde, $desde->year === $hasta->year ? 'D [de] MMMM' : 'D [de] MMMM [de] YYYY');

        return mb_strtoupper("del {$inicio} al {$formato($hasta, 'D [de] MMMM [de] YYYY')}");
    }
}
