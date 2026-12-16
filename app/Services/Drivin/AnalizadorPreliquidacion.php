<?php

namespace App\Services\Drivin;

use App\Enums\EstadoInforme;
use App\Enums\EstadoOrden;
use App\Models\Asignacion;
use App\Models\Carga;
use App\Models\InformeDiario;
use App\Models\LineaServicio;
use App\Models\MotivoRechazo;
use App\Models\Orden;
use App\Models\Sede;
use App\Models\Sucursal;
use App\Models\User;
use App\Models\Vehiculo;
use App\Services\ConsolidadorInforme;
use App\Support\Alcance;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Shared\Date as FechaExcel;

/**
 * Convierte las filas de la preliquidación en órdenes listas para importar, sin escribir nada.
 *
 * Reglas:
 * - Drivin exporta una fila por producto: las filas con el mismo código y fecha forman una orden (RF-04).
 * - Orden con todos sus productos entregados = aprobada; ninguno = rechazada (RF-07: genera devolución);
 *   mezcla = aprobada con faltante (entrega parcial, p. ej. llegó el sofá pero no la mesa).
 * - Avería solo si el motivo reporta daño físico (RF-08).
 * - Sede y sucursal salen del esquema ("CALI SUR") o del nombre del plan (alias Drivin de la sucursal), de la
 *   columna "Cliente corporativo" (la sede: TuGo, Sodimac…) o de la sede por defecto elegida en la revisión. Solo
 *   cuentan las sedes de empresas que reciben la línea logística (las demás no tienen informe de esta línea). La
 *   operación de la carga nunca decide de qué sede es una fila: la misma fila es de la misma sede en cualquier carga.
 * - La carga es de la operación elegida al subirla (empresa, sede y sucursal; sin empresa, todas): las filas de otras
 *   operaciones no se importan y solo se cuentan, sin mostrar nada de ellas. En la carga de una sucursal, las filas de
 *   su sede sin la sucursal identificada quedan en esa sucursal, con un aviso.
 * - El auxiliar es la persona con la cédula de "Entregado por" (su cuenta de Drivin) o, si no la trae, la que
 *   coincide con el nombre del asistente del conductor entre el personal de la operación de la fila.
 * - Solo entra el personal de la operación: una orden cuya persona no tiene asignación de la línea logística en esa
 *   empresa (y en esa sede, si la asignación dice una) queda por fuera, salvo que en la revisión se marque para incluirla.
 */
class AnalizadorPreliquidacion
{
    private const MAX_ERRORES_DETALLE = 300;

    private const ESTADOS = [
        'aprobada' => ['aprobada', 'aprobado', 'entregada', 'entregado', 'exitosa', 'exitoso', 'entrega exitosa', 'completada', 'completado', 'finalizada', 'realizada', 'ok'],
        'rechazada' => ['rechazada', 'rechazado', 'no entregada', 'no entregado', 'fallida', 'fallido', 'devuelta', 'devuelto', 'devolucion', 'cancelada', 'no exitosa', 'reprogramada'],
        'pendiente' => ['pendiente', 'en ruta', 'sin gestionar', 'por entregar', 'asignada', 'planificada', 'en curso'],
        'parcial' => ['parcial', 'entrega parcial', 'parcialmente entregada', 'entregada parcial'],
    ];

    private const PATRON_AVERIA = '/aver|danad|dano|roto|rota|rayad|rayon|golpe|quebrad|partid/';

    private const PATRON_FALTANTE = '/faltant|incomplet|parcial/';

    private const ESQUEMA_DE_VARIAS_SEDES = 'El esquema coincide con sucursales de varias sedes: falta el cliente corporativo en Drivin.';

    private const SUCURSAL_DE_OTRA_SEDE = 'El esquema o el plan dicen una sucursal de otra sede que el cliente corporativo: revisa la fila en Drivin.';

    /** @var array<string, string> alias normalizado => estado */
    private array $estados = [];

    /** @var Collection<int, array{id: int, sede_id: int, alias: string}> */
    private Collection $sucursalesPorAlias;

    /** @var Collection<int, array{id: int, sede_id: int, nombre: string, alias: string}> */
    private Collection $sucursalesConSede;

    /** @var Collection<int, Sede> */
    private Collection $sedes;

    /** @var array<int, int> sede => su empresa */
    private array $empresaDe = [];

    /** @var array<string, int> */
    private array $vehiculos = [];

    /** @var Collection<int, array{id: int, tokens: list<string>, nombre: string}> el personal activo, por nombre */
    private Collection $personas;

    /**
     * @var array<string, int> cédula => persona (activa o no, y también retirada: sus entregas pasadas siguen siendo
     *                         suyas). Si un retirado y alguien vigente comparten la cédula (lo recontrataron), es la del vigente.
     */
    private array $porCedula = [];

    /** @var array<int, true> las personas retiradas (con borrado suave) */
    private array $retiradas = [];

    /** @var array<int, list<string>> las palabras del nombre de cada persona, para compararlo con el del archivo */
    private array $palabras = [];

    /** @var array<string, Collection<int, array{id: int, tokens: list<string>, nombre: string}>> sede|fecha => el personal de esa operación ese día */
    private array $deLaOperacion = [];

    /** @var array<string, int> */
    private array $motivos = [];

    /** @var Collection<int, Collection<int, Asignacion>> las asignaciones de cada persona */
    private Collection $asignaciones;

    private int $logistica;

    /** Lo que ve quien revisa: de otras operaciones no se dice dónde está asignada una persona ni qué carga trajo una orden. */
    private Alcance $alcance;

    public function __construct()
    {
        foreach (self::ESTADOS as $estado => $alias) {
            foreach ($alias as $a) {
                $this->estados[$a] = $estado;
            }
        }
    }

