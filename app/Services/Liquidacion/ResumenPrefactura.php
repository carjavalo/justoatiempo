<?php

namespace App\Services\Liquidacion;

use App\Models\Tarifa;

/** El pie de una prefactura: el total de los servicios con la administración, los imprevistos, la utilidad y su IVA. */
final readonly class ResumenPrefactura
{
    public float $administracion;

    public float $imprevistos;

    public float $utilidad;

    public float $ivaUtilidad;

    public float $total;

    public function __construct(public float $servicios, Tarifa $tarifa)
    {
        $this->administracion = $servicios * $tarifa->administracion / 100;
        $this->imprevistos = $servicios * $tarifa->imprevistos / 100;
        $this->utilidad = $servicios * $tarifa->utilidad / 100;
        $this->ivaUtilidad = $this->utilidad * $tarifa->iva_utilidad / 100;
        $this->total = $servicios + $this->administracion + $this->imprevistos + $this->utilidad + $this->ivaUtilidad;
    }
}
