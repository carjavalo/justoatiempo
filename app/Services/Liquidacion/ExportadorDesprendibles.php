<?php

namespace App\Services\Liquidacion;

use App\Models\MovimientoNomina;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Support\Festivos;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Los desprendibles en Excel, con las columnas y los colores del que se usaba: una hoja por persona, con sus turnos y
 * fórmulas para que cada quien pueda revisar su cuenta, y al comienzo un resumen que los suma todos.
 */
class ExportadorDesprendibles
{
    private const AZUL = '50164A';

    private const SUAVE = 'DAF2D0';

    private const ROJO = 'D45E32';

    private const AMARILLO = 'FFFF00';

    private const PESOS = '"$"\ #,##0;[Red]\-"$"\ #,##0';

    private const ENCABEZADOS = [
        'FECHA', 'PLACA', 'DÍA', 'TURNO', 'VALOR TURNO', 'H. INICIAL', 'H. FINAL', 'TOTAL HORAS', 'H.E.D', 'H.E.N.', 'R.N.O',
        'H.E.F.D', 'H.E.F.N.', 'R.N.F', 'COSTO TOTAL AUXILIAR',
    ];

    private const ANCHOS = ['A' => 13, 'B' => 13, 'C' => 7, 'D' => 12, 'E' => 15, 'F' => 11, 'G' => 11, 'H' => 14, 'I' => 11, 'J' => 11, 'K' => 11, 'L' => 11, 'M' => 11, 'N' => 27, 'O' => 24];

    /** @param Collection<int, Desprendible> $desprendibles */
    public function escribir(string $ruta, Collection $desprendibles, bool $resumen = true): void
    {
        $libro = $this->libro($desprendibles, $resumen);
        (new Xlsx($libro))->save($ruta);
        $libro->disconnectWorksheets();
    }

    /** @param Collection<int, Desprendible> $desprendibles */
    public function libro(Collection $desprendibles, bool $resumen = true): Spreadsheet
    {
        if ($desprendibles->isEmpty()) {
            throw new InvalidArgumentException('No hay desprendibles.');
        }
        $libro = new Spreadsheet;
        $libro->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $primera = $libro->getActiveSheet();
        $titulos = $resumen ? ['resumen' => true] : [];
        $filas = [];
        foreach ($desprendibles->values() as $i => $d) {
            if ($d->falta()) {
                throw new InvalidArgumentException("{$d->persona->name}: {$d->falta()}.");
            }
            $hoja = $i === 0 && ! $resumen ? $primera : $libro->createSheet();
            $hoja->setTitle($titulo = $this->titulo($d->persona->name, $titulos));
            $filas[] = [$d, "'".str_replace("'", "''", $titulo)."'!", $this->hoja($hoja, $d)];
        }
        if ($resumen) {
            $this->resumen($primera, $filas);
        }
        $libro->setActiveSheetIndex(0);

        return $libro;
    }