    /**
     * @param  array{encabezados: array<int, string>, filas: list<array{fila: int, valores: array<int, mixed>}>}  $lectura
     * @param  array<string, int|null>  $mapeo
     * @param  array{sede_id?: int|null, sucursal_id?: int|null, incluir?: list<string>}  $opciones  lo ajustado en la revisión
     * @param  array{operacion?: array{empresa_id: int|null, sede_id: int|null, sucursal_id: int|null}, alcance?: Alcance, agregaVehiculos?: bool}  $contexto  la operación de la carga, lo que ve quien revisa y si al importar se agregan los vehículos nuevos a Flota
     */
    public function analizar(array $lectura, array $mapeo, array $opciones = [], array $contexto = []): array
    {
        $faltantes = array_values(array_filter(MapeoColumnas::obligatorios(), fn ($c) => ($mapeo[$c] ?? null) === null));
        $operacion = ($contexto['operacion'] ?? []) + ['empresa_id' => null, 'sede_id' => null, 'sucursal_id' => null];
        $this->alcance = $contexto['alcance'] ?? Alcance::todo();

        $base = [
            'columnasFaltantes' => $faltantes,
            'filasLeidas' => count($lectura['filas']),
            'ordenes' => [],
            'errores' => [],
            'totalErrores' => 0,
            'filasConError' => 0,
            'advertencias' => [],
            'totalAdvertencias' => 0,
            'fechas' => [],
            'grupos' => [],
            'fueraDeOperacion' => [],
            'ordenesFuera' => 0,
            'otraOperacion' => ['filas' => 0, 'ordenes' => 0],
            'totales' => ['ordenes' => 0, 'asignadas' => 0, 'realizadas' => 0, 'devoluciones' => 0, 'faltantes' => 0, 'averias' => 0, 'efectividad' => 0.0],
        ];

        if ($faltantes !== []) {
            return $base;
        }

        $this->cargarMaestros();

        $errores = [];
        $filasConError = [];
        $avisos = [
            'vehiculos' => [], 'auxiliares' => [], 'motivos' => [], 'conductores' => [], 'otraSucursal' => [], 'entregadoPor' => [], 'asignacionPosterior' => [],
            'sinAuxiliar' => 0, 'sinPlaca' => 0, 'sedePorDefecto' => 0, 'agregaVehiculos' => $contexto['agregaVehiculos'] ?? true,
            // En la carga de una sucursal: las filas y órdenes de su sede que quedaron en ella sin decir su sucursal
            'sucursalDeLaCarga' => ['filas' => 0, 'ordenes' => 0, 'nombre' => $operacion['sucursal_id'] ? $this->sedes->flatMap->sucursales->firstWhere('id', $operacion['sucursal_id'])?->nombre : null],
        ];
        $ordenes = [];
        // Las filas de otras operaciones solo se cuentan (filas y órdenes): no se valida ni se muestra nada de ellas
        $otraOperacion = ['filas' => 0, 'ordenes' => []];

        $valor = function (array $valores, string $campo) use ($mapeo) {
            $i = $mapeo[$campo] ?? null;
            if ($i === null) {
                return null;
            }
            $v = $valores[$i] ?? null;

            return is_string($v) ? trim($v) : $v;
        };

        $error = function (int $fila, string $campo, string $mensaje, $v = null) use (&$errores, &$filasConError) {
            $filasConError[$fila] = true;
            $errores[] = ['fila' => $fila, 'campo' => MapeoColumnas::CAMPOS[$campo][0] ?? $campo, 'mensaje' => $mensaje, 'valor' => $v === null ? null : (string) $v];
        };

        foreach ($lectura['filas'] as ['fila' => $fila, 'valores' => $valores]) {
            $codigo = (string) ($valor($valores, 'codigo_orden') ?? '');

            // Primero, de qué operación es la fila: si es de otra, solo se cuenta
            $ruta = $valor($valores, 'ruta');
            [$sedeId, $sucursalId, $porDefecto, $problema] = $this->resolverSedeSucursal($valor($valores, 'esquema'), $ruta, $valor($valores, 'cliente'), $valor($valores, 'ciudad'), $opciones, $operacion);
            // En la carga de una sucursal, una fila de su sede que no dice su sucursal es de esa sucursal: si se contara como
            // de otra operación nadie podría importarla (el mismo archivo no se carga otra vez para toda la sede). Se avisa
            $enLaSucursalDeLaCarga = $sedeId !== null && $sucursalId === null && $operacion['sucursal_id'] !== null && $sedeId === $operacion['sede_id'];
            if ($enLaSucursalDeLaCarga) {
                $sucursalId = $operacion['sucursal_id'];
            }
            if ($sedeId && ! $this->enLaOperacion($sedeId, $sucursalId, $operacion)) {
                $otraOperacion['filas']++;
                $otraOperacion['ordenes'][$valor($valores, 'fecha').'|'.$codigo] = true;

                continue;
            }
            if (! $sedeId) {
                $delEsquema = $problema === self::ESQUEMA_DE_VARIAS_SEDES;
                $error($fila, $delEsquema ? 'esquema' : 'cliente', $problema ?? 'No se pudo identificar la sede ni la sucursal. Elige una sede por defecto en la revisión.', $delEsquema ? $valor($valores, 'esquema') : ($ruta ?? $valor($valores, 'cliente')));

                continue;
            }

            $fecha = $this->fecha($valor($valores, 'fecha'));
            $estadoTexto = MapeoColumnas::normalizar((string) $valor($valores, 'estado'));
            $estado = $this->estados[$estadoTexto] ?? null;

            if (! $fecha) {
                $error($fila, 'fecha', 'Fecha vacía o con un formato no reconocido.', $valor($valores, 'fecha'));

                continue;
            }
            if ($codigo === '') {
                $error($fila, 'codigo_orden', 'La fila no tiene código de orden (NP).');

                continue;
            }
            if (! $estado) {
                $error($fila, 'estado', $estadoTexto === '' ? 'La fila no tiene estado.' : 'Estado no reconocido: debe ser aprobada, rechazada, pendiente o parcial.', $valor($valores, 'estado'));

                continue;
            }

            $clave = $fecha.'|'.$codigo;
            $producto = $valor($valores, 'producto');
            $unidades = is_numeric($valor($valores, 'unidades')) ? (int) $valor($valores, 'unidades') : null;
            $entregadas = is_numeric($valor($valores, 'unidades_entregadas')) ? (int) $valor($valores, 'unidades_entregadas') : null;
            $motivo = $valor($valores, 'motivo');

            if (! isset($ordenes[$clave])) {
                $placaCruda = $valor($valores, 'placa');
                $auxiliarCrudo = $valor($valores, 'auxiliar');

                $ordenes[$clave] = [
                    'fila' => $fila,
                    'fecha_operacion' => $fecha,
                    'sede_id' => $sedeId,
                    'sucursal_id' => $sucursalId,
                    'sede_por_defecto' => $porDefecto,
                    // Con la sede por defecto ya hay su propio aviso
                    'sucursal_de_la_carga' => $enLaSucursalDeLaCarga && ! $porDefecto,
                    'ruta' => $ruta ? mb_substr((string) $ruta, 0, 150) : null,
                    'placa' => Vehiculo::normalizarPlaca($placaCruda ? (string) $placaCruda : null),
                    'auxiliar_nombre' => $auxiliarCrudo ? mb_substr(trim((string) $auxiliarCrudo), 0, 150) : null,
                    'auxiliar_cedula' => MapeoColumnas::cedula($valor($valores, 'cedula_auxiliar')),
                    'vehiculo_descripcion' => ($d = $valor($valores, 'descripcion_vehiculo')) ? mb_substr((string) $d, 0, 255) : null,
                    'tiene_imagenes' => match (MapeoColumnas::normalizar((string) $valor($valores, 'tiene_imagenes'))) {
                        'si', 'yes', 'true', '1' => true,
                        'no', 'false', '0' => false,
                        default => null,
                    },
                    'codigo_orden' => mb_substr($codigo, 0, 60),
                    'codigo_direccion' => ($cd = $valor($valores, 'codigo_direccion')) ? mb_substr((string) $cd, 0, 60) : null,
                    'destinatario' => ($d = $valor($valores, 'destinatario')) ? mb_substr((string) $d, 0, 150) : null,
                    'direccion' => ($d = $valor($valores, 'direccion')) ? mb_substr((string) $d, 0, 255) : null,
                    'ciudad' => ($c = $valor($valores, 'ciudad')) ? mb_substr((string) $c, 0, 80) : null,
                    'hora_entrega' => $this->fechaHora($valor($valores, 'hora_entrega'), $fecha),
                    'comentario_pod' => ($c = $valor($valores, 'comentario_pod')) ? (string) $c : null,
                    'conductor' => $valor($valores, 'conductor'),
                    'estados' => [],
                    'motivos' => [],
                    'productos' => [],
                    'unidades' => null,
                ];
            }

            $o = &$ordenes[$clave];
            $o['estados'][] = $estado;
            if ($motivo) {
                $o['motivos'][] = (string) $motivo;
            }
            if ($producto) {
                $o['productos'][] = ['producto' => (string) $producto, 'estado' => $estado, 'unidades' => $unidades, 'entregadas' => $entregadas];
            }
            if ($unidades !== null) {
                $o['unidades'] = ($o['unidades'] ?? 0) + $unidades;
            }
            unset($o);
        }

        // Órdenes ya importadas en otra carga y jornadas con informe cerrado
        $existentes = $this->ordenesExistentes($ordenes);
        $cerrados = $this->informesCerrados($ordenes);

        $incluir = array_flip(array_map('strval', $opciones['incluir'] ?? []));
        $fuera = [];
        $finales = [];
        foreach ($ordenes as $clave => $o) {
            if (isset($existentes[$clave])) {
                // La carga que la trajo se nombra solo si quien revisa la puede abrir
                [$cargaId, $visible] = $existentes[$clave];
                $error($o['fila'], 'codigo_orden', "La orden {$o['codigo_orden']} del {$o['fecha_operacion']} ya fue importada".($visible ? " (carga #{$cargaId})." : ' en otra carga.'), $o['codigo_orden']);

                continue;
            }
            if (isset($cerrados[$o['fecha_operacion'].'|'.$o['sede_id'].'|'.($o['sucursal_id'] ?? '')])) {
                $error($o['fila'], 'fecha', 'El informe de esa jornada ya está cerrado y no admite nuevas órdenes.', $o['fecha_operacion']);

                continue;
            }

            $persona = $this->identificar($o);
            $o['auxiliar_id'] = $persona['id'];
            if ($persona['motivo'] !== null) {
                // Una fila por persona y sede: incluirla en una operación no la incluye en las demás del archivo. La
                // clave sola (sin la sede) es la de las revisiones de antes y vale para todas
                $deQuien = $o['auxiliar_cedula'] ?? MapeoColumnas::normalizar($o['auxiliar_nombre']);
                $quien = $deQuien.'|'.$o['sede_id'];
                $incluida = isset($incluir[$quien]) || isset($incluir[$deQuien]);
                $fuera[$quien] ??= [
                    'clave' => $quien,
                    'nombre' => $o['auxiliar_nombre'] ?? 'Sin nombre',
                    'cedula' => $o['auxiliar_cedula'],
                    'usuarioId' => $persona['persona'],
                    'motivo' => $persona['motivo'],
                    'asignadoA' => $persona['persona'] ? $this->asignadaA($persona['persona'], $o['fecha_operacion']) : [],
                    'incluida' => $incluida,
                    'ordenes' => 0,
                    'entregas' => 0,
                    'operacion' => $this->operacion($o['sede_id']),
                ];
                $fuera[$quien]['ordenes']++;
                $fuera[$quien]['entregas'] += max(1, count($o['productos']));
                if (! $incluida) {
                    continue;
                }
            } elseif ($persona['id'] !== null) {
                $nombre = $o['auxiliar_nombre'] ?? 'C.C. '.$o['auxiliar_cedula'];
                if (! $this->cubreSucursal($persona['id'], $o)) {
                    $avisos['otraSucursal'][$nombre] = ($avisos['otraSucursal'][$nombre] ?? 0) + 1;
                }
                if ($this->asignadaDespues($persona['id'], $o)) {
                    $avisos['asignacionPosterior'][$nombre] = ($avisos['asignacionPosterior'][$nombre] ?? 0) + 1;
                }
            }

            $finales[] = $this->cerrarOrden($o, $avisos);
        }

        $avisos = $this->formatearAvisos($avisos);

        return [
            ...$base,
            'ordenes' => $finales,
            'errores' => array_slice($errores, 0, self::MAX_ERRORES_DETALLE),
            'totalErrores' => count($errores),
            'filasConError' => count($filasConError),
            'advertencias' => $avisos,
            'totalAdvertencias' => collect($avisos)->sum(fn ($a) => max(1, count($a['items']))),
            'fechas' => collect($finales)->countBy('fecha_operacion')->sortKeys()->all(),
            'grupos' => $this->grupos($finales),
            'fueraDeOperacion' => collect($fuera)
                ->sortBy([['incluida', 'asc'], ['ordenes', 'desc'], ['nombre', 'asc']])
                ->values()
                ->all(),
            'ordenesFuera' => collect($fuera)->where('incluida', false)->sum('ordenes'),
            'otraOperacion' => ['filas' => $otraOperacion['filas'], 'ordenes' => count($otraOperacion['ordenes'])],
            'totales' => $this->totales($finales),
        ];
    }

