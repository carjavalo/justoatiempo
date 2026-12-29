<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\Liquidacion\CalculadoraTurno;
use App\Services\Liquidacion\ExportadorPrefactura;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/** La prefactura en Excel: conserva la plantilla aprobada y sus fórmulas dan lo mismo que el sistema. */
class ExportadorPrefacturaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Sucursal $sucursal;

    private User $persona;

    protected function setUp(): void
    {
        parent::setUp();
        $this->empresa = Empresa::create(['nombre' => 'Transportes del Valle']);
        $sede = Sede::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Almacén']);
        $this->sucursal = Sucursal::create(['sede_id' => $sede->id, 'nombre' => 'Cali Sur', 'ciudad' => 'Cali']);
        $this->persona = User::factory()->create(['name' => 'Ana Ríos', 'cedula' => '1001']);
    }

    private function tarifa(array $datos = []): Tarifa
    {
        return Tarifa::create([
            'tipo' => Tarifa::COBRO, 'nombre' => 'Cobro', 'empresa_id' => $this->empresa->id, 'desde' => '2026-01-01',
            'turno' => 135627, 'turno_dominical' => 237347, 'extra_diurna' => 26634, 'extra_nocturna' => 37287,
            'recargo_nocturno' => 6476.05, 'extra_dominical_diurna' => 42614, 'extra_dominical_nocturna' => 53268,
            'recargo_nocturno_dominical' => 11333.0883,
            'administracion' => 3, 'imprevistos' => 3, 'utilidad' => 11, 'iva_utilidad' => 19,
            ...$datos,
        ]);
    }

    private function turno(string $fecha, string $inicio, string $fin, array $datos = []): TurnoTrabajado
    {
        return TurnoTrabajado::create([
            'fecha' => $fecha, 'user_id' => $this->persona->id, 'empresa_id' => $this->empresa->id, 'sede_id' => $this->sucursal->sede_id,
            'sucursal_id' => $this->sucursal->id, 'analista' => 'Luz Mar', 'hora_inicio' => $inicio, 'hora_fin' => $fin, ...$datos,
        ])->refresh();
    }

    /** Escribe el archivo y lo vuelve a abrir, como quien lo descarga. */
    private function exportar(Collection $turnos, string $desde = '2026-10-19', string $hasta = '2026-11-22'): Spreadsheet
    {
        $ruta = tempnam(sys_get_temp_dir(), 'prefactura');
        app(ExportadorPrefactura::class)->escribir($ruta, $turnos, Carbon::parse($desde), Carbon::parse($hasta), 'Quien elabora');
        $libro = IOFactory::load($ruta);
        unlink($ruta);

        return $libro;
    }

    public function test_una_prefactura_larga_da_el_mismo_total_que_el_sistema(): void
    {
        $tarifa = $this->tarifa()->refresh();
        // Cinco semanas con domingos, turnos cortos, extras y noches: muchas más filas que las de la plantilla
        $cantidad = 295;
        TurnoTrabajado::insert(array_map(fn (int $i) => [
            'fecha' => Carbon::parse('2026-10-19')->addDays($i % 35)->toDateString(), 'user_id' => $this->persona->id, 'empresa_id' => $this->empresa->id,
            'hora_inicio' => sprintf('%02d:%02d', 5 + $i % 14, $i * 7 % 60), 'hora_fin' => sprintf('%02d:%02d', (11 + $i % 14 + $i % 9) % 24, $i * 11 % 60),
        ], range(0, $cantidad - 1)));
        $turnos = TurnoTrabajado::with(['persona', 'empresa', 'sede', 'sucursal', 'vehiculo'])->get();
        $servicios = $turnos->sum(fn (TurnoTrabajado $t) => app(CalculadoraTurno::class)->calcular($tarifa, $t->fecha, $t->hora_inicio, $t->hora_fin)->total);

        $hoja = $this->exportar($turnos)->getActiveSheet();

        $ultima = 6 + $cantidad;
        $this->assertEqualsWithDelta($servicios, $hoja->getCell('T'.($ultima + 1))->getCalculatedValue(), 0.5);
        $this->assertEqualsWithDelta($servicios * 1.1909, $hoja->getCell('T'.($ultima + 4))->getCalculatedValue(), 0.5);
        $this->assertSame('=T'.($ultima + 4), $hoja->getCell('D4')->getValue());
    }

    public function test_las_formulas_dan_lo_mismo_que_el_sistema_con_cualquier_regla(): void
    {
        $horas = [['08:00', '21:00'], ['06:05', '02:35'], ['20:00', '08:00'], ['05:00', '12:00'], ['07:00', '10:00'], ['00:30', '09:10'], ['18:00', '17:00'], ['14:00', '00:00'], ['23:50', '23:40']];
        $reglas = [[], ['minutos_turno' => 455], ['recargo_en_extra' => false], ['recargo_madrugada' => true, 'noche_desde' => '21:00'], ['recargo_madrugada' => true, 'recargo_en_extra' => false, 'minutos_turno' => 240]];

        foreach ($reglas as $regla) {
            $tarifa = $this->tarifa($regla)->refresh();
            $turnos = collect();
            foreach (['2026-10-19', '2026-10-25'] as $fecha) {
                foreach ($horas as [$inicio, $fin]) {
                    $turnos->push($this->turno($fecha, $inicio, $fin));
                }
            }
            $libro = $this->exportar($turnos);
            $this->assertSame(1, $libro->getSheetCount());
            $hoja = $libro->getActiveSheet();
            foreach ($turnos->sortBy(fn ($t) => [$t->fecha->toDateString(), $t->hora_inicio])->values() as $i => $turno) {
                $f = 7 + $i;
                $esperado = app(CalculadoraTurno::class)->calcular($tarifa, $turno->fecha, $turno->hora_inicio, $turno->hora_fin);
                $donde = json_encode($regla)." {$turno->fecha->toDateString()} {$turno->hora_inicio} a {$turno->hora_fin}";
                [$diurna, $nocturna, $recargo] = $esperado->dominical ? ['Q', 'R', 'S'] : ['N', 'O', 'P'];
                foreach (['M' => $esperado->minutos, $diurna => $esperado->extraDiurna, $nocturna => $esperado->extraNocturna, $recargo => $esperado->recargoNocturno] as $columna => $minutos) {
                    $this->assertEqualsWithDelta($minutos, $hoja->getCell($columna.$f)->getCalculatedValue() * 1440, 0.001, "$columna · $donde");
                }
                $this->assertEqualsWithDelta($esperado->total, $hoja->getCell("T{$f}")->getCalculatedValue(), 0.01, $donde);
            }
        }
    }

    public function test_llena_las_columnas_y_conserva_la_plantilla(): void
    {
        $this->tarifa();
        $vehiculo = Vehiculo::create(['placa' => 'ABC123']);
        $this->persona->update(['name' => '=1+1']);
        $libro = $this->exportar(collect([
            $this->turno('2026-10-19', '07:00', '17:00', ['vehiculo_id' => $vehiculo->id]),
            $this->turno('2026-10-25', '08:00', '12:00'),
            $this->turno('2026-10-26', '08:00', '12:00'),
        ]));
        $hoja = $libro->getActiveSheet();

        $this->assertSame('FECHA DE CORTE: DEL 19 DE OCTUBRE AL 22 DE NOVIEMBRE DE 2026', $hoja->getCell('C3')->getValue());
        $this->assertSame('Quien elabora', $hoja->getCell('P3')->getValue());
        $this->assertSame(['ALMACÉN SUR', 'ABC123', 'LUZ MAR', 'CALI', '=1+1', 'CC', 1001, 'DIURNO'], array_map(fn ($c) => $hoja->getCell($c.'7')->getValue(), range('B', 'I')));
        $this->assertFalse($hoja->getCell('F7')->isFormula());
        $this->assertSame(['BODEGA', 'DOMINGO'], [$hoja->getCell('C8')->getValue(), $hoja->getCell('I8')->getValue()]);
        $this->assertSame('7:00', $hoja->getCell('K7')->getFormattedValue());

        // El domingo va resaltado de lado a lado, sin perder lo demás del formato
        foreach (range('A', 'T') as $c) {
            $this->assertSame('FFFF00', $hoja->getStyle($c.'8')->getFill()->getStartColor()->getRGB());
            $this->assertSame($hoja->getStyle($c.'7')->getNumberFormat()->getFormatCode(), $hoja->getStyle($c.'8')->getNumberFormat()->getFormatCode());
        }

        // El logo, los comentarios, las celdas combinadas, los colores y el formato de cada fila
        $plantilla = IOFactory::load(resource_path('plantillas/prefactura.xlsx'))->getActiveSheet();
        $this->assertCount(1, $hoja->getDrawingCollection());
        $this->assertSame('A1', $hoja->getDrawingCollection()[0]->getCoordinates());
        $this->assertSame(array_keys($plantilla->getComments()), array_keys($hoja->getComments()));
        $this->assertEqualsCanonicalizing(['A1:B4', 'C1:N1', 'C2:N2', 'C3:N3', 'D4:F4', 'N12:O12', 'N13:O13'], array_values($hoja->getMergeCells()));
        // (quotePrefix es de Excel: marca como texto lo que empieza por "=")
        $formato = fn (Worksheet $h, string $celda) => [...$h->getStyle($celda)->exportArray(), 'quotePrefix' => false];
        foreach ([[1, 1], [5, 5], [6, 6], [7, 7], [7, 9], [8, 10], [9, 11], [10, 12], [11, 13]] as [$origen, $fila]) {
            $this->assertSame($plantilla->getRowDimension($origen)->getRowHeight(), $hoja->getRowDimension($fila)->getRowHeight(), "Alto de la fila $fila");
            foreach (range('A', 'T') as $c) {
                $this->assertSame($formato($plantilla, $c.$origen), $formato($hoja, $c.$fila), "$c$fila");
            }
        }
        foreach (range('A', 'T') as $c) {
            $this->assertSame($plantilla->getColumnDimension($c)->getWidth(), $hoja->getColumnDimension($c)->getWidth(), $c);
            // Sin ancho propio, Excel las deja más angostas y la fecha sale como ####
            $this->assertGreaterThan(11, $hoja->getColumnDimension($c)->getWidth(), $c);
        }
    }

    public function test_si_la_tarifa_cambia_dentro_del_corte_sale_una_hoja_por_tarifa(): void
    {
        $this->tarifa();
        $this->tarifa(['desde' => '2027-01-01', 'turno' => 150000]);
        $libro = $this->exportar(collect([$this->turno('2026-12-31', '07:00', '12:00'), $this->turno('2027-01-02', '07:00', '12:00')]), '2026-12-28', '2027-01-03');

        $this->assertSame(['Prefactura', 'Prefactura 2'], $libro->getSheetNames());
        $this->assertSame('FECHA DE CORTE: DEL 28 DE DICIEMBRE DE 2026 AL 3 DE ENERO DE 2027', $libro->getSheet(1)->getCell('C3')->getValue());
        foreach ([135627, 150000] as $i => $valor) {
            $hoja = $libro->getSheet($i);
            $this->assertEqualsWithDelta($valor, $hoja->getCell('T8')->getCalculatedValue(), 0.01);
            $this->assertCount(1, $hoja->getDrawingCollection());
            $this->assertCount(6, $hoja->getComments());
        }
    }

    public function test_no_exporta_sin_turnos_ni_sin_tarifa(): void
    {
        foreach ([collect(), collect([$this->turno('2026-10-19', '07:00', '12:00')])] as $turnos) {
            try {
                $this->exportar($turnos);
                $this->fail('Exportó');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
