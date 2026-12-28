<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\Tarifa;
use App\Models\TurnoTrabajado;
use App\Models\User;
use App\Services\Liquidacion\CalculadoraTurno;
use App\Services\Liquidacion\ResumenPrefactura;
use App\Services\Liquidacion\TurnoLiquidado;
use App\Support\Festivos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/** Las tarifas, los festivos y el cálculo de un turno: con las reglas del cuadro de operaciones da lo mismo que su Excel. */
class LiquidacionTurnosTest extends TestCase
{
    use RefreshDatabase;

    /** Lunes ordinario. */
    private const LUNES = '2026-10-19';

    private const DOMINGO = '2026-10-25';

    private function tarifa(array $datos = []): Tarifa
    {
        return Tarifa::create([
            'tipo' => Tarifa::COBRO, 'nombre' => 'Cuadro de operaciones', 'desde' => '2026-01-01',
            'turno' => 135627, 'turno_dominical' => 237347, 'extra_diurna' => 26634, 'extra_nocturna' => 37287,
            'recargo_nocturno' => 6476.05, 'extra_dominical_diurna' => 42614, 'extra_dominical_nocturna' => 53268,
            'recargo_nocturno_dominical' => 11333.0883,
            'administracion' => 3, 'imprevistos' => 3, 'utilidad' => 11, 'iva_utilidad' => 19,
            ...$datos,
        ])->refresh();
    }

    private function calcular(Tarifa $tarifa, string $fecha, string $inicio, string $fin): TurnoLiquidado
    {
        return app(CalculadoraTurno::class)->calcular($tarifa, Carbon::parse($fecha), $inicio, $fin);
    }

    public function test_reproduce_una_prefactura_real_turno_por_turno(): void
    {
        $tarifa = $this->tarifa();
        $filas = array_map('str_getcsv', file(base_path('tests/Fixtures/prefactura-octubre-noviembre.csv'), FILE_IGNORE_NEW_LINES));
        array_shift($filas);
        $this->assertCount(296, $filas);

        $servicios = 0;
        $sinDuracion = [];
        foreach ($filas as [$fecha, $inicio, $fin, $esperado]) {
            // El Excel cobró completo un turno de 16:00 a 16:00: aquí no se calcula, se corrige la hora
            if ($inicio === $fin) {
                $sinDuracion[] = $fecha;
                $servicios += (float) $esperado;

                continue;
            }
            $total = $this->calcular($tarifa, $fecha, $inicio, $fin)->total;
            $this->assertEqualsWithDelta((float) $esperado, $total, 0.02, "$fecha de $inicio a $fin");
            $servicios += $total;
        }

        $this->assertSame(['2026-11-19'], $sinDuracion);

        $resumen = new ResumenPrefactura($servicios, $tarifa);
        $this->assertEqualsWithDelta(77705097.55, $resumen->servicios, 0.5);
        $this->assertEqualsWithDelta(2331152.93, $resumen->administracion, 0.5);
        $this->assertEqualsWithDelta(8547560.73, $resumen->utilidad, 0.5);
        $this->assertEqualsWithDelta(1624036.54, $resumen->ivaUtilidad, 0.5);
        $this->assertEqualsWithDelta(92539000.68, $resumen->total, 0.5);
    }

    public function test_reparte_las_horas_entre_extras_y_recargos(): void
    {
        $t = $this->calcular($this->tarifa(), self::LUNES, '08:00', '21:00');

        $this->assertFalse($t->dominical);
        $this->assertSame([780, 240, 120, 120], [$t->minutos, $t->extraDiurna, $t->extraNocturna, $t->recargoNocturno]);
        $this->assertEqualsWithDelta(135627 + 4 * 26634 + 2 * 37287 + 2 * 6476.05, $t->total, 0.01);
    }

    public function test_un_turno_corto_vale_el_turno_completo_y_no_tiene_extras(): void
    {
        $t = $this->calcular($this->tarifa(), self::LUNES, '07:00', '12:00');

        $this->assertSame([300, 0, 0, 0], [$t->minutos, $t->extraDiurna, $t->extraNocturna, $t->recargoNocturno]);
        $this->assertSame(135627.0, $t->total);
    }

    public function test_un_turno_que_pasa_de_medianoche_conserva_sus_extras_diurnas(): void
    {
        // El turno completo termina a las 13:05: extra diurna hasta las 19:00 y nocturna hasta las 2:35
        $t = $this->calcular($this->tarifa(), self::LUNES, '06:05', '02:35');

        $this->assertSame([1230, 355, 455, 455], [$t->minutos, $t->extraDiurna, $t->extraNocturna, $t->recargoNocturno]);

        // Toda la noche y hasta la mañana: lo que pasa de las 6:00 vuelve a ser diurno
        $t = $this->calcular($this->tarifa(), self::LUNES, '20:00', '08:00');
        $this->assertSame([720, 120, 180, 600], [$t->minutos, $t->extraDiurna, $t->extraNocturna, $t->recargoNocturno]);
    }

    public function test_las_reglas_salen_de_la_tarifa(): void
    {
        $t = $this->calcular($this->tarifa(['minutos_turno' => 455]), self::LUNES, '08:00', '17:00');
        $this->assertSame(85, $t->extraDiurna);

        $t = $this->calcular($this->tarifa(['recargo_en_extra' => false]), self::LUNES, '08:00', '21:00');
        $this->assertSame([120, 0], [$t->extraNocturna, $t->recargoNocturno]);

        $this->assertSame(0, $this->calcular($this->tarifa(), self::LUNES, '05:00', '12:00')->recargoNocturno);
        $this->assertSame(60, $this->calcular($this->tarifa(['recargo_madrugada' => true]), self::LUNES, '05:00', '12:00')->recargoNocturno);

        $t = $this->calcular($this->tarifa(['noche_desde' => '21:00']), self::LUNES, '08:00', '22:00');
        $this->assertSame([360, 60], [$t->extraDiurna, $t->extraNocturna]);
    }