    /** Aplica las reglas de estado, avería y faltante a una orden ya agrupada. */
    private function cerrarOrden(array $o, array &$avisos): array
    {
        $estados = array_unique($o['estados']);
        $hayEntrega = (bool) array_intersect($estados, ['aprobada', 'parcial']);
        $hayNoEntrega = (bool) array_intersect($estados, ['rechazada', 'pendiente']);
        $motivo = $o['motivos'][0] ?? null;
        $motivoNorm = MapeoColumnas::normalizar($motivo);

        $estado = match (true) {
            $hayEntrega => EstadoOrden::Aprobada,
            in_array('rechazada', $estados, true) => EstadoOrden::Rechazada,
            default => EstadoOrden::Pendiente,
        };

        $faltante = $hayEntrega && ($hayNoEntrega || in_array('parcial', $estados, true) || ($motivoNorm !== '' && preg_match(self::PATRON_FALTANTE, $motivoNorm)));
        $averia = $motivoNorm !== '' && (bool) preg_match(self::PATRON_AVERIA, $motivoNorm);

        $noEntregados = collect($o['productos'])->whereIn('estado', ['rechazada', 'pendiente'])->pluck('producto')->unique()->values();

        $vehiculoId = $o['placa'] ? ($this->vehiculos[$o['placa']] ?? null) : null;
        if (! $o['placa']) {
            $avisos['sinPlaca']++;
        } elseif (! $vehiculoId) {
            $avisos['vehiculos'][$o['placa']] = ($avisos['vehiculos'][$o['placa']] ?? 0) + 1;
        }

        $auxiliarId = $o['auxiliar_id'];
        if (! $o['auxiliar_nombre'] && ! $o['auxiliar_cedula']) {
            $avisos['sinAuxiliar']++;
        } elseif (! $auxiliarId) {
            $quien = trim(($o['auxiliar_nombre'] ?? 'Sin nombre').($o['auxiliar_cedula'] ? " · C.C. {$o['auxiliar_cedula']}" : ''));
            $avisos['auxiliares'][$quien] = ($avisos['auxiliares'][$quien] ?? 0) + 1;
        } elseif ($o['auxiliar_cedula'] && $o['auxiliar_nombre'] && ! $this->mismoNombre($auxiliarId, $o['auxiliar_nombre'])) {
            // La cuenta de Drivin ("Entregado por") manda, pero si es de otra persona que el asistente, conviene saberlo
            $quien = "{$o['auxiliar_nombre']} · cuenta de C.C. {$o['auxiliar_cedula']}";
            $avisos['entregadoPor'][$quien] = ($avisos['entregadoPor'][$quien] ?? 0) + 1;
        }

        // El conductor no decide si la orden entra (solo llega su nombre), pero si no está en la operación se avisa
        $conductor = is_string($o['conductor']) ? trim($o['conductor']) : '';
        if ($conductor !== '' && ! is_int($this->porNombre($conductor, $this->personalDe($o['sede_id'], $o['fecha_operacion'])))) {
            $avisos['conductores'][$conductor] = ($avisos['conductores'][$conductor] ?? 0) + 1;
        }

        // Un producto se entregó si Drivin lo dice (unidades entregadas) o, sin ese dato, si su fila quedó aprobada
        $productos = collect($o['productos']);
        $entregados = $productos->filter(fn ($p) => $p['entregadas'] !== null ? $p['entregadas'] > 0 : in_array($p['estado'], ['aprobada', 'parcial'], true))->count();

        $motivoId = null;
        if ($estado !== EstadoOrden::Aprobada && $motivo) {
            $motivoId = $this->motivos[$motivoNorm] ?? null;
            if (! $motivoId) {
                $avisos['motivos'][$motivo] = ($avisos['motivos'][$motivo] ?? 0) + 1;
            }
        }

        if ($o['sede_por_defecto']) {
            $avisos['sedePorDefecto']++;
        }
        if ($o['sucursal_de_la_carga']) {
            $avisos['sucursalDeLaCarga']['ordenes']++;
            $avisos['sucursalDeLaCarga']['filas'] += count($o['estados']);
        }

        return [
            'fila' => $o['fila'],
            'fecha_operacion' => $o['fecha_operacion'],
            'sede_id' => $o['sede_id'],
            'sucursal_id' => $o['sucursal_id'],
            'ruta' => $o['ruta'],
            'vehiculo_id' => $vehiculoId,
            'placa' => $o['placa'] ? mb_substr($o['placa'], 0, 10) : null,
            'vehiculo_descripcion' => $o['vehiculo_descripcion'],
            'auxiliar_id' => $auxiliarId,
            'auxiliar_nombre' => $o['auxiliar_nombre'],
            'auxiliar_cedula' => $o['auxiliar_cedula'],
            'codigo_orden' => $o['codigo_orden'],
            'codigo_direccion' => $o['codigo_direccion'],
            'destinatario' => $o['destinatario'],
            'direccion' => $o['direccion'],
            'ciudad' => $o['ciudad'],
            'unidades' => $o['unidades'],
            'productos' => min($productos->count(), 65535),
            'productos_entregados' => min($entregados, 65535),
            'estado' => $estado->value,
            'motivo_rechazo_id' => $motivoId,
            'motivo_texto' => $motivo ? mb_substr($motivo, 0, 255) : null,
            'comentario_pod' => $o['comentario_pod'],
            'hora_entrega' => $o['hora_entrega'],
            'tiene_imagenes' => $o['tiene_imagenes'],
            'devolucion' => $estado === EstadoOrden::Rechazada,
            'averia' => $averia,
            'averia_detalle' => $averia ? mb_substr($motivo, 0, 255) : null,
            'faltante' => $faltante,
            'faltante_detalle' => $faltante && $noEntregados->isNotEmpty() ? mb_substr('No entregado: '.$noEntregados->implode(', '), 0, 255) : null,
            'datos_crudos' => [
                'productos' => $o['productos'],
                'conductor' => $o['conductor'],
            ],
        ];
    }

