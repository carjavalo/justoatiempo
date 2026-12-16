<?php

namespace App\Support;

use App\Models\ProgramacionAsignacion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Los turnos de un día de cada persona en todas las operaciones (todas las líneas y empresas), para que nadie quede
 * programado a la misma hora en dos lugares. Una persona puede trabajar en varias empresas a la vez y quien programa
 * no ve la programación de las otras: el lugar se nombra solo si quien mira lo ve; si no, se dice "otra operación".
 *
 * Dos turnos se cruzan si los dos tienen sus horas y se pisan (de 07:00 a 12:00 y de 12:00 a 17:00 no se pisan: los
 * turnos partidos entre dos empresas son normales). Si a alguno le falta una hora no se puede saber: se avisa, sin
 * impedirlo.
 */
final class TurnosDelDia
{
    /** @var Collection<int, Collection<int, ProgramacionAsignacion>> los turnos de cada persona, por su id */
    private Collection $porPersona;

    /** @var array<int, Alcance|null> lo que quien mira ve de cada línea (null si no trabaja en ella) */
    private array $alcances = [];

    /**
     * @param  int  $linea  la línea desde la que se mira: los turnos de otra línea la nombran
     * @param  iterable<int>  $personas
     */
    public function __construct(private readonly User $quien, Carbon $dia, private readonly int $linea, iterable $personas)
    {
        $ids = collect($personas)->unique()->values();
        $this->porPersona = $ids->isEmpty() ? collect() : ProgramacionAsignacion::query()
            ->whereIn('user_id', $ids)
            // Lo quitado (la persona o el lugar entero) ya no ocupa el turno
            ->whereHas('programacion', fn ($q) => $q->whereDate('fecha', $dia))
            ->with('programacion.empresa:id,nombre', 'programacion.sede:id,nombre', 'programacion.sucursal:id,nombre', 'programacion.linea:id,nombre')
            ->get()
            ->groupBy('user_id');
    }

    /** Suma un turno recién creado (p. ej. al copiar un día): los siguientes se revisan contra él. */
    public function agregar(ProgramacionAsignacion $turno): void
    {
        $this->porPersona[$turno->user_id] = ($this->porPersona[$turno->user_id] ?? collect())->push($turno);
    }

    /**
     * Sus otros turnos de ese día: todos, menos los de esta programación (la que se está editando).
     *
     * @return Collection<int, ProgramacionAsignacion>
     */
    public function otros(int $persona, ?int $sinProgramacion = null): Collection
    {
        return ($this->porPersona[$persona] ?? collect())->reject(fn (ProgramacionAsignacion $t) => $t->programacion_id === $sinProgramacion)->values();
    }

    /** El otro turno con el que se cruza ese horario; con $soloPresentes, solo donde ya quedó presente. */
    public function cruce(int $persona, ?string $entrada, ?string $salida, ?int $sinProgramacion = null, bool $soloPresentes = false): ?ProgramacionAsignacion
    {
        return $this->otros($persona, $sinProgramacion)
            ->filter(fn (ProgramacionAsignacion $t) => ! $soloPresentes || $t->asistencia?->presente())
            ->first(fn (ProgramacionAsignacion $t) => self::seCruzan($entrada, $salida, $t->hora_entrada, $t->hora_salida) === true);
    }

    /** Si tiene otro turno ese día y, por falta de horas, no se sabe si se cruza con este. */
    public function sinComparar(int $persona, ?string $entrada, ?string $salida, ?int $sinProgramacion = null): bool
    {
        return $this->otros($persona, $sinProgramacion)
            ->contains(fn (ProgramacionAsignacion $t) => self::seCruzan($entrada, $salida, $t->hora_entrada, $t->hora_salida) === null);
    }

    /** "Bodegas del Valle · Planta (07:00 a 17:00)", o "otra operación (sin turno)" si quien mira no ve ese lugar. */
    public function describir(ProgramacionAsignacion $turno): string
    {
        return $this->donde($turno).' ('.(self::horario($turno->hora_entrada, $turno->hora_salida) ?? 'sin turno').')';
    }

    /** Los otros turnos del día, descritos: lo que se muestra junto a la persona. @return list<string> */
    public function describirOtros(int $persona, ?int $sinProgramacion = null): array
    {
        return $this->otros($persona, $sinProgramacion)->map(fn (ProgramacionAsignacion $t) => $this->describir($t))->unique()->values()->all();
    }

    /** "Ana Ríos ya está programada de 07:00 a 17:00 ese día en otra operación." */
    public function mensajeCruce(string $nombre, ProgramacionAsignacion $turno, string $como = 'programada'): string
    {
        return "{$nombre} ya está {$como} de ".self::horario($turno->hora_entrada, $turno->hora_salida)." ese día en {$this->donde($turno)}.";
    }

    /**
     * El aviso de quienes también tienen turno ese día sin horas para compararlo.
     *
     * @param  list<string>  $nombres
     */
    public static function avisoSinComparar(array $nombres): ?string
    {
        if ($nombres === []) {
            return null;
        }

        return self::enumerar($nombres).(count($nombres) > 1 ? ' también tienen' : ' también tiene')
            .' turno ese día en otro lugar: falta alguna hora para saber si los turnos se cruzan, revísalos.';
    }

    /** "Ana", "Ana y Luis", "Ana, Luis y Eva". @param  list<string>  $nombres */
    public static function enumerar(array $nombres): string
    {
        return count($nombres) > 1 ? implode(', ', array_slice($nombres, 0, -1)).' y '.end($nombres) : ($nombres[0] ?? '');
    }

    /** El lugar del turno si quien mira lo ve (con su línea, si es otra); si no, "otra operación". */
    private function donde(ProgramacionAsignacion $turno): string
    {
        $p = $turno->programacion;
        if (! array_key_exists($p->linea_servicio_id, $this->alcances)) {
            $this->alcances[$p->linea_servicio_id] = $p->linea && $this->quien->trabajaEn($p->linea) ? $this->quien->alcanceEn($p->linea) : null;
        }
        if (! $this->alcances[$p->linea_servicio_id]?->incluye($p->empresa_id, $p->sede_id, $p->sucursal_id)) {
            return 'otra operación';
        }

        return $p->linea_servicio_id === $this->linea ? $p->lugar() : "{$p->lugar()}, en {$p->linea->nombre}";
    }

    /** "07:00 a 17:00", o null si le falta una hora. */
    private static function horario(?string $entrada, ?string $salida): ?string
    {
        return $entrada && $salida ? substr($entrada, 0, 5).' a '.substr($salida, 0, 5) : ($entrada ? 'desde las '.substr($entrada, 0, 5) : null);
    }

    /** Si dos turnos se pisan; null si a alguno le falta una hora (no se puede saber). */
    public static function seCruzan(?string $entrada1, ?string $salida1, ?string $entrada2, ?string $salida2): ?bool
    {
        $a = self::franja($entrada1, $salida1);
        $b = self::franja($entrada2, $salida2);

        return $a && $b ? $a[0] < $b[1] && $b[0] < $a[1] : null;
    }

    /** @return array{0: int, 1: int}|null los minutos del día en que empieza y termina (uno de noche termina al otro día) */
    private static function franja(?string $entrada, ?string $salida): ?array
    {
        if (! $entrada || ! $salida) {
            return null;
        }
        $minutos = fn (string $h) => (int) substr($h, 0, 2) * 60 + (int) substr($h, 3, 2);
        $inicio = $minutos($entrada);
        $fin = $minutos($salida);

        return [$inicio, $fin <= $inicio ? $fin + 1440 : $fin];
    }
}
