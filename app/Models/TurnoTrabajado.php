<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Lo que una persona trabajó un día en un lugar, con sus horas reales de inicio y fin: una fila del cuadro de
 * operaciones. De aquí salen lo que se le cobra al cliente y lo que se le paga a la persona, cada uno con su tarifa.
 */
class TurnoTrabajado extends Model
{
    use SoftDeletes;

    protected $table = 'turnos_trabajados';

    protected $fillable = [
        'fecha', 'user_id', 'empresa_id', 'sede_id', 'sucursal_id', 'vehiculo_id', 'analista',
        'hora_inicio', 'hora_fin', 'registrado_por',
    ];

    protected function casts(): array
    {
        return ['fecha' => 'date'];
    }

    /** La tarifa de cobro o de pago que le corresponde por su lugar y su fecha. */
    public function tarifa(string $tipo): ?Tarifa
    {
        return Tarifa::para($tipo, $this->fecha, $this->empresa_id, $this->sede_id, $this->sucursal_id, $this->sucursal?->ciudad);
    }

    /** Su lugar como en el cuadro: "TuGo Sur" para la sucursal Cali Sur (de Cali) de TuGo. */
    public function servicio(): string
    {
        $sede = $this->sede?->nombre ?? $this->empresa?->nombre ?? '';
        $sucursal = $this->sucursal;
        $zona = $sucursal ? str_ireplace(array_filter([$sede, (string) $sucursal->ciudad]), '', $sucursal->nombre) : '';

        return Str::squish("{$sede} {$zona}");
    }

    public function persona(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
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

    public function vehiculo(): BelongsTo
    {
        return $this->belongsTo(Vehiculo::class)->withTrashed();
    }

    public function registradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrado_por')->withTrashed();
    }
}