    /**
     * Quién hizo la orden y si hace parte de su operación.
     *
     * - Con la cédula de "Entregado por", es esa persona (también si ya se retiró) y nunca otra por el nombre: si la
     *   cédula aún no está registrada, la orden queda con ella hasta registrarla ("Fernando Plaza" no es "JUAN
     *   FERNANDO PLAZA GIRALDO" de otra empresa, y una orden mal atribuida ya no se corrige sola al registrar la cédula).
     * - Sin cédula, por el nombre, solo entre el personal de la operación de la fila. Si no está allí, se busca en todo
     *   el personal solo para decir por qué queda por fuera: esa coincidencia por nombre nunca se le atribuye. Y solo con
     *   el nombre completo se dice quién es (y se ofrece asignarla): "Fernando Plaza" de otra empresa es apenas una
     *   posible coincidencia de "JUAN FERNANDO PLAZA GIRALDO", sin nombrarlo ni decir dónde trabaja.
     * - Un nombre que coincide con varias personas es ambiguo: hace falta la cédula. También el que dentro de la
     *   operación solo coincide en parte con alguien ("Fernando Plaza") si otra persona registrada, de donde sea, tiene
     *   ese nombre completo ("Juan Fernando Plaza Giraldo").
     *
     * Devuelve a quién se le atribuye (id; null: queda con el nombre y la cédula de Drivin), por qué queda por fuera
     * (motivo; null si hace parte de la operación o si la orden no dice quién la hizo: de esa queda su propio aviso) y
     * la persona que se encontró por su cédula o su nombre completo, para el enlace que la asigna.
     *
     * @return array{id: int|null, motivo: string|null, persona: int|null}
     */
    private function identificar(array $o): array
    {
        $nombre = $o['auxiliar_nombre'];
        if (! $nombre && ! $o['auxiliar_cedula']) {
            return ['id' => null, 'motivo' => null, 'persona' => null];
        }

        if ($o['auxiliar_cedula']) {
            $id = $this->porCedula[$o['auxiliar_cedula']] ?? null;

            return ['id' => $id, 'motivo' => $id ? $this->motivo($id, $o['sede_id'], $o['fecha_operacion']) : 'sin_registrar', 'persona' => $id];
        }

        $deLaOperacion = $this->porNombre($nombre, $this->personalDe($o['sede_id'], $o['fecha_operacion']));
        if (is_int($deLaOperacion)) {
            // Una coincidencia parcial ("Fernando Plaza") no gana a quien tiene el nombre completo del archivo ("Juan
            // Fernando Plaza Giraldo") aunque esa persona sea de otra operación, esté inactiva o se haya retirado (la carga
            // es a día vencido: llega la última jornada de quien se fue): hace falta la cédula
            $principal = self::nombrePrincipal($nombre);
            $otroConEseNombre = ! $this->esNombreCompleto($deLaOperacion, $nombre)
                && collect($this->palabras)->contains(fn (array $p) => implode(' ', $p) === $principal);

            return $otroConEseNombre
                ? ['id' => null, 'motivo' => 'ambiguo', 'persona' => null]
                : ['id' => $deLaOperacion, 'motivo' => null, 'persona' => $deLaOperacion];
        }

        $cualquiera = $deLaOperacion === false ? false : $this->porNombre($nombre, $this->personas);

        return match (true) {
            $cualquiera === false => ['id' => null, 'motivo' => 'ambiguo', 'persona' => null],
            $cualquiera === null => ['id' => null, 'motivo' => 'sin_registrar', 'persona' => null],
            ! $this->esNombreCompleto($cualquiera, $nombre) => ['id' => null, 'motivo' => 'posible_coincidencia', 'persona' => null],
            default => ['id' => null, 'motivo' => $this->motivo($cualquiera, $o['sede_id'], $o['fecha_operacion']) ?? 'otra_operacion', 'persona' => $cualquiera],
        };
    }

