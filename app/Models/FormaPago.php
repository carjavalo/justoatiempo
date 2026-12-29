<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Cómo se le paga a una persona desde una quincena: con el turno de la tarifa de pago o con un valor propio, y si lleva
 * auxilio de transporte y descuento de salud y pensión.
 */
class FormaPago extends Model
{
    protected $table = 'nomina_formas_pago';

    protected $fillable = ['user_id', 'desde', 'turno', 'turno_dominical', 'auxilio', 'salud_pension', 'registrada_por'];

    protected function casts(): array
    {
        return ['desde' => 'date:Y-m-d', 'turno' => 'float', 'turno_dominical' => 'float', 'auxilio' => 'boolean', 'salud_pension' => 'boolean'];
    }

    /** La tarifa como le toca a esta persona (una copia sin guardar). Su valor propio se paga completo siempre. */
    public function aplicar(Tarifa $tarifa): Tarifa
    {
        $suya = clone $tarifa;
        if ($this->turno !== null) {
            $suya->turno = $this->turno;
            $suya->turno_dominical = $this->turno_dominical ?? $this->turno;
            $suya->turno_proporcional = false;
        }
        if (! $this->auxilio) {
            $suya->auxilio_mes = 0;
        }
        if (! $this->salud_pension) {
            $suya->salud_pension = 0;
        }

        return $suya;
    }
}