    /**
     * @return array<string, string> la celda de cada valor del pie
     */
    private function hoja(Worksheet $hoja, Desprendible $d): array
    {
        foreach (self::ANCHOS as $columna => $ancho) {
            $hoja->getColumnDimension($columna)->setWidth($ancho);
        }
        $this->texto($hoja, 'A1', 'Cédula:');
        $this->texto($hoja, 'B1', $d->persona->cedula);
        $this->texto($hoja, 'A2', 'Nombre:');
        $this->texto($hoja, 'B2', $d->persona->name);
        $this->texto($hoja, 'H1', 'QUINCENA');
        $this->texto($hoja, 'I1', mb_strtoupper("Del {$d->quincena->nombre()}"));
        $hoja->mergeCells('B1:G1')->mergeCells('B2:G2')->mergeCells('I1:N1');
        $this->relleno($hoja, 'A1:G2', self::SUAVE);
        $hoja->getStyle('A1:N2')->getFont()->setBold(true);

        // El valor de cada hora: una fila por tarifa (casi siempre una sola)
        $tarifas = collect($d->turnos)->pluck('tarifa')->unique('id')->values();
        $filaDe = [];
        foreach ($tarifas as $i => $t) {
            $filaDe[$t->id] = $f = 2 + $i;
            $this->texto($hoja, "H{$f}", 'VALORES');
            $hoja->fromArray([$t->extra_diurna, $t->extra_nocturna, $t->recargo_nocturno, $t->extra_dominical_diurna, $t->extra_dominical_nocturna, $t->recargo_nocturno_dominical], null, "I{$f}", true);
            $hoja->getStyle("I{$f}:N{$f}")->getNumberFormat()->setFormatCode(self::PESOS);
            $hoja->getStyle("H{$f}:N{$f}")->getFont()->setBold(true);
        }

        $titulos = 2 + $tarifas->count();
        $hoja->fromArray(self::ENCABEZADOS, null, "A{$titulos}");
        $this->encabezado($hoja, "A{$titulos}:N{$titulos}", self::AZUL);
        $this->encabezado($hoja, "O{$titulos}", self::ROJO);

        $primera = $titulos + 1;
        $ultima = $titulos + count($d->turnos);
        $suyas = []; // las filas de cada tarifa
        foreach ($d->turnos as $i => $fila) {
            $suyas[$fila['tarifa']->id][] = $primera + $i;
            $this->turno($hoja, $primera + $i, $filaDe[$fila['tarifa']->id], $fila);
        }
        $hoja->getStyle("A{$primera}:A{$ultima}")->getNumberFormat()->setFormatCode('dd/mm/yyyy');
        $hoja->getStyle("F{$primera}:G{$ultima}")->getNumberFormat()->setFormatCode('h:mm AM/PM');
        $hoja->getStyle("H{$primera}:N{$ultima}")->getNumberFormat()->setFormatCode('[h]:mm');
        foreach (['E', 'O'] as $c) {
            $hoja->getStyle("{$c}{$primera}:{$c}{$ultima}")->getNumberFormat()->setFormatCode(self::PESOS);
        }

        $celdas = $this->pie($hoja, $d, $tarifas, $suyas, $primera, $ultima);
        $final = max((int) substr($celdas['neto'], 1), $hoja->getHighestDataRow());
        $hoja->getStyle("A{$titulos}:O{$ultima}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $hoja->getStyle("A{$titulos}:N{$ultima}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $this->pagina($hoja, "A1:O{$final}");

        return $celdas;
    }

    /** @param array{turno: TurnoTrabajado, tarifa: Tarifa, valor: TurnoLiquidado, primero: bool} $fila */
    private function turno(Worksheet $hoja, int $f, int $filaValores, array $fila): void
    {
        ['turno' => $turno, 'tarifa' => $tarifa] = $fila;
        $dominical = Festivos::esDominical($turno->fecha);
        $hoja->setCellValue("A{$f}", FechaExcel::PHPToExcel($turno->fecha->toDateString()));
        $this->texto($hoja, "B{$f}", $turno->vehiculo?->placa ?? 'BODEGA');
        // El segundo turno de un mismo día no cuenta otro día
        $hoja->setCellValue("C{$f}", $fila['primero'] ? 1 : 0);
        $this->texto($hoja, "D{$f}", $dominical ? 'DOMINGO' : 'DIURNO');
        $hoja->setCellValue("F{$f}", FormulasTurno::hora($turno->hora_inicio));
        $hoja->setCellValue("G{$f}", FormulasTurno::hora($turno->hora_fin));
        foreach (FormulasTurno::fila($f, $filaValores, $tarifa, FormulasTurno::DESPRENDIBLE) as $columna => $formula) {
            $hoja->setCellValue($columna.$f, $formula);
        }
        if ($dominical) {
            $this->relleno($hoja, "A{$f}:O{$f}", self::AMARILLO);
        }
    }

    /**
     * @param  Collection<int, Tarifa>  $tarifas
     * @param  array<int, list<int>>  $suyas
     * @return array<string, string>
     */
    private function pie(Worksheet $hoja, Desprendible $d, Collection $tarifas, array $suyas, int $primera, int $ultima): array
    {
        $f = $ultima + 1;
        // Lo de cada tarifa sobre sus filas; con una sola, sobre el total
        $sobre = fn (string $columna, callable $factor) => $tarifas->count() === 1
            ? "={$columna}{$f}*{$factor($tarifas[0])}"
            : '='.$tarifas->map(fn (Tarifa $t) => "({$this->suma($columna, $suyas[$t->id])})*{$factor($t)}")->implode('+');

        $hoja->setCellValue("C{$f}", "=SUM(C{$primera}:C{$ultima})");
        $hoja->getStyle("C{$f}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        [$descuentos, $pagos] = $this->detalle($hoja, $d, $f + 1);

        $renglones = [
            'dias' => ['Total días trabajados', "=SUM(O{$primera}:O{$ultima})"],
            'auxilio' => ['Aux. trans por los días', $sobre('C', fn (Tarifa $t) => FormulasTurno::numero($t->auxilio_mes).'/'.Desprendible::DIAS_MES)],
            'subtotal' => ['Subtotal', "=O{$f}+O".($f + 1)],
            'saludPension' => ['Descuento EPS y pensión', $sobre('O', fn (Tarifa $t) => FormulasTurno::numero($t->salud_pension).'%')],
            'descuentos' => ['Descuento', $descuentos],
            'pagos' => ['Otros pagos', $pagos],
            'neto' => ['Total a cancelar', '=O'.($f + 2).'-O'.($f + 3).'-O'.($f + 4).'+O'.($f + 5)],
        ];
        $celdas = [];
        $n = $f;
        foreach ($renglones as $clave => [$rotulo, $formula]) {
            $this->texto($hoja, "N{$n}", $rotulo);
            $hoja->setCellValue("O{$n}", $formula);
            $celdas[$clave] = "O{$n}";
            $n++;
        }
        $celdas['cuantosDias'] = "C{$f}";
        $n--;
        $hoja->getStyle("O{$f}:O{$n}")->getNumberFormat()->setFormatCode(self::PESOS);
        $hoja->getStyle("N{$f}:O{$n}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        $hoja->getStyle("N{$n}:O{$n}")->getFont()->setBold(true)->setSize(12);
        $this->relleno($hoja, "N{$n}:O{$n}", self::SUAVE);

        return $celdas;
    }

    /**
     * Las averías, préstamos, descuentos y pagos, a la izquierda del pie.
     *
     * @return array{int|string, int|string} las fórmulas del total de descuentos y del de otros pagos
     */
    private function detalle(Worksheet $hoja, Desprendible $d, int $f): array
    {
        $filas = $d->deudas->map(fn (array $x) => [$x['deuda']->concepto, $x['abono'] + $x['saldo'], $x['abono'], true])
            ->concat($d->movimientos->where('tipo', MovimientoNomina::DESCUENTO)->map(fn (MovimientoNomina $m) => [$m->concepto, null, $m->valor, false]));
        $pagos = $d->movimientos->where('tipo', MovimientoNomina::PAGO);
        if ($filas->isEmpty() && $pagos->isEmpty()) {
            return [0, 0];
        }

        $f++;
        $inicio = $f;
        $rotulos = function (int $f, string $titulo, array $columnas) use ($hoja) {
            foreach (['A' => $titulo, ...$columnas] as $c => $texto) {
                $this->texto($hoja, "{$c}{$f}", $texto);
            }
            $hoja->mergeCells("A{$f}:D{$f}")->mergeCells("F{$f}:G{$f}");
            $this->encabezado($hoja, "A{$f}:H{$f}", self::AZUL);
        };
        $valor = function (int $f, ?string $concepto, float $cuanto) use ($hoja) {
            $this->texto($hoja, "A{$f}", $concepto);
            $hoja->mergeCells("A{$f}:D{$f}")->mergeCells("F{$f}:G{$f}");
            $hoja->setCellValue("F{$f}", $cuanto);
        };
        $total = [0, 0];

        if ($filas->isNotEmpty()) {
            $rotulos($f, 'DESCUENTOS', ['E' => 'DEBÍA', 'F' => 'SE DESCUENTA', 'H' => 'SALDO']);
            $de = $f + 1;
            foreach ($filas as [$concepto, $debia, $cuanto, $esDeuda]) {
                $valor(++$f, $concepto, $cuanto);
                if ($esDeuda) {
                    $hoja->setCellValue("E{$f}", $debia);
                    $hoja->setCellValue("H{$f}", "=E{$f}-F{$f}");
                }
            }
            $total[0] = "=SUM(F{$de}:F{$f})";
            $f++;
        }
        if ($pagos->isNotEmpty()) {
            $rotulos($f, 'OTROS PAGOS', ['F' => 'SE SUMA']);
            $de = $f + 1;
            foreach ($pagos as $m) {
                $valor(++$f, $m->concepto, $m->valor);
            }
            $total[1] = "=SUM(F{$de}:F{$f})";
            $f++;
        }
        $f--;
        $hoja->getStyle("E{$inicio}:H{$f}")->getNumberFormat()->setFormatCode(self::PESOS);
        $hoja->getStyle("A{$inicio}:H{$f}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');

        return $total;
    }

    /** @param list<array{Desprendible, string, array<string, string>}> $filas */
    private function resumen(Worksheet $hoja, array $filas): void
    {
        $hoja->setTitle('Resumen');
        $this->texto($hoja, 'A1', mb_strtoupper("Desprendibles del {$filas[0][0]->quincena->nombre()}"));
        $hoja->getStyle('A1')->getFont()->setBold(true)->setSize(13);
        $hoja->fromArray(['CÉDULA', 'NOMBRE', 'DÍAS', 'TURNOS Y EXTRAS', 'AUX. TRANSPORTE', 'EPS Y PENSIÓN', 'DESCUENTOS', 'OTROS PAGOS', 'TOTAL A CANCELAR'], null, 'A3');
        $this->encabezado($hoja, 'A3:H3', self::AZUL);
        $this->encabezado($hoja, 'I3', self::ROJO);
        $columnas = ['C' => 'cuantosDias', 'D' => 'dias', 'E' => 'auxilio', 'F' => 'saludPension', 'G' => 'descuentos', 'H' => 'pagos', 'I' => 'neto'];
        $f = 3;
        foreach ($filas as [$d, $referencia, $celdas]) {
            $f++;
            $this->texto($hoja, "A{$f}", $d->persona->cedula);
            $this->texto($hoja, "B{$f}", $d->persona->name);
            foreach ($columnas as $columna => $clave) {
                $hoja->setCellValue($columna.$f, "={$referencia}{$celdas[$clave]}");
            }
        }
        $total = $f + 1;
        $this->texto($hoja, "B{$total}", 'TOTAL');
        foreach (array_keys($columnas) as $columna) {
            $hoja->setCellValue($columna.$total, "=SUM({$columna}4:{$columna}{$f})");
        }
        $hoja->getStyle("A{$total}:I{$total}")->getFont()->setBold(true);
        $this->relleno($hoja, "A{$total}:I{$total}", self::SUAVE);
        $hoja->getStyle("D4:I{$total}")->getNumberFormat()->setFormatCode(self::PESOS);
        $hoja->getStyle("A3:I{$total}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');
        foreach (['A' => 14, 'B' => 38, 'C' => 7, 'D' => 18, 'E' => 18, 'F' => 16, 'G' => 15, 'H' => 15, 'I' => 20] as $columna => $ancho) {
            $hoja->getColumnDimension($columna)->setWidth($ancho);
        }
        $hoja->freezePane('A4');
        $this->pagina($hoja, "A1:I{$total}");
        $hoja->getPageSetup()->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(3, 3);
    }

    private function pagina(Worksheet $hoja, string $area): void
    {
        $hoja->setShowGridlines(false);
        $hoja->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setFitToWidth(1)->setFitToHeight(1)->setPrintArea($area);
        $hoja->getPageMargins()->setLeft(0.4)->setRight(0.4)->setTop(0.5)->setBottom(0.5);
    }

    private function encabezado(Worksheet $hoja, string $rango, string $color): void
    {
        $this->relleno($hoja, $rango, $color);
        $hoja->getStyle($rango)->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $hoja->getStyle($rango)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
    }

    private function relleno(Worksheet $hoja, string $rango, string $color): void
    {
        $hoja->getStyle($rango)->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB($color);
    }

    /** @param list<int> $filas */
    private function suma(string $columna, array $filas): string
    {
        return implode('+', array_map(fn (int $f) => $columna.$f, $filas));
    }

    /**
     * Un título de hoja por persona: sin los signos que Excel no acepta, de máximo 31 letras y sin repetir.
     *
     * @param  array<string, true>  $usados
     */
    private function titulo(string $nombre, array &$usados): string
    {
        $base = trim(Str::squish(str_replace(['*', ':', '/', '\\', '?', '[', ']'], ' ', $nombre)), "' ") ?: 'Persona';
        $titulo = trim(mb_substr($base, 0, 31));
        for ($n = 2; isset($usados[mb_strtolower($titulo)]); $n++) {
            $titulo = trim(mb_substr($base, 0, 30 - strlen((string) $n)))." {$n}";
        }
        $usados[mb_strtolower($titulo)] = true;

        return $titulo;
    }

    /** Siempre como texto: un nombre que empiece por "=" no se vuelve fórmula. */
    private function texto(Worksheet $hoja, string $celda, ?string $valor): void
    {
        $hoja->setCellValueExplicit($celda, $valor, $valor === null ? DataType::TYPE_NULL : DataType::TYPE_STRING);
    }
}