    /** Si el nombre del archivo (el del asistente principal) es exactamente el nombre completo de esa persona. */
    private function esNombreCompleto(int $persona, string $nombre): bool
    {
        return implode(' ', $this->palabras[$persona] ?? []) === self::nombrePrincipal($nombre);
    }

    /**
     * Por qué una persona no hace parte de la operación de una fila (null si sí). Hace parte quien tiene una asignación
     * de la línea logística en la empresa de la sede (si la asignación dice una sede, esa misma) o en toda la línea. Una
     * asignación que ya había terminado en la fecha de la orden no cuenta; la de inicio no se revisa, porque la carga es
     * a día vencido y el personal suele registrarse después de sus primeras jornadas.
     */
    private function motivo(int $persona, int $sedeId, string $fecha): ?string
    {
        $vigentes = $this->vigentesDe($persona, $fecha);
        $empresa = $this->empresaDe[$sedeId] ?? null;
        $enElLugar = $vigentes->filter(fn (Asignacion $a) => ($a->empresa_id === null || $a->empresa_id === $empresa) && ($a->sede_id === null || $a->sede_id === $sedeId));

        return match (true) {
            $enElLugar->contains(fn (Asignacion $a) => $a->lineas->contains('id', $this->logistica)) => null,
            isset($this->retiradas[$persona]) => 'retirada',
            $vigentes->isEmpty() => 'sin_asignacion',
            // Trabaja allí, pero en otra línea (aseo, personal…): no es personal de la operación logística
            $enElLugar->isNotEmpty() => 'otra_linea',
            default => 'otra_operacion',
        };
    }

    /** @return Collection<int, Asignacion> las asignaciones de una persona que no habían terminado en esa fecha */
    private function vigentesDe(int $persona, string $fecha): Collection
    {
        return ($this->asignaciones[$persona] ?? collect())
            ->filter(fn (Asignacion $a) => $a->fecha_fin === null || $a->fecha_fin->toDateString() >= $fecha);
    }

    /**
     * El personal de la operación de una sede en una fecha: con una asignación de la línea logística que la cubre. Es
     * donde se busca a una persona por su nombre.
     *
     * @return Collection<int, array{id: int, tokens: list<string>, nombre: string}>
     */
    private function personalDe(int $sedeId, string $fecha): Collection
    {
        return $this->deLaOperacion["{$sedeId}|{$fecha}"] ??= $this->personas
            ->filter(fn ($p) => $this->motivo($p['id'], $sedeId, $fecha) === null)
            ->values();
    }

    /**
     * Si alguna de sus asignaciones en la operación cubre la sucursal de la orden. No la deja por fuera (la programación
     * permite cubrir otra sucursal de la misma línea): solo se avisa.
     */
    private function cubreSucursal(int $persona, array $o): bool
    {
        if ($o['sucursal_id'] === null) {
            return true;
        }
        $empresa = $this->empresaDe[$o['sede_id']] ?? null;

        return $this->vigentesDe($persona, $o['fecha_operacion'])->contains(fn (Asignacion $a) => $a->lineas->contains('id', $this->logistica)
            && ($a->empresa_id === null || $a->empresa_id === $empresa)
            && ($a->sede_id === null || $a->sede_id === $o['sede_id'])
            && ($a->sucursal_id === null || $a->sucursal_id === $o['sucursal_id']));
    }

    /**
     * Si su asignación en la operación empezó después de la jornada. No la deja por fuera (la carga es a día vencido y el
     * personal se registra tarde: que Drivin diga que entregó allí ese día es evidencia de que trabajó allí): solo se
     * avisa, por si la fecha de inicio quedó mal o ese día trabajaba en otra empresa.
     */
    private function asignadaDespues(int $persona, array $o): bool
    {
        $empresa = $this->empresaDe[$o['sede_id']] ?? null;

        return ! $this->vigentesDe($persona, $o['fecha_operacion'])->contains(fn (Asignacion $a) => $a->lineas->contains('id', $this->logistica)
            && ($a->empresa_id === null || $a->empresa_id === $empresa)
            && ($a->sede_id === null || $a->sede_id === $o['sede_id'])
            && ($a->fecha_inicio === null || $a->fecha_inicio->toDateString() <= $o['fecha_operacion']));
    }

    /**
     * Dónde está asignada (para quien revisa, saber si es un error de asignación). Solo los lugares que quien revisa
     * ve: de otras operaciones no se dice nada.
     *
     * @return list<string>
     */
    private function asignadaA(int $persona, string $fecha): array
    {
        return $this->vigentesDe($persona, $fecha)
            ->filter(fn (Asignacion $a) => $this->alcance->incluye($a->empresa_id, $a->sede_id, $a->sucursal_id))
            ->map(fn (Asignacion $a) => $a->lugar())
            ->unique()
            ->values()
            ->all();
    }

    /** Si la fila es de la operación de la carga (sin empresa: todas). */
    private function enLaOperacion(int $sedeId, ?int $sucursalId, array $operacion): bool
    {
        return ($operacion['empresa_id'] === null || $operacion['empresa_id'] === ($this->empresaDe[$sedeId] ?? null))
            && ($operacion['sede_id'] === null || $operacion['sede_id'] === $sedeId)
            && ($operacion['sucursal_id'] === null || $operacion['sucursal_id'] === $sucursalId);
    }

    /** "Ditransa · TuGo": la empresa y la sede de una orden. */
    private function operacion(int $sedeId): string
    {
        $sede = $this->sedes->firstWhere('id', $sedeId);

        return trim(($sede?->empresa?->nombre ?? '').' · '.($sede?->nombre ?? '—'), ' ·');
    }

