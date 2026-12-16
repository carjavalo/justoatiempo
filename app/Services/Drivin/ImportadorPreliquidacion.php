<?php

namespace App\Services\Drivin;

use App\Enums\EstadoCarga;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\InformeDiario;
use App\Models\LineaServicio;
use App\Models\Orden;
use App\Models\Parametro;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\ConsolidadorInforme;
use App\Support\Alcance;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Orquesta el módulo 2: lee el archivo guardado, lo analiza con el mapeo elegido en la revisión,
 * guarda las órdenes válidas y consolida los informes diarios afectados (módulo 3).
 */
class ImportadorPreliquidacion
{
    public function __construct(
        private LectorPreliquidacion $lector,
        private AnalizadorPreliquidacion $analizador,
        private ConsolidadorInforme $consolidador,
    ) {}

    /**
     * Lectura + análisis de una carga en revisión (no escribe nada), con la operación de la carga y lo que ve quien la
     * revisa (sin persona, como quien ve todo: comandos y pruebas).
     */
    public function analizar(Carga $carga, ?User $quien = null): array
    {
        $lectura = $this->lector->leer(Storage::disk('local')->path($carga->archivo_path), $carga->hoja);

        // Primera vez: se detecta el mapeo, partiendo del último que confirmó el usuario
        $mapeo = $carga->mapeo_columnas ?? $this->mapeoSugerido($lectura['encabezados']);

        $analisis = $this->analizador->analizar($lectura, $mapeo, $carga->opciones ?? [], [
            'operacion' => $carga->operacionElegida(),
            'alcance' => $quien?->alcanceEn(LineaServicio::logistica()) ?? Alcance::todo(),
            'agregaVehiculos' => $this->agregaVehiculos($quien),
        ]);

        return ['lectura' => $lectura, 'mapeo' => $mapeo, 'analisis' => $analisis];
    }

