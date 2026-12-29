<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** La quincena de pago: del 1 al 15 y del 16 al último día del mes. */
final readonly class Quincena
{
    private function __construct(public Carbon $desde, public Carbon $hasta) {}

    /** La de ese día. */
    public static function de(Carbon $dia): self
    {
        $dia = $dia->copy()->startOfDay();

        return $dia->day <= 15
            ? new self($dia->copy()->startOfMonth(), $dia->copy()->day(15))
            : new self($dia->copy()->day(16), $dia->copy()->endOfMonth()->startOfDay());
    }

    public function anterior(): self
    {
        return self::de($this->desde->copy()->subDay());
    }

    /** Null si aún no empieza. */
    public function siguiente(): ?self
    {
        $dia = $this->hasta->copy()->addDay();

        return $dia->isFuture() ? null : self::de($dia);
    }

    /** "1 al 15 de diciembre de 2026" */
    public function nombre(): string
    {
        return "{$this->desde->day} al ".$this->hasta->copy()->locale('es')->isoFormat('D [de] MMMM [de] YYYY');
    }

    /** @return array{desde: string, hasta: string} */
    public function fechas(): array
    {
        return ['desde' => $this->desde->toDateString(), 'hasta' => $this->hasta->toDateString()];
    }
}
