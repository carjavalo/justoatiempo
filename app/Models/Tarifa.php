<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Lo que vale un turno y cada hora extra o recargo en un lugar, desde una fecha: lo que se le cobra al cliente
 * (cobro) o lo que se le paga a la persona (pago), con las reglas para calcularlo.
 */
class Tarifa extends Model
{
    use SoftDeletes;

    public const COBRO = 'cobro';

    public const PAGO = 'pago';

    /** Los valores en pesos: el turno completo y cada hora. */
    public const VALORES = [
        'turno', 'turno_dominical', 'extra_diurna', 'extra_nocturna', 'recargo_nocturno',
        'extra_dominical_diurna', 'extra_dominical_nocturna', 'recargo_nocturno_dominical',
    ];

    /** Los porcentajes que se suman al total de una prefactura. */
    public const PORCENTAJES = ['administracion', 'imprevistos', 'utilidad', 'iva_utilidad'];

    /** Qué tan específica es cada parte del lugar: la sucursal manda sobre la sede, esta sobre la empresa… */
    private const PESOS = ['sucursal_id' => 8, 'sede_id' => 4, 'empresa_id' => 2, 'ciudad' => 1];

    protected $fillable = [
        'tipo', 'nombre', 'empresa_id', 'sede_id', 'sucursal_id', 'ciudad', 'desde',
        ...self::VALORES,
        'minutos_turno', 'noche_desde', 'noche_hasta', 'recargo_en_extra', 'recargo_madrugada',
        ...self::PORCENTAJES,
        'creada_por',
    ];

    /** Las reglas con que nace una tarifa: las mismas del cuadro de operaciones. */
    protected $attributes = [
        'minutos_turno' => 420, 'noche_desde' => '19:00', 'noche_hasta' => '06:00',
        'recargo_en_extra' => true, 'recargo_madrugada' => false,
        'administracion' => 0, 'imprevistos' => 0, 'utilidad' => 0, 'iva_utilidad' => 0,
    ];

    protected function casts(): array
    {
        return [
            'desde' => 'date',
            'minutos_turno' => 'integer',
            'recargo_en_extra' => 'boolean',
            'recargo_madrugada' => 'boolean',
            ...array_fill_keys([...self::VALORES, ...self::PORCENTAJES], 'float'),
        ];
    }

    /**
     * La tarifa que rige en un lugar y una fecha: la del lugar más específico y, entre las de ese lugar, la última en
     * empezar. Null si no hay ninguna (ni general): ese turno no se puede liquidar.
     */
    public static function para(string $tipo, Carbon $fecha, ?int $empresaId, ?int $sedeId = null, ?int $sucursalId = null, ?string $ciudad = null): ?self
    {
        $lugar = ['sucursal_id' => $sucursalId, 'sede_id' => $sedeId, 'empresa_id' => $empresaId, 'ciudad' => $ciudad];

        return static::query()
            ->where('tipo', $tipo)
            ->whereDate('desde', '<=', $fecha->toDateString())
            ->where(function (Builder $q) use ($lugar) {
                foreach ($lugar as $columna => $valor) {
                    $q->where(fn (Builder $c) => $c->whereNull($columna)->when($valor !== null, fn (Builder $o) => $o->orWhere($columna, $valor)));
                }
            })
            ->get()
            ->sortByDesc(fn (self $t) => [$t->especificidad(), $t->desde->toDateString(), $t->id])
            ->first();
    }

    private function especificidad(): int
    {
        return array_sum(array_filter(self::PESOS, fn (string $columna) => $this->{$columna} !== null, ARRAY_FILTER_USE_KEY));
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class)->withTrashed();
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class)->withTrashed();
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class)->withTrashed();
    }

    public function creadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por')->withTrashed();
    }
}