    /**
     * Importa las órdenes válidas. RNF: hasta 1.000 líneas en menos de 5 s (inserción por lotes).
     *
     * @return array{ordenes: int, informes: list<int>}
     */
    public function importar(Carga $carga, ?User $quien = null): array
    {
        if ($carga->estado !== EstadoCarga::EnRevision) {
            throw new RuntimeException('Esta carga ya fue procesada.');
        }

        $quien ??= auth()->user();
        $inicio = hrtime(true);
        ['lectura' => $lectura, 'mapeo' => $mapeo, 'analisis' => $a] = $this->analizar($carga, $quien);

        if ($a['columnasFaltantes'] !== []) {
            throw new RuntimeException('Faltan columnas obligatorias en el mapeo.');
        }
        if ($a['ordenes'] === []) {
            throw new RuntimeException('El archivo no tiene órdenes válidas para importar.');
        }

        return DB::transaction(function () use ($carga, $lectura, $mapeo, $a, $inicio, $quien) {
            $ahora = now();

            // Los vehículos que aún no están en Flota se agregan con la descripción de Drivin (si quien importa puede: ver
            // agregaVehiculos); si no, la orden queda con su placa
            $nuevos = [];
            $porAgregar = $this->agregaVehiculos($quien) ? collect($a['ordenes'])->filter(fn ($o) => $o['placa'] && ! $o['vehiculo_id'])->unique('placa') : [];
            foreach ($porAgregar as $o) {
                $vehiculo = Vehiculo::withTrashed()->firstOrNew(['placa' => $o['placa']]);
                if ($vehiculo->trashed()) {
                    $vehiculo->restore();
                }
                $vehiculo->descripcion ??= $o['vehiculo_descripcion'];
                $vehiculo->save();
                $nuevos[$o['placa']] = $vehiculo->id;
            }

            $filas = array_map(fn (array $o) => [
                ...collect($o)->except(['fila', 'vehiculo_descripcion'])->all(),
                'vehiculo_id' => $o['vehiculo_id'] ?? ($nuevos[$o['placa']] ?? null),
                'carga_id' => $carga->id,
                'datos_crudos' => json_encode($o['datos_crudos'], JSON_UNESCAPED_UNICODE),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ], $a['ordenes']);

            foreach (array_chunk($filas, 500) as $lote) {
                Orden::insert($lote);
            }

            $informes = collect($a['ordenes'])
                ->unique(fn ($o) => $o['fecha_operacion'].'|'.$o['sede_id'].'|'.$o['sucursal_id'])
                ->map(fn ($o) => $this->consolidador->consolidar($o['fecha_operacion'], $o['sede_id'], $o['sucursal_id'])->id)
                ->values()
                ->all();

            $fechaPrincipal = collect($a['fechas'])->sortDesc()->keys()->first();
            $fuera = collect($a['fueraDeOperacion'])->where('incluida', false);
            $incluidas = collect($a['fueraDeOperacion'])->where('incluida', true);
            $persona = fn ($p) => trim($p['nombre'].($p['cedula'] ? " · C.C. {$p['cedula']}" : ''));
            $avisos = [
                ...$a['advertencias'],
                ...($fuera->isEmpty() ? [] : [[
                    'tipo' => 'fuera_operacion',
                    'titulo' => 'Personal que no hace parte de la operación',
                    // Lo ya importado se omite al subir otra exportación: no hace falta anular esta carga
                    'detalle' => 'Sus órdenes no se importaron. Si alguna sí era de esta operación, asigna a la persona, descarga de nuevo la exportación de Drivin y súbela: lo que ya se importó se omite. Si el informe de esa jornada ya se cerró, reábrelo antes.',
                    'items' => $fuera->map(fn ($p) => ['valor' => $persona($p), 'ordenes' => $p['ordenes']])->values()->all(),
                ]]),
                // Quién decidió incluir a alguien de fuera queda en la bitácora; aquí, a quién
                ...($incluidas->isEmpty() ? [] : [[
                    'tipo' => 'incluidas_fuera_operacion',
                    'titulo' => 'Personal de fuera de la operación que se incluyó',
                    'detalle' => 'En la revisión se marcó para incluirlo solo en esta carga: sus órdenes sí se importaron.',
                    'items' => $incluidas->map(fn ($p) => ['valor' => $persona($p), 'ordenes' => $p['ordenes']])->values()->all(),
                ]]),
            ];

            $carga->update([
                'estado' => $a['totalErrores'] > 0 ? EstadoCarga::ConErrores : EstadoCarga::Procesada,
                'hoja' => $lectura['hoja'],
                'fila_encabezados' => $lectura['filaEncabezados'],
                'mapeo_columnas' => $mapeo,
                'fecha_operacion' => $fechaPrincipal,
                'total_filas' => $a['filasLeidas'],
                // Las filas de otras operaciones no son válidas ni con error: no eran de esta carga
                'filas_validas' => $a['filasLeidas'] - $a['filasConError'] - $a['otraOperacion']['filas'],
                'filas_error' => $a['filasConError'],
                'ordenes_importadas' => count($a['ordenes']),
                'advertencias' => $a['totalAdvertencias'] + ($fuera->isEmpty() ? 0 : 1) + ($incluidas->isEmpty() ? 0 : 1),
                'errores' => $a['errores'],
                'resumen' => [
                    'totales' => $a['totales'],
                    'fechas' => $a['fechas'],
                    'otraOperacion' => $a['otraOperacion'],
                    'advertencias' => $avisos,
                    'informes' => $informes,
                ],
                'procesado_en' => now(),
                'duracion_ms' => (int) ((hrtime(true) - $inicio) / 1e6),
            ]);

            // El mapeo confirmado se recuerda para las próximas cargas
            Parametro::updateOrCreate(
                ['clave' => 'drivin_mapeo_columnas'],
                ['valor' => json_encode(['version' => MapeoColumnas::VERSION, 'encabezados' => $lectura['encabezados'], 'mapeo' => $mapeo], JSON_UNESCAPED_UNICODE), 'descripcion' => 'Último mapeo de columnas confirmado para la preliquidación de Drivin'],
            );

            Bitacora::registrar('importada', $carga, [
                'ordenes' => count($a['ordenes']),
                'filas_omitidas' => $a['filasConError'],
                'ordenes_fuera' => $a['ordenesFuera'],
                'filas_otra_operacion' => $a['otraOperacion']['filas'],
                'incluidas_fuera_operacion' => $incluidas->map(fn ($p) => ['nombre' => $p['nombre'], 'cedula' => $p['cedula'], 'motivo' => $p['motivo'], 'operacion' => $p['operacion'], 'ordenes' => $p['ordenes']])->values()->all(),
            ]);

            return ['ordenes' => count($a['ordenes']), 'informes' => $informes];
        });
    }

