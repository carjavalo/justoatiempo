<?php

namespace App\Support;

use App\Models\Empresa;
use Illuminate\Support\Collection;

/**
 * Las empresas clientes con sus sedes y sucursales activas, para elegir un lugar en un formulario de liquidación
 * (el turno trabajado, la tarifa), de cualquier línea de servicio.
 */
final class Lugares
{
    /**
     * Cada lugar que cabe en el alcance. "hoja" es el más específico: una sucursal, o la sede o la empresa que no
     * tiene nada debajo; allí se registran los turnos.
     *
     * @return Collection<int, array{clave: string, empresa_id: int, sede_id: int|null, sucursal_id: int|null, nombre: string, detalle: string, ciudad: string|null, hoja: bool}>
     */
    public static function para(Alcance $alcance): Collection
    {
        return Empresa::query()
            ->where('activo', true)
            ->with([
                'sedes' => fn ($q) => $q->where('activo', true)->orderBy('nombre'),
                'sedes.sucursales' => fn ($q) => $q->where('activo', true)->orderBy('nombre'),
            ])
            ->orderBy('nombre')
            ->get(['id', 'nombre'])
            ->flatMap(function (Empresa $e) {
                $lugares = [self::lugar($e->id, null, null, $e->nombre, 'Toda la empresa', null, $e->sedes->isEmpty())];
                foreach ($e->sedes as $sede) {
                    $lugares[] = self::lugar($e->id, $sede->id, null, $sede->nombre, $e->nombre, null, $sede->sucursales->isEmpty());
                    foreach ($sede->sucursales as $s) {
                        $lugares[] = self::lugar($e->id, $sede->id, $s->id, "{$sede->nombre} · {$s->nombre}", collect([$e->nombre, $s->ciudad])->filter()->implode(' · '), $s->ciudad, true);
                    }
                }

                return $lugares;
            })
            ->filter(fn (array $l) => $alcance->incluye($l['empresa_id'], $l['sede_id'], $l['sucursal_id']))
            ->values();
    }

    private static function lugar(int $empresa, ?int $sede, ?int $sucursal, string $nombre, string $detalle, ?string $ciudad, bool $hoja): array
    {
        return [
            'clave' => OperacionLinea::clave($empresa, $sede, $sucursal),
            'empresa_id' => $empresa, 'sede_id' => $sede, 'sucursal_id' => $sucursal,
            'nombre' => $nombre, 'detalle' => $detalle, 'ciudad' => $ciudad, 'hoja' => $hoja,
        ];
    }

    /**
     * Una clave ("3-5-0") en sus columnas, sin revisar que exista.
     *
     * @return array{empresa_id: int|null, sede_id: int|null, sucursal_id: int|null}
     */
    public static function columnas(string $clave): array
    {
        [$empresa, $sede, $sucursal] = array_pad(array_map('intval', explode('-', $clave)), 3, 0);

        return ['empresa_id' => $empresa ?: null, 'sede_id' => $sede ?: null, 'sucursal_id' => $sucursal ?: null];
    }
}