    private function cargarMaestros(): void
    {
        // Cada análisis parte de cero: los datos maestros pueden haber cambiado desde el anterior
        $this->vehiculos = $this->porCedula = $this->retiradas = $this->palabras = $this->deLaOperacion = $this->motivos = [];
        $this->logistica = LineaServicio::logistica()->id;

        // Solo las sedes de empresas que reciben la línea logística: en las demás, las órdenes quedarían por fuera de
        // todo informe, seguimiento y tablero de la línea
        $this->sedes = Sede::query()
            ->whereHas('empresa', fn ($q) => $q->whereHas('lineas', fn ($l) => $l->whereKey($this->logistica)))
            ->with('sucursales:id,sede_id,nombre,ciudad,activo', 'empresa:id,nombre')
            ->get();
        $sedes = $this->sedes->modelKeys();
        $this->empresaDe = $this->sedes->pluck('empresa_id', 'id')->all();

        $this->sucursalesPorAlias = Sucursal::query()
            ->whereNotNull('alias_drivin')
            ->whereIn('sede_id', $sedes)
            ->get(['id', 'sede_id', 'alias_drivin'])
            ->map(fn (Sucursal $s) => ['id' => $s->id, 'sede_id' => $s->sede_id, 'alias' => MapeoColumnas::normalizar($s->alias_drivin)])
            ->filter(fn ($s) => $s['alias'] !== '')
            ->sortByDesc(fn ($s) => strlen($s['alias'])) // el alias más específico gana
            ->values();

        $this->sucursalesConSede = Sucursal::query()
            ->whereIn('sede_id', $sedes)
            ->get(['id', 'sede_id', 'nombre', 'alias_drivin'])
            ->map(fn (Sucursal $s) => ['id' => $s->id, 'sede_id' => $s->sede_id, 'nombre' => MapeoColumnas::normalizar($s->nombre), 'alias' => MapeoColumnas::normalizar($s->alias_drivin)]);

        $this->asignaciones = Asignacion::with(['lineas:id,modulo', 'empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre'])
            ->get(['id', 'user_id', 'empresa_id', 'sede_id', 'sucursal_id', 'fecha_inicio', 'fecha_fin'])
            ->groupBy('user_id');

        foreach (Vehiculo::get(['id', 'placa', 'codigo_interno']) as $v) {
            $this->vehiculos[$v->placa] = $v->id;
            if ($v->codigo_interno) {
                $this->vehiculos[Vehiculo::normalizarPlaca($v->codigo_interno)] ??= $v->id;
            }
        }

        // Primero los retirados: si alguien vigente tiene la misma cédula (lo recontrataron), la cédula es suya
        $usuarios = User::withTrashed()->get(['id', 'name', 'cedula', 'activo', 'deleted_at'])->sortBy(fn (User $u) => $u->trashed() ? 0 : 1);
        foreach ($usuarios as $u) {
            $this->palabras[$u->id] = self::palabras($u->name);
            if ($u->trashed()) {
                $this->retiradas[$u->id] = true;
            }
            if (filled($u->cedula)) {
                $this->porCedula[(string) $u->cedula] = $u->id;
            }
        }
        $this->personas = $usuarios
            ->filter(fn (User $u) => $u->activo && ! $u->trashed())
            ->map(fn (User $u) => ['id' => $u->id, 'nombre' => MapeoColumnas::normalizar($u->name), 'tokens' => $this->palabras[$u->id]])
            ->values();

        // Los inactivos (Parámetros) ya no se reconocen: la orden guarda solo el texto de Drivin
        foreach (MotivoRechazo::where('activo', true)->get(['id', 'nombre']) as $m) {
            $this->motivos[MapeoColumnas::normalizar($m->nombre)] = $m->id;
        }
    }

    /**
     * @param  mixed  $esquema  "Nombre del Esquema" de Drivin: la sucursal ("CALI SUR")
     * @param  mixed  $clienteCorporativo  columna "Cliente corporativo" de Drivin: la sede (TuGo, Sodimac…)
     * @param  array{empresa_id: int|null, sede_id: int|null, sucursal_id: int|null}  $operacion  la de la carga
     * @return array{0: int|null, 1: int|null, 2: bool, 3: string|null} sede, sucursal, si se usó la sede por defecto y,
     *                                                                  sin sede, por qué
     */
    private function resolverSedeSucursal(mixed $esquema, mixed $ruta, mixed $clienteCorporativo, mixed $ciudad, array $opciones, array $operacion): array
    {
        $sedeNorm = MapeoColumnas::normalizar((string) $clienteCorporativo);
        $delCliente = $sedeNorm === '' ? null : $this->sedes->first(fn (Sede $s) => in_array($sedeNorm, [MapeoColumnas::normalizar($s->nombre), MapeoColumnas::normalizar($s->codigo)], true));
        // El esquema o el plan dicen la sucursal; si el cliente corporativo dice otra sede, no se elige uno en silencio
        $conCliente = fn (int $sedeId, int $sucursalId) => $delCliente && $delCliente->id !== $sedeId
            ? [null, null, false, self::SUCURSAL_DE_OTRA_SEDE]
            : [$sedeId, $sucursalId, false, null];

        // El esquema es el nombre de la sucursal (o su alias en Drivin); si dos sedes tienen una sucursal con ese
        // nombre, decide el cliente corporativo o, sin él, el plan (entre esas sucursales). Nunca la operación de la
        // carga: la misma fila sería de una sede en una carga y de otra sede en otra
        $esquemaNorm = MapeoColumnas::normalizar((string) $esquema);
        $deVariasSedes = null;
        if ($esquemaNorm !== '') {
            $candidatas = $this->sucursalesConSede->filter(fn ($s) => $esquemaNorm === $s['nombre'] || ($s['alias'] !== '' && ($esquemaNorm === $s['alias'] || str_starts_with($s['alias'], $esquemaNorm.' '))));
            if ($candidatas->count() > 1 && $delCliente) {
                $delEsquema = $candidatas;
                $candidatas = $candidatas->where('sede_id', $delCliente->id);
                // Ninguna es de la sede del cliente: el archivo se contradice, y la fila no cae en esa sede en silencio.
                // Es un error solo si alguna de esas sedes es de esta operación; si ninguna lo es, la fila es de otra
                // operación y solo se cuenta (sin la sucursal, para que no se tome como propia)
                if ($candidatas->isEmpty()) {
                    $deEstaSede = fn (int $sedeId) => $this->enLaOperacion($sedeId, null, [...$operacion, 'sucursal_id' => null]);

                    return $deEstaSede($delCliente->id) || $delEsquema->contains(fn ($s) => $deEstaSede($s['sede_id']))
                        ? [null, null, false, self::SUCURSAL_DE_OTRA_SEDE]
                        : [$delCliente->id, null, false, null];
                }
            }
            if ($candidatas->count() === 1) {
                return $conCliente($candidatas->first()['sede_id'], $candidatas->first()['id']);
            }
            if ($candidatas->pluck('sede_id')->unique()->count() > 1) {
                $deVariasSedes = $candidatas;
            }
        }

        $rutaNorm = MapeoColumnas::normalizar((string) $ruta);
        if ($rutaNorm !== '') {
            foreach ($this->sucursalesPorAlias as $s) {
                if ($rutaNorm === $s['alias'] || str_starts_with($rutaNorm, $s['alias'].' ')) {
                    // Un plan de otra sucursal que las del esquema no desempata: el archivo se contradice
                    if ($deVariasSedes && ! $deVariasSedes->contains('id', $s['id'])) {
                        break;
                    }

                    return $conCliente($s['sede_id'], $s['id']);
                }
            }
        }
        if ($deVariasSedes) {
            // Sin cliente ni plan que decidan: si alguna de esas sedes es de esta operación, la fila es un error visible.
            // Si ninguna lo es, la fila es de otra operación, sea cual sea: se devuelve una de ellas para solo contarla
            $deEsta = $deVariasSedes->contains(fn ($s) => $this->enLaOperacion($s['sede_id'], $s['id'], $operacion));

            return $deEsta ? [null, null, false, self::ESQUEMA_DE_VARIAS_SEDES] : [$deVariasSedes->first()['sede_id'], $deVariasSedes->first()['id'], false, null];
        }

        if ($delCliente) {
            $activas = $delCliente->sucursales->where('activo', true);
            $ciudadNorm = MapeoColumnas::normalizar((string) $ciudad);
            $porCiudad = $activas->filter(fn ($s) => $ciudadNorm !== '' && MapeoColumnas::normalizar($s->ciudad) === $ciudadNorm);
            $sucursal = $activas->count() === 1 ? $activas->first() : ($porCiudad->count() === 1 ? $porCiudad->first() : null);

            return [$delCliente->id, $sucursal?->id, false, null];
        }

        if (! empty($opciones['sede_id'])) {
            return [(int) $opciones['sede_id'], ! empty($opciones['sucursal_id']) ? (int) $opciones['sucursal_id'] : null, true, null];
        }

        return [null, null, false, null];
    }