    public function test_domingos_y_festivos_usan_la_tarifa_dominical(): void
    {
        foreach ([self::DOMINGO, '2026-12-06', '2026-12-08', '2026-11-02'] as $fecha) {
            $t = $this->calcular($this->tarifa(), $fecha, '08:00', '20:00');
            $this->assertTrue($t->dominical, $fecha);
            $this->assertEqualsWithDelta(237347 + 4 * 42614 + 53268 + 11333.0883, $t->total, 0.01);
        }
    }

    public function test_calcula_los_festivos_de_colombia(): void
    {
        $this->assertSame([
            '2026-01-01', '2026-01-12', '2026-03-23', '2026-04-02', '2026-04-03', '2026-05-01', '2026-05-18', '2026-06-08', '2026-06-15',
            '2026-06-29', '2026-07-20', '2026-08-07', '2026-08-17', '2026-10-12', '2026-11-02', '2026-11-16', '2026-12-08', '2026-12-25',
        ], array_keys(Festivos::delAnio(2026)));
        $this->assertSame([
            '2027-01-01', '2027-01-11', '2027-03-22', '2027-03-25', '2027-03-26', '2027-05-01', '2027-05-10', '2027-05-31', '2027-06-07',
            '2027-07-05', '2027-07-20', '2027-08-07', '2027-08-16', '2027-10-18', '2027-11-01', '2027-11-15', '2027-12-08', '2027-12-25',
        ], array_keys(Festivos::delAnio(2027)));
    }

    public function test_no_calcula_sin_horas_validas(): void
    {
        $tarifa = $this->tarifa();
        foreach ([['', '17:00'], ['07:00', ''], ['25:00', '17:00'], ['08:00', '08:00']] as [$inicio, $fin]) {
            try {
                $this->calcular($tarifa, self::LUNES, $inicio, $fin);
                $this->fail("Calculó de «{$inicio}» a «{$fin}»");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_rige_la_tarifa_del_lugar_mas_especifico_en_su_fecha(): void
    {
        $empresa = Empresa::create(['nombre' => 'Transportes del Valle']);
        $sede = Sede::create(['empresa_id' => $empresa->id, 'nombre' => 'Almacén']);
        $sucursal = Sucursal::create(['sede_id' => $sede->id, 'nombre' => 'Almacén Sur', 'ciudad' => 'Cali']);
        $turno = fn (string $fecha) => new TurnoTrabajado(['fecha' => $fecha, 'empresa_id' => $empresa->id, 'sede_id' => $sede->id, 'sucursal_id' => $sucursal->id]);

        $this->assertNull($turno('2026-10-19')->tarifa(Tarifa::COBRO));

        $general = $this->tarifa();
        $this->tarifa(['tipo' => Tarifa::PAGO]);
        $this->tarifa(['ciudad' => 'Medellín']);
        $this->assertTrue($general->is($turno('2026-10-19')->tarifa(Tarifa::COBRO)));

        $ciudad = $this->tarifa(['ciudad' => 'Cali']);
        $this->assertTrue($ciudad->is($turno('2026-10-19')->tarifa(Tarifa::COBRO)));

        $deEmpresa = $this->tarifa(['empresa_id' => $empresa->id]);
        $this->assertTrue($deEmpresa->is($turno('2026-10-19')->tarifa(Tarifa::COBRO)));

        // La nueva rige desde su fecha; lo anterior conserva la suya
        $nueva = $this->tarifa(['empresa_id' => $empresa->id, 'desde' => '2027-01-01']);
        $this->assertTrue($deEmpresa->is($turno('2026-12-31')->tarifa(Tarifa::COBRO)));
        $this->assertTrue($nueva->is($turno('2027-01-01')->tarifa(Tarifa::COBRO)));

        // La de la sede manda aunque la de la empresa sea más reciente
        $deSede = $this->tarifa(['empresa_id' => $empresa->id, 'sede_id' => $sede->id]);
        $this->assertTrue($deSede->is($turno('2027-01-01')->tarifa(Tarifa::COBRO)));

        $deSede->delete();
        $this->assertTrue($nueva->is($turno('2027-01-01')->tarifa(Tarifa::COBRO)));
        $this->assertTrue($general->is(Tarifa::para(Tarifa::COBRO, Carbon::parse('2027-01-01'), Empresa::create(['nombre' => 'Otra'])->id)));
    }

    public function test_un_turno_guardado_se_liquida_con_su_tarifa(): void
    {
        $empresa = Empresa::create(['nombre' => 'Transportes del Valle']);
        $this->tarifa(['empresa_id' => $empresa->id]);
        $turno = TurnoTrabajado::create([
            'fecha' => self::LUNES, 'user_id' => User::factory()->create()->id, 'empresa_id' => $empresa->id,
            'analista' => 'Analista', 'hora_inicio' => '07:00', 'hora_fin' => '17:00',
        ])->refresh();

        $liquidado = app(CalculadoraTurno::class)->calcular($turno->tarifa(Tarifa::COBRO), $turno->fecha, $turno->hora_inicio, $turno->hora_fin);

        $this->assertEqualsWithDelta(215529, $liquidado->total, 0.01);
    }
}
