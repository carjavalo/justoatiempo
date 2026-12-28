<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/** La semana de cobro: de lunes a domingo, sin pasar de hoy. */
final class SemanaCorte
{
    /** @return array{Carbon, Carbon} la semana de ese día */
    public static function de(Carbon $dia): array
    {
        return [$dia->copy()->startOfWeek(Carbon::MONDAY), $dia->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay()->min(today())];
    }

    /** @return array{anterior: array{string, string}, siguiente: array{string, string}|null} */
    public static function vecinas(Carbon $desde): array
    {
        $de = fn (Carbon $dia) => array_map(fn (Carbon $c) => $c->toDateString(), self::de($dia));
        $siguiente = $desde->copy()->startOfWeek(Carbon::MONDAY)->addWeek();

        return ['anterior' => $de($desde->copy()->startOfWeek(Carbon::MONDAY)->subWeek()), 'siguiente' => $siguiente->isFuture() ? null : $de($siguiente)];
    }
}
