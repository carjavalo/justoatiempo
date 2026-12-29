<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Lo que se le suma o se le descuenta a una persona en una quincena, aparte de sus turnos. */
class MovimientoNomina extends Model
{
    /** Abono a una avería o préstamo: se descuenta y baja su saldo. */
    public const ABONO = 'abono';

    public const DESCUENTO = 'descuento';

    /** Algo pendiente que se le paga (p. ej. el saldo de otra quincena). */
    public const PAGO = 'pago';

    protected $table = 'nomina_movimientos';

    protected $fillable = ['user_id', 'quincena', 'tipo', 'concepto', 'valor', 'deuda_id', 'registrado_por'];

    protected function casts(): array
    {
        return ['quincena' => 'date:Y-m-d', 'valor' => 'float'];
    }
}
