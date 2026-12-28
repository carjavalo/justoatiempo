<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** Una avería o un préstamo que la persona paga con abonos de sus quincenas. */
class DeudaPersonal extends Model
{
    use SoftDeletes;

    protected $table = 'nomina_deudas';

    protected $fillable = ['user_id', 'desde', 'concepto', 'valor', 'registrada_por'];

    protected function casts(): array
    {
        return ['desde' => 'date:Y-m-d', 'valor' => 'float'];
    }

    public function abonos(): HasMany
    {
        return $this->hasMany(MovimientoNomina::class, 'deuda_id');
    }
}