    /**
     * Si al importar se agregan a Flota los vehículos nuevos. Flota es de todas las empresas: lo hace quien ve toda la
     * operación (como siempre) o puede agregar vehículos; quien ve solo su operación deja la placa en la orden.
     */
    private function agregaVehiculos(?User $quien): bool
    {
        return $quien === null || $quien->alcanceEn(LineaServicio::logistica())->todo || $quien->puede('vehiculos.crear');
    }

    /** Retira las órdenes de la carga de los informes y los recalcula; solo si ninguno está cerrado. */
    public function anular(Carga $carga): void
    {
        $claves = $carga->ordenes()
            ->select('fecha_operacion', 'sede_id', 'sucursal_id')
            ->distinct()
            ->get();

        $cerrado = $claves->first(fn ($k) => InformeDiario::query()
            ->whereDate('fecha_operacion', $k->fecha_operacion)
            ->where('sede_id', $k->sede_id)
            // Sin sucursal el informe es de la sede completa (where = null nunca coincide)
            ->when($k->sucursal_id, fn ($q) => $q->where('sucursal_id', $k->sucursal_id), fn ($q) => $q->whereNull('sucursal_id'))
            ->where('estado', 'cerrado')
            ->exists());

        if ($cerrado) {
            throw new RuntimeException('No se puede anular: uno de los informes de esta carga ya está cerrado.');
        }

        DB::transaction(function () use ($carga, $claves) {
            // Sus órdenes se retiran sin borrarse: siguen a la vista en la carga y en la trazabilidad
            $codigos = $carga->ordenes()->pluck('codigo_orden')->unique()->values()->all();
            $carga->ordenes()->delete();

            foreach ($claves as $k) {
                $informe = $this->consolidador->consolidar($k->fecha_operacion, $k->sede_id, $k->sucursal_id);
                if ($informe->total_asignadas === 0) {
                    $informe->delete(); // la jornada quedó sin órdenes
                }
            }

            $carga->update(['estado' => EstadoCarga::Anulada, 'anulada_por' => auth()->id(), 'anulada_en' => now()]);
            Bitacora::registrar('anulada', $carga, ['ordenes' => $codigos]);
        });
    }

    /**
     * Detección automática, pero si los encabezados coinciden con los de la última carga confirmada
     * se reutiliza el mapeo que el usuario ajustó entonces.
     *
     * @param  array<int, string>  $encabezados
     * @return array<string, int|null>
     */
    private function mapeoSugerido(array $encabezados): array
    {
        $ultimo = json_decode((string) Parametro::where('clave', 'drivin_mapeo_columnas')->value('valor'), true);

        // Un mapeo de otra versión de los campos (p. ej. "Unidades" tomaba el volumen) se vuelve a detectar
        if (is_array($ultimo) && ($ultimo['version'] ?? 1) === MapeoColumnas::VERSION && ($ultimo['encabezados'] ?? null) === $encabezados) {
            return $ultimo['mapeo'] + array_fill_keys(array_keys(MapeoColumnas::CAMPOS), null);
        }

        return MapeoColumnas::detectar($encabezados);
    }
}
