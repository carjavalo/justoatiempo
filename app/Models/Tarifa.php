<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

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

    /** Lo que lleva un desprendible además de los turnos: auxilio de transporte del mes y porcentaje que se descuenta. */
    public const DE_PAGO = ['auxilio_mes', 'salud_pension'];

    /** Qué tan específica es cada parte del lugar: la sucursal manda sobre la sede, esta sobre la empresa… */
    private const PESOS = ['sucursal_id' => 8, 'sede_id' => 4, 'empresa_id' => 2, 'ciudad' => 1];

    protected $fillable = [
        'tipo', 'nombre', 'empresa_id', 'sede_id', 'sucursal_id', 'ciudad', 'desde',
        ...self::VALORES,
        'minutos_turno', 'noche_desde', 'noche_hasta', 'recargo_en_extra', 'recargo_madrugada',
        'turno_proporcional', ...self::DE_PAGO,
        ...self::PORCENTAJES,
        'creada_por',
    ];

    /** Las reglas con que nace una tarifa: las mismas del cuadro de operaciones. */
    protected $attributes = [
        'minutos_turno' => 420, 'noche_desde' => '19:00', 'noche_hasta' => '06:00',
        'recargo_en_extra' => true, 'recargo_madrugada' => false,
        'turno_proporcional' => false, 'auxilio_mes' => 0, 'salud_pension' => 0,
        'administracion' => 0, 'imprevistos' => 0, 'utilidad' => 0, 'iva_utilidad' => 0,
    ];

    protected function casts(): array
    {
        return [
            'desde' => 'date',
            'minutos_turno' => 'integer',
            'recargo_en_extra' => 'boolean',
            'recargo_madrugada' => 'boolean',
            'turno_proporcional' => 'boolean',
            ...array_fill_keys([...self::VALORES, ...self::PORCENTAJES, ...self::DE_PAGO], 'float'),
        ];
    }

    /**
     * La tarifa que rige en un lugar y una fecha: la del lugar más específico y, entre las de ese lugar, la última en
     * empezar. Null si no hay ninguna (ni general): ese turno no se puede liquidar.
     */
    public static function para(string $tipo, Carbon $fecha, ?int $empresaId, ?int $sedeId = null, ?int $sucursalId = null, ?string $ciudad = null): ?self
    {
        return self::elegir(static::where('tipo', $tipo)->get(), $fecha, $empresaId, $sedeId, $sucursalId, $ciudad);
    }

    /**
     * La misma elección entre tarifas ya leídas (todas de un tipo), para liquidar muchos turnos.
     *
     * @param  Collection<int, self>  $tarifas
     */
    public static function elegir(Collection $tarifas, Carbon $fecha, ?int $empresaId, ?int $sedeId = null, ?int $sucursalId = null, ?string $ciudad = null): ?self
    {
        $dia = $fecha->toDateString();
        $aplica = fn (?int $propio, ?int $valor) => $propio === null || $propio === $valor;

        return $tarifas
            ->filter(fn (self $t) => $t->desde->toDateString() <= $dia
                && $aplica($t->empresa_id, $empresaId) && $aplica($t->sede_id, $sedeId) && $aplica($t->sucursal_id, $sucursalId)
                && ($t->ciudad === null || self::ciudadComparable($t->ciudad) === self::ciudadComparable($ciudad)))
            ->sortByDesc(fn (self $t) => [$t->especificidad(), $t->desde->toDateString(), $t->id])
            ->first();
    }

    /** "Bogotá" y "bogota" son la misma. */
    private static function ciudadComparable(?string $ciudad): string
    {
        return Str::lower(Str::ascii(trim((string) $ciudad)));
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
