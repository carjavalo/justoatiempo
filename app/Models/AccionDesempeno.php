<?php

namespace App\Models;

use App\Enums\TipoAccion;
use App\Support\Alcance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class AccionDesempeno extends Model
{
    use SoftDeletes;

    protected $table = 'acciones_desempeno';

    protected $fillable = [
        'user_id', 'linea_servicio_id', 'informe_id', 'novedad_id', 'empresa_id', 'sede_id', 'sucursal_id', 'fecha', 'tipo',
        'descripcion', 'efectividad_referencia', 'notificado', 'registrado_por',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'tipo' => TipoAccion::class,
            'efectividad_referencia' => 'decimal:2',
            'notificado' => 'boolean',
        ];
    }

    /** La persona a la que se le hace el seguimiento. */
    public function persona(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }

    public function informe(): BelongsTo
    {
        return $this->belongsTo(InformeDiario::class, 'informe_id');
    }

    public function linea(): BelongsTo
    {
        return $this->belongsTo(LineaServicio::class, 'linea_servicio_id')->withTrashed();
    }

    /** La novedad por la que se tomó (en las líneas sin Drivin). */
    public function novedad(): BelongsTo
    {
        return $this->belongsTo(NovedadLinea::class, 'novedad_id');
    }

    /** Dónde se registró: la empresa y, si se sabe, su sede y su sucursal. */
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

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por')->withTrashed();
    }

    protected static function booted(): void
    {
        // Dónde se registró, si no se dice: el lugar de su informe (la empresa, la de su sede) o el de su novedad. Así
        // ninguna vía (el seeder, una importación, otro controlador) deja sin lugar una acción que lo tiene
        static::creating(function (AccionDesempeno $accion) {
            if ($accion->empresa_id !== null) {
                return;
            }
            $lugar = null;
            if ($accion->informe_id !== null) {
                $informe = InformeDiario::withTrashed()->with('sede:id,empresa_id')->find($accion->informe_id, ['id', 'sede_id', 'sucursal_id']);
                $lugar = $informe ? [$informe->sede?->empresa_id, $informe->sede_id, $informe->sucursal_id] : null;
            } elseif ($accion->novedad_id !== null) {
                $novedad = NovedadLinea::withTrashed()->find($accion->novedad_id, ['id', 'empresa_id', 'sede_id', 'sucursal_id']);
                $lugar = $novedad ? [$novedad->empresa_id, $novedad->sede_id, $novedad->sucursal_id] : null;
            }
            if ($lugar !== null) {
                [$accion->empresa_id, $accion->sede_id, $accion->sucursal_id] = $lugar;
            }
        });
    }

    /**
     * Solo las acciones que ve quien mira. Quien trabaja en dos empresas no debe ver en una los llamados de atención de
     * la otra: cada acción se ve en los lugares de su alcance (como las novedades y los informes) y, si eligió una sede,
     * solo en esa y en toda su empresa (las de una novedad de toda la empresa no tienen sede). Las que no tienen lugar
     * (las de antes de guardarlo, sin informe ni novedad) no se pueden ubicar: las ven quien ve toda la línea, quien las
     * registró y la persona misma.
     */
    public function scopeVisiblesPara(Builder $q, User $yo, Alcance $alcance, ?int $sede = null): Builder
    {
        return $q->where(function (Builder $w) use ($yo, $alcance, $sede) {
            $w->where(function (Builder $conLugar) use ($alcance, $sede) {
                $conLugar->whereNotNull('acciones_desempeno.empresa_id')
                    ->when($sede, fn (Builder $s, int $id) => $s->where(fn (Builder $enSede) => $enSede
                        ->where('acciones_desempeno.sede_id', $id)
                        ->orWhere(fn (Builder $deLaEmpresa) => $deLaEmpresa->whereNull('acciones_desempeno.sede_id')
                            ->whereIn('acciones_desempeno.empresa_id', Sede::withTrashed()->whereKey($id)->select('empresa_id')))));
                if (! $alcance->todo) {
                    $conLugar->where(function (Builder $o) use ($alcance) {
                        $o->whereRaw('1 = 0');
                        foreach ($alcance->lugares as $l) {
                            $o->orWhere(fn (Builder $p) => $p->where('acciones_desempeno.empresa_id', $l['empresa'])
                                ->when($l['sede'], fn (Builder $s, int $id) => $s->where('acciones_desempeno.sede_id', $id))
                                ->when($l['sucursal'], fn (Builder $s, int $id) => $s->where('acciones_desempeno.sucursal_id', $id)));
                        }
                    });
                }
            })->orWhere(fn (Builder $sinLugar) => $sinLugar->whereNull('acciones_desempeno.empresa_id')
                ->when(! $alcance->todo, fn (Builder $s) => $s->where(fn (Builder $suya) => $suya
                    ->where('acciones_desempeno.registrado_por', $yo->id)
                    ->orWhere('acciones_desempeno.user_id', $yo->id))));
        });
    }
}
