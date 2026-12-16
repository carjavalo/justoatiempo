<?php

namespace App\Models;

use App\Enums\EstadoCarga;
use App\Support\Alcance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * Una preliquidación de Drivin subida a la plataforma. Es de una operación (empresa, sede y sucursal, elegidas al
 * subirla; sin empresa, de todas): solo se importan sus filas y solo la ve quien ve esa operación completa.
 */
class Carga extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'archivo_nombre', 'archivo_path', 'archivo_hash', 'hoja', 'fila_encabezados', 'fecha_operacion', 'estado',
        'empresa_id', 'sede_id', 'sucursal_id',
        'total_filas', 'filas_validas', 'filas_error', 'ordenes_importadas', 'advertencias', 'errores',
        'mapeo_columnas', 'opciones', 'resumen', 'duracion_ms', 'cargado_por', 'procesado_en', 'anulada_por', 'anulada_en',
    ];

    protected function casts(): array
    {
        return [
            'fecha_operacion' => 'date',
            'estado' => EstadoCarga::class,
            'errores' => 'array',
            'mapeo_columnas' => 'array',
            'opciones' => 'array',
            'resumen' => 'array',
            'procesado_en' => 'datetime',
            'anulada_en' => 'datetime',
        ];
    }

    public function enRevision(): bool
    {
        return $this->estado === EstadoCarga::EnRevision;
    }

    public function ordenes(): HasMany
    {
        return $this->hasMany(Orden::class);
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cargado_por')->withTrashed();
    }

    public function anuladaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulada_por')->withTrashed();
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

    /** @return array{empresa_id: int|null, sede_id: int|null, sucursal_id: int|null} La operación de la carga (todo null: todas). */
    public function operacionElegida(): array
    {
        return ['empresa_id' => $this->empresa_id, 'sede_id' => $this->sede_id, 'sucursal_id' => $this->sucursal_id];
    }

    /** "Ditransa · TuGo · Cali Sur"; sin empresa, "Todas las operaciones" (también las cargas de antes de elegirla). */
    public function lugar(): string
    {
        if ($this->empresa_id === null) {
            return 'Todas las operaciones';
        }

        $this->loadMissing('empresa:id,nombre', 'sede:id,nombre', 'sucursal:id,nombre');

        return implode(' · ', array_filter([$this->empresa?->nombre, $this->sede?->nombre, $this->sucursal?->nombre]));
    }

    /**
     * Si cabe completa en lo que alguien ve: quien ve solo una sede no abre la carga de toda su empresa (traería las
     * órdenes y el personal de las demás sedes), y una carga de todas las operaciones es solo de quien las ve todas.
     */
    public function cabeEn(Alcance $alcance): bool
    {
        return $alcance->incluye($this->empresa_id, $this->sede_id, $this->sucursal_id);
    }

    /** Las cargas que caben completas en lo que alguien ve (la misma regla de cabeEn, en la consulta). */
    public function scopeCabenEn(Builder $q, Alcance $alcance): Builder
    {
        if ($alcance->todo) {
            return $q;
        }

        return $q->where(function (Builder $w) use ($alcance) {
            $w->whereRaw('1 = 0');
            foreach ($alcance->lugares as $l) {
                $w->orWhere(fn (Builder $o) => $o->where('cargas.empresa_id', $l['empresa'])
                    ->when($l['sede'], fn ($q, int $id) => $q->where('cargas.sede_id', $id))
                    ->when($l['sucursal'], fn ($q, int $id) => $q->where('cargas.sucursal_id', $id)));
            }
        });
    }

    /**
     * Las cargas cuya operación se cruza con esta: una contiene a la otra o son la misma (todas las operaciones se cruzan
     * con cualquiera; dos sucursales de la misma sede, no). Con el mismo archivo, se importarían las mismas filas dos veces.
     */
    public function scopeCruzanCon(Builder $q, ?int $empresa, ?int $sede, ?int $sucursal): Builder
    {
        foreach (['empresa_id' => $empresa, 'sede_id' => $sede, 'sucursal_id' => $sucursal] as $columna => $id) {
            if ($id !== null) {
                $q->where(fn (Builder $w) => $w->whereNull("cargas.{$columna}")->orWhere("cargas.{$columna}", $id));
            }
        }

        return $q;
    }
}