    /** @return list<string> las palabras de un nombre, normalizadas */
    private static function palabras(?string $nombre): array
    {
        return array_values(array_filter(explode(' ', MapeoColumnas::normalizar($nombre))));
    }

    /** El nombre del asistente, normalizado; si vienen varios separados ("A / B", "A, B"), el primero. */
    private static function nombrePrincipal(string $nombre): string
    {
        return MapeoColumnas::normalizar(preg_split('/\s*(?:[,;\/|]|\sy\s)\s*/i', $nombre)[0] ?? $nombre);
    }

    /**
     * Quién de estas personas tiene ese nombre: int si es una sola, null si nadie, false si es ambiguo (hace falta la
     * cédula). El archivo trae los dos apellidos ("CRISTIAN ALEJANDRO APONZA MINA") y la persona puede tener uno solo:
     * hay coincidencia si todas las palabras de su nombre están en el del archivo. Gana el nombre exacto; sin él, la
     * coincidencia parcial vale solo si es una: con dos o más ("Fernando Plaza" y "Juan Plaza Giraldo") no se elige
     * a una en silencio, aunque una tenga más palabras.
     *
     * @param  Collection<int, array{id: int, tokens: list<string>, nombre: string}>  $personas
     */
    private function porNombre(string $nombre, Collection $personas): int|false|null
    {
        $norm = self::nombrePrincipal($nombre);
        $tokens = array_flip(explode(' ', $norm));

        $exactos = $personas->where('nombre', $norm);
        if ($exactos->isNotEmpty()) {
            return $exactos->count() === 1 ? $exactos->first()['id'] : false;
        }

        $candidatos = $personas->filter(fn ($e) => count($e['tokens']) >= 2 && collect($e['tokens'])->every(fn ($t) => isset($tokens[$t])));

        return match ($candidatos->count()) {
            0 => null,
            1 => $candidatos->first()['id'],
            default => false,
        };
    }

    /** Si el nombre del archivo es el de esa persona (la misma regla de porNombre). */
    private function mismoNombre(int $persona, string $nombre): bool
    {
        $suyo = $this->palabras[$persona] ?? [];

        return $suyo !== [] && is_int($this->porNombre($nombre, collect([['id' => $persona, 'nombre' => implode(' ', $suyo), 'tokens' => $suyo]])));
    }

    private function fecha(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        if (is_numeric($v) && (float) $v > 20000 && (float) $v < 80000) {
            return Carbon::instance(FechaExcel::excelToDateTimeObject((float) $v))->toDateString();
        }

        $texto = trim((string) $v);
        foreach (['Y-m-d', 'd/m/Y', 'd-m-Y', 'Y/m/d', 'd.m.Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'd/m/Y H:i:s', 'd/m/Y H:i'] as $formato) {
            $f = \DateTime::createFromFormat('!'.$formato, $texto);
            $errores = \DateTime::getLastErrors();
            if ($f && (! $errores || ($errores['warning_count'] === 0 && $errores['error_count'] === 0))) {
                return $f->format('Y-m-d');
            }
        }

        return null;
    }

    private function fechaHora(mixed $v, string $fecha): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }

        if (is_numeric($v)) {
            $n = (float) $v;
            if ($n > 20000) {
                return Carbon::instance(FechaExcel::excelToDateTimeObject($n))->toDateTimeString();
            }
            if ($n >= 0 && $n < 1) { // solo hora como fracción del día
                return Carbon::parse($fecha)->addSeconds((int) round($n * 86400))->toDateTimeString();
            }

            return null;
        }

        $texto = trim((string) $v);
        if (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $texto)) {
            return Carbon::parse($fecha.' '.$texto)->toDateTimeString();
        }

        try {
            return Carbon::parse($texto)->toDateTimeString();
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, array{0: int|null, 1: bool}> clave fecha|codigo => la carga que ya la importó y si quien revisa la ve */
    private function ordenesExistentes(array $ordenes): array
    {
        if ($ordenes === []) {
            return [];
        }

        $codigos = array_unique(array_column($ordenes, 'codigo_orden'));
        $fechas = array_unique(array_column($ordenes, 'fecha_operacion'));

        $existentes = [];
        foreach (array_chunk($codigos, 1000) as $lote) {
            Orden::query()
                ->whereIn('codigo_orden', $lote)
                ->whereIn('fecha_operacion', $fechas)
                ->get(['codigo_orden', 'fecha_operacion', 'carga_id'])
                ->each(function (Orden $o) use (&$existentes) {
                    $existentes[$o->fecha_operacion->toDateString().'|'.$o->codigo_orden] = $o->carga_id;
                });
        }

        $visibles = Carga::withTrashed()->whereIn('id', array_filter(array_unique($existentes)))->get(['id', 'empresa_id', 'sede_id', 'sucursal_id'])
            ->filter(fn (Carga $c) => $c->cabeEn($this->alcance))
            ->modelKeys();

        return array_map(fn ($carga) => [$carga, in_array($carga, $visibles, true)], $existentes);
    }

    /** @return array<string, true> */
    private function informesCerrados(array $ordenes): array
    {
        $fechas = array_unique(array_column($ordenes, 'fecha_operacion'));
        if ($fechas === []) {
            return [];
        }

        return InformeDiario::query()
            ->where('estado', EstadoInforme::Cerrado)
            ->whereIn('fecha_operacion', $fechas)
            ->get(['fecha_operacion', 'sede_id', 'sucursal_id'])
            ->mapWithKeys(fn ($i) => [$i->fecha_operacion->toDateString().'|'.$i->sede_id.'|'.($i->sucursal_id ?? '') => true])
            ->all();
    }

    private function formatearAvisos(array $a): array
    {
        $lista = [];
        $top = fn (array $conteos) => collect($conteos)->sortDesc()->map(fn ($n, $k) => ['valor' => (string) $k, 'ordenes' => $n])->values()->all();

        // Primero: decide en qué sucursal quedan órdenes, y quien revisa debe verlo antes de confirmar
        ['filas' => $filas, 'ordenes' => $ordenes, 'nombre' => $sucursal] = $a['sucursalDeLaCarga'];
        if ($ordenes) {
            $lista[] = ['tipo' => 'sucursal_de_la_carga', 'titulo' => 'Sucursal sin identificar en Drivin', 'detalle' => "No se pudo identificar la sucursal en Drivin: quedan en {$sucursal}. "
                .($filas === 1 ? '1 fila' : "{$filas} filas").' ('.($ordenes === 1 ? '1 orden' : "{$ordenes} órdenes").') '
                .($filas === 1 ? 'trae' : 'traen').' la sede, pero ni el esquema ni el plan dicen la sucursal. Revisa que sean de esta sucursal antes de confirmar.', 'items' => []];
        }

        if ($a['vehiculos']) {
            $lista[] = ['tipo' => 'vehiculos', 'titulo' => 'Vehículos nuevos', 'detalle' => $a['agregaVehiculos']
                ? 'Al importar se agregan a Flota con la descripción de Drivin. Allí puedes completar su tipo y su conductor habitual.'
                // Flota es de todas las empresas: la completa quien la administra
                : 'No están en Flota: se importan con su placa. Quien administra la Flota puede agregarlos y las próximas cargas los reconocerán.', 'items' => $top($a['vehiculos'])];
        }
        if ($a['auxiliares']) {
            $lista[] = ['tipo' => 'auxiliares', 'titulo' => 'Auxiliares sin identificar en Usuarios', 'detalle' => 'Se importan con el nombre y la cédula de Drivin. Cuando la persona quede registrada en Usuarios con esa cédula (o se importe el Excel del personal), sus entregas pasan a su nombre.', 'items' => $top($a['auxiliares'])];
        }
        if ($a['entregadoPor']) {
            $lista[] = ['tipo' => 'entregado_por', 'titulo' => 'Entregas marcadas con la cuenta de otra persona', 'detalle' => 'La cédula de «Entregado por» no es la del asistente de la fila. La orden queda con el dueño de esa cuenta de Drivin: revisa quién la usó.', 'items' => $top($a['entregadoPor'])];
        }
        if ($a['asignacionPosterior']) {
            $lista[] = ['tipo' => 'asignacion_posterior', 'titulo' => 'Asignaciones que empiezan después de la jornada', 'detalle' => 'Su asignación en esta operación empieza después de la fecha de sus órdenes. Sus órdenes sí se importan (Drivin dice que entregaron aquí); revisa la fecha de inicio de la asignación.', 'items' => $top($a['asignacionPosterior'])];
        }
        if ($a['otraSucursal']) {
            $lista[] = ['tipo' => 'otra_sucursal', 'titulo' => 'Personal asignado a otra sucursal', 'detalle' => 'Trabajan en esta sede, pero su asignación es de otra sucursal. Sus órdenes sí se importan (pudieron cubrir esta sucursal); si ya trabajan aquí, actualiza su asignación.', 'items' => $top($a['otraSucursal'])];
        }
        if ($a['conductores']) {
            $lista[] = ['tipo' => 'conductores', 'titulo' => 'Conductores sin asignación en esta operación', 'detalle' => 'No se encontraron por su nombre entre el personal asignado a la operación de sus órdenes. Sus órdenes sí se importan: si trabajan aquí, asígnalos.', 'items' => $top($a['conductores'])];
        }
        if ($a['motivos']) {
            $lista[] = ['tipo' => 'motivos', 'titulo' => 'Motivos de rechazo fuera del catálogo', 'detalle' => 'Se guardan como texto libre.', 'items' => $top($a['motivos'])];
        }
        if ($a['sinAuxiliar']) {
            $lista[] = ['tipo' => 'sin_auxiliar', 'titulo' => 'Órdenes sin auxiliar', 'detalle' => $a['sinAuxiliar'] === 1 ? '1 orden no indica el asistente del conductor.' : "{$a['sinAuxiliar']} órdenes no indican el asistente del conductor.", 'items' => []];
        }
        if ($a['sinPlaca']) {
            $lista[] = ['tipo' => 'sin_placa', 'titulo' => 'Órdenes sin vehículo', 'detalle' => $a['sinPlaca'] === 1 ? '1 orden no indica la placa.' : "{$a['sinPlaca']} órdenes no indican la placa.", 'items' => []];
        }
        if ($a['sedePorDefecto']) {
            $lista[] = ['tipo' => 'sede_defecto', 'titulo' => 'Sede asignada por defecto', 'detalle' => $a['sedePorDefecto'] === 1
                ? '1 orden no traía un plan o un cliente corporativo reconocible y se asignó a la sede por defecto elegida.'
                : "{$a['sedePorDefecto']} órdenes no traían un plan o un cliente corporativo reconocible y se asignaron a la sede por defecto elegida.", 'items' => []];
        }

        return $lista;
    }

    /** Vista previa del informe: fecha > sede > sucursal > ruta > placa > auxiliar (RF-05). */
    private function grupos(array $ordenes): array
    {
        $nombresSedes = $this->sedes->pluck('nombre', 'id');
        $nombresSucursales = $this->sedes->flatMap->sucursales->pluck('nombre', 'id');

        return collect($ordenes)
            ->groupBy(fn ($o) => implode('|', [$o['fecha_operacion'], $o['sede_id'], $o['sucursal_id'], $o['ruta'], $o['placa'], $o['auxiliar_nombre']]))
            ->map(function (Collection $g) use ($nombresSedes, $nombresSucursales) {
                $p = $g->first();
                $e = ConsolidadorInforme::entregas($g);

                return [
                    'fecha' => $p['fecha_operacion'],
                    'operacion' => $this->operacion($p['sede_id']),
                    'sede' => $nombresSedes[$p['sede_id']] ?? '—',
                    'sucursal' => $p['sucursal_id'] ? ($nombresSucursales[$p['sucursal_id']] ?? null) : null,
                    'ruta' => $p['ruta'],
                    'placa' => $p['placa'],
                    'vehiculoRegistrado' => $p['vehiculo_id'] !== null,
                    'auxiliar' => $p['auxiliar_nombre'],
                    'auxiliarReconocido' => $p['auxiliar_id'] !== null,
                    'ordenes' => $g->count(),
                    'sinImagenes' => $g->where('tiene_imagenes', false)->count(),
                    // Entregas por producto, como quedarán en el informe
                    'asignadas' => $e['asignadas'],
                    'realizadas' => $e['realizadas'],
                    'devoluciones' => $e['devoluciones'],
                    'faltantes' => $g->where('faltante', true)->count(),
                    'averias' => $g->where('averia', true)->count(),
                    'efectividad' => $e['efectividad'],
                ];
            })
            ->sortBy([['fecha', 'asc'], ['sede', 'asc'], ['sucursal', 'asc'], ['auxiliar', 'asc']])
            ->values()
            ->all();
    }

    private function totales(array $ordenes): array
    {
        $c = collect($ordenes);
        $e = ConsolidadorInforme::entregas($c);

        return [
            // Las órdenes que se importan; las entregas (por producto), como en el informe
            'ordenes' => $c->count(),
            'asignadas' => $e['asignadas'],
            'realizadas' => $e['realizadas'],
            'devoluciones' => $e['devoluciones'],
            'faltantes' => $c->where('faltante', true)->count(),
            'averias' => $c->where('averia', true)->count(),
            'efectividad' => $e['efectividad'],
        ];
    }
}
